<?php
/** Client files, and signing documents through a private link. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const S2S_LABELS = array( 'Contract', 'Proposal', 'Invoice', 'Brand file', 'Report', 'Other' );

add_action( 'rest_api_init', function () {
	$any  = function () { return '' !== s2s_role( get_current_user_id() ); };
	$boss = function () { return s2s_sees_all( get_current_user_id() ); };
	$r    = function ( $path, $method, $cb, $perm ) { register_rest_route( 's2s/v1', $path, array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $perm ) ); };
	$r( '/files', 'POST', 's2s_api_file_save', $any );
	$r( '/files/(?P<id>\d+)', 'GET', 's2s_api_file', $any );
	$r( '/files/(?P<id>\d+)', 'DELETE', 's2s_api_file_delete', $any );
	$r( '/files/(?P<id>\d+)/sign', 'POST', 's2s_api_sign_send', $boss );
	$r( '/signs/(?P<id>\d+)/cancel', 'POST', 's2s_api_sign_cancel', $boss );
	$r( '/signs/(?P<id>\d+)/cert', 'GET', 's2s_api_sign_cert', $any );
	$r( '/sign/open', 'POST', 's2s_api_sign_open', '__return_true' ); // These two check the private link themselves.
	$r( '/sign/done', 'POST', 's2s_api_sign_done', '__return_true' );
} );

function s2s_file_max() { return (int) min( 8 * MB_IN_BYTES, wp_max_upload_size() * 0.7 ); }
function s2s_file_meta( $id ) { global $wpdb; return $wpdb->get_row( $wpdb->prepare( 'SELECT id, client_id, name, label, private, bytes, hash, user_id, created_at FROM ' . s2s_t( 'files' ) . ' WHERE id = %d', $id ) ); }
/** A file with no client is a staff contract: only the people who see salaries can see it. */
function s2s_can_file( $user_id, $f ) { return $f && ( ! (int) $f->client_id ? s2s_sees_money( $user_id ) : s2s_sees_all( $user_id ) || ( ! (int) $f->private && s2s_can_client( $user_id, $f->client_id ) ) ); }

/** What the page lists: names and states, never the contents. */
function s2s_files_state( $me ) {
	global $wpdb;
	$sign = array();
	foreach ( $wpdb->get_results( 'SELECT id, file_id, name, email, status, expires_at, signed_at, created_at FROM ' . s2s_t( 'signs' ) . " WHERE status <> 'Cancelled' ORDER BY id" ) as $s ) {
		$s->id = (int) $s->id;
		if ( 'Signed' !== $s->status && $s->expires_at < s2s_now() ) { $s->status = 'Expired'; }
		$sign[ (int) $s->file_id ] = $s;
	}
	$out = array();
	foreach ( $wpdb->get_results( 'SELECT id, client_id, name, label, private, bytes, user_id, created_at FROM ' . s2s_t( 'files' ) . ' ORDER BY id DESC LIMIT 3000' ) as $f ) {
		if ( ! s2s_can_file( $me, $f ) ) { continue; }
		foreach ( array( 'id', 'client_id', 'private', 'bytes', 'user_id' ) as $k ) { $f->$k = (int) $f->$k; }
		$f->sign = $sign[ $f->id ] ?? null;
		$out[]   = $f;
	}
	return $out;
}
function s2s_file_history( $f, $action, $text, $user = null ) { s2s_history( 'files', (object) array( 'id' => $f->id, 'client_id' => $f->client_id, 'title' => $f->name, 'body' => $text ), $action, $user ); }

function s2s_api_file_save( $q ) {
	global $wpdb;
	$me  = get_current_user_id();
	$in  = (array) $q->get_json_params();
	$team = ! empty( $in['team'] );
	$cid  = $team ? 0 : (int) ( $in['client_id'] ?? 0 );
	if ( $team ? ! s2s_sees_money( $me ) : ( ! s2s_can_client( $me, $cid ) || ! s2s_row( 'clients', $cid ) ) ) { return s2s_deny(); }
	$raw = is_string( $in['data'] ?? null ) ? $in['data'] : '';
	$bin = strlen( $raw ) <= s2s_file_max() * 4 / 3 + 8 ? base64_decode( $raw, true ) : false;
	if ( ! $bin ) { return s2s_err( 'Choose a file under ' . floor( s2s_file_max() / MB_IN_BYTES ) . ' MB. Put bigger ones in Google Drive and add the link to the client.' ); }
	$given = s2s_line( $in['name'] ?? '', 160 );
	$was   = strtolower( pathinfo( $given, PATHINFO_EXTENSION ) );
	$info  = @getimagesizefromstring( $bin );
	if ( 0 === strpos( $bin, '%PDF-' ) ) { $ext = 'pdf'; }
	elseif ( $info && IMAGETYPE_JPEG === $info[2] ) { $ext = 'jpg'; }
	elseif ( $info && IMAGETYPE_PNG === $info[2] ) { $ext = 'png'; }
	elseif ( 0 === strpos( $bin, "PK\x03\x04" ) && in_array( $was, array( 'docx', 'xlsx', 'pptx' ), true ) ) { $ext = $was; }
	else { return s2s_err( 'Use a PDF, Word, Excel, PowerPoint, JPG or PNG file.' ); }
	$name = trim( preg_replace( '/[^\p{L}\p{N} ._()-]+/u', ' ', pathinfo( $given, PATHINFO_FILENAME ) ) ) ?: 'File';
	$ok   = $wpdb->insert( s2s_t( 'files' ), array( 'client_id' => $cid, 'name' => mb_substr( $name, 0, 140 ) . '.' . $ext, 'label' => s2s_pick( $in['label'] ?? '', S2S_LABELS, 'Other' ), 'private' => $team || ( ! empty( $in['private'] ) && s2s_sees_all( $me ) ) ? 1 : 0, 'bytes' => strlen( $bin ), 'hash' => hash( 'sha256', $bin ), 'data' => base64_encode( $bin ), 'user_id' => $me, 'created_at' => s2s_now() ) );
	if ( ! $ok ) { return s2s_err( 'The file did not save. Try a smaller one.', 500 ); }
	$f = s2s_file_meta( $wpdb->insert_id );
	s2s_file_history( $f, 'Added', $f->label . ' added.' );
	return array( 'id' => (int) $f->id );
}
function s2s_api_file( $q ) {
	$id = (int) s2s_url( $q, 'id' );
	if ( ! s2s_can_file( get_current_user_id(), s2s_file_meta( $id ) ) ) { return s2s_deny(); }
	$f = s2s_row( 'files', $id );
	return array( 'name' => $f->name, 'data' => $f->data );
}
function s2s_api_file_delete( $q ) {
	global $wpdb;
	$me = get_current_user_id();
	$f  = s2s_file_meta( (int) s2s_url( $q, 'id' ) );
	if ( ! $f ) { return array( 'ok' => true ); }
	if ( ! s2s_can_file( $me, $f ) || ( ! s2s_sees_all( $me ) && (int) $f->user_id !== $me ) ) { return s2s_deny(); }
	$signed = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . s2s_t( 'signs' ) . " WHERE file_id = %d AND status = 'Signed'", $f->id ) );
	if ( $signed && 'owner' !== s2s_role( $me ) ) { return s2s_err( 'This has been signed, so only the owner can delete it.', 403 ); }
	s2s_file_history( $f, 'Deleted', $f->label . ( $signed ? ', signed' : '' ) . '. Fingerprint ' . $f->hash );
	$wpdb->delete( s2s_t( 'signs' ), array( 'file_id' => $f->id ) );
	$wpdb->delete( s2s_t( 'files' ), array( 'id' => $f->id ) );
	return array( 'ok' => true );
}

/* ---- Asking a client to sign ---- */
function s2s_api_sign_send( $q ) {
	global $wpdb;
	$me   = wp_get_current_user();
	$f    = s2s_file_meta( (int) s2s_url( $q, 'id' ) );
	$in   = (array) $q->get_json_params();
	$name = s2s_line( $in['name'] ?? '' );
	$mail = sanitize_email( s2s_line( $in['email'] ?? '' ) );
	$ours = s2s_line( $in['ours'] ?? '' );
	$note = s2s_text( $in['message'] ?? '', 1000 );
	if ( ! $f ) { return s2s_err( 'That file no longer exists.', 404 ); }
	if ( ! s2s_can_file( $me->ID, $f ) ) { return s2s_deny(); }
	if ( '.pdf' !== substr( $f->name, -4 ) ) { return s2s_err( 'Only a PDF can be signed. Save the document as a PDF and add it again.' ); }
	if ( '' === $name ) { return s2s_err( 'Add the name of the person signing.' ); }
	if ( ! is_email( $mail ) ) { return s2s_err( 'Add their email address.' ); }
	if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . s2s_t( 'signs' ) . " WHERE file_id = %d AND status = 'Signed'", $f->id ) ) ) { return s2s_err( 'This document is already signed. Add a new copy to have it signed again.' ); }
	$wpdb->query( $wpdb->prepare( 'UPDATE ' . s2s_t( 'signs' ) . " SET status = 'Cancelled' WHERE file_id = %d AND status IN ('Sent', 'Opened')", $f->id ) );
	$key = wp_generate_password( 43, false );
	$ok  = $wpdb->insert( s2s_t( 'signs' ), array( 'file_id' => $f->id, 'client_id' => $f->client_id, 'name' => $name, 'email' => $mail, 'message' => $note, 'token' => hash( 'sha256', $key ), 'status' => 'Sent', 'hash' => $f->hash, 'ours' => $ours, 'user_id' => $me->ID, 'created_at' => s2s_now(), 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ), 'cert' => '' ) );
	if ( ! $ok ) { return s2s_err( 'That did not save. Try again.', 500 ); }
	$id   = (int) $wpdb->insert_id;
	$link = home_url( '/?sign=' . $id . '-' . $key );
	s2s_file_history( $f, 'Sent to sign', 'To ' . $name . ', ' . $mail . ( $ours ? '. Signed for S2S by ' . $ours : '' ) );
	$sent = ! empty( $in['quiet'] ) ? null : wp_mail( $mail, s2s_line( 'Please sign: ' . pathinfo( $f->name, PATHINFO_FILENAME ) ), 'Hi ' . strtok( $name, ' ' ) . ",\n\n" . ( $note ?: s2s_name( $me->ID ) . ' from S2S Growth has sent you a document to read and sign.' ) . "\n\nDocument: " . $f->name . "\n\nRead and sign it here:\n" . $link . "\n\nYou do not need an account or an app. The link is only for you, so please do not forward it. It works for 30 days.\n\nReply to this email with any questions.\n\n" . s2s_name( $me->ID ) . "\nS2S Growth", array( 'Reply-To: ' . $me->user_email ) );
	return array( 'id' => $id, 'link' => $link, 'sent' => $sent );
}
function s2s_api_sign_cancel( $q ) {
	global $wpdb;
	$s = s2s_row( 'signs', (int) s2s_url( $q, 'id' ) );
	if ( $s && ! s2s_can_file( get_current_user_id(), s2s_file_meta( $s->file_id ) ) ) { return s2s_deny(); }
	if ( $s && $wpdb->query( $wpdb->prepare( 'UPDATE ' . s2s_t( 'signs' ) . " SET status = 'Cancelled' WHERE id = %d AND status IN ('Sent', 'Opened')", $s->id ) ) ) { s2s_file_history( s2s_file_meta( $s->file_id ), 'Cancelled', 'Signing by ' . $s->name . ' cancelled. The link no longer works.' ); }
	return array( 'ok' => true );
}
function s2s_api_sign_cert( $q ) {
	$s = s2s_row( 'signs', (int) s2s_url( $q, 'id' ) );
	if ( ! $s || 'Signed' !== $s->status || ! s2s_can_file( get_current_user_id(), s2s_file_meta( $s->file_id ) ) ) { return s2s_deny(); }
	return array( 'data' => $s->cert );
}

/* ---- The client's side. The link is the key: 43 random characters, kept here only as a fingerprint. ---- */
function s2s_sign_find( $in ) {
	$ip = 's2s_sg_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
	if ( (int) get_transient( $ip ) >= 30 ) { return s2s_err( 'Too many tries. Wait an hour and open the link again.', 429 ); }
	$s = s2s_row( 'signs', (int) ( $in['id'] ?? 0 ) );
	if ( ! $s || ! hash_equals( $s->token, hash( 'sha256', is_string( $in['key'] ?? null ) ? $in['key'] : '' ) ) ) {
		set_transient( $ip, (int) get_transient( $ip ) + 1, HOUR_IN_SECONDS );
		return s2s_err( 'This link does not work. Check that you opened all of it, or ask S2S Growth for a new one.', 404 );
	}
	if ( 'Cancelled' === $s->status ) { return s2s_err( 'This request was cancelled. Ask S2S Growth for a new link.', 410 ); }
	$until = 'Signed' === $s->status ? gmdate( 'Y-m-d H:i:s', strtotime( $s->signed_at . ' UTC' ) + 30 * DAY_IN_SECONDS ) : $s->expires_at;
	if ( $until < s2s_now() ) { return s2s_err( 'This link has expired. Ask S2S Growth for a new one.', 410 ); }
	$f = s2s_row( 'files', $s->file_id );
	if ( ! $f || ! hash_equals( $s->hash, hash( 'sha256', base64_decode( $f->data ) ) ) ) { return s2s_err( 'This document has changed since it was sent. Ask S2S Growth for a new link.', 409 ); }
	return array( $s, $f );
}
function s2s_api_sign_open( $q ) {
	global $wpdb;
	$x = s2s_sign_find( (array) $q->get_json_params() );
	if ( is_wp_error( $x ) ) { return $x; }
	list( $s, $f ) = $x;
	if ( 'Sent' === $s->status ) {
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . s2s_t( 'signs' ) . " SET status = 'Opened', opened_at = %s WHERE id = %d AND status = 'Sent'", s2s_now(), $s->id ) );
	}
	return array( 'title' => $f->name, 'data' => $f->data, 'name' => $s->name, 'email' => $s->email, 'from' => s2s_name( $s->user_id ), 'message' => $s->message, 'ours' => $s->ours, 'signed' => 'Signed' === $s->status ? $s->signed_at : '', 'cert' => $s->cert );
}
function s2s_api_sign_done( $q ) {
	global $wpdb;
	$in = (array) $q->get_json_params();
	$x  = s2s_sign_find( $in );
	if ( is_wp_error( $x ) ) { return $x; }
	list( $s, $f ) = $x;
	if ( 'Signed' === $s->status ) { return s2s_err( 'This document is already signed.', 409 ); }
	$name = s2s_line( $in['name'] ?? '' );
	if ( empty( $in['agree'] ) ) { return s2s_err( 'Tick the box to agree first.' ); }
	if ( mb_strlen( $name ) < 2 ) { return s2s_err( 'Type your full name.' ); }
	$raw  = is_string( $in['mark'] ?? null ) && strlen( $in['mark'] ) < 600000 ? base64_decode( $in['mark'], true ) : false;
	$info = $raw ? @getimagesizefromstring( $raw ) : false;
	$im   = $info && IMAGETYPE_JPEG === $info[2] && $info[0] <= 1400 && $info[1] <= 600 ? @imagecreatefromstring( $raw ) : false;
	if ( ! $im ) { return s2s_err( 'Add your signature first.' ); }
	ob_start(); imagejpeg( $im, null, 88 ); $mark = ob_get_clean();
	$now  = s2s_now();
	$s->signed_name = $name; $s->signed_at = $now; $s->ip = substr( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ), 0, 45 ); $s->agent = s2s_line( $_SERVER['HTTP_USER_AGENT'] ?? '', 300 );
	if ( ! $s->opened_at ) { $s->opened_at = $now; }
	$cert = s2s_cert_pdf( $s, $f, $mark, $info[0], $info[1] );
	$won  = $wpdb->query( $wpdb->prepare( 'UPDATE ' . s2s_t( 'signs' ) . " SET status = 'Signed', signed_name = %s, signed_at = %s, ip = %s, agent = %s, cert = %s WHERE id = %d AND status IN ('Sent', 'Opened')", $name, $now, $s->ip, $s->agent, base64_encode( $cert ), $s->id ) );
	if ( ! $won ) { return s2s_err( 'This document is already signed, or the request was cancelled.', 409 ); }
	s2s_file_history( $f, 'Signed', 'Signed by ' . $name . ', ' . $s->email . ', from ' . $s->ip, 0 );
	$dir = trailingslashit( get_temp_dir() ) . 's2s' . wp_generate_password( 16, false );
	$att = array();
	if ( wp_mkdir_p( $dir ) ) {
		$att = array( $dir . '/' . $f->name, $dir . '/Signature certificate ' . $s->id . '.pdf' );
		file_put_contents( $att[0], base64_decode( $f->data ) ); file_put_contents( $att[1], $cert );
	}
	$by = get_userdata( $s->user_id );
	$sent = wp_mail( $s->email, s2s_line( 'Signed: ' . pathinfo( $f->name, PATHINFO_FILENAME ) ), 'Hi ' . strtok( $name, ' ' ) . ",\n\nThank you for signing " . $f->name . ".\n\nYour copy is attached: the document, and the certificate that shows who signed it and when. Keep both together.\n\nS2S Growth", $by ? array( 'Reply-To: ' . $by->user_email ) : array(), $att );
	if ( $by && s2s_role( $by->ID ) ) { wp_mail( $by->user_email, s2s_line( $name . ' signed ' . $f->name ), 'Hi ' . strtok( $by->display_name, ' ' ) . ",\n\n" . $name . ' has signed ' . $f->name . ".\n\nOpen it here:\n" . home_url( $f->client_id ? '/?client=' . $f->client_id : '/#files' ) . "\n\nS2S Operations Centre" ); }
	foreach ( $att as $a ) { @unlink( $a ); }
	@rmdir( $dir );
	return array( 'signed' => $now, 'cert' => base64_encode( $cert ), 'sent' => (bool) $sent );
}

/** One plain PDF page that records the signature. */
function s2s_cert_pdf( $s, $f, $jpg, $w, $h ) {
	$t = function ( $v ) { // The built-in PDF fonts only hold Western letters, so others lose their marks here. The signature itself is a picture.
		$v = strtr( (string) $v, array( 'ọ' => 'o', 'Ọ' => 'O', 'ẹ' => 'e', 'Ẹ' => 'E', 'ṣ' => 's', 'Ṣ' => 'S', 'ị' => 'i', 'Ị' => 'I', 'ụ' => 'u', 'Ụ' => 'U', 'ṅ' => 'n', 'Ṅ' => 'N' ) );
		$o = '';
		foreach ( preg_split( '//u', $v, -1, PREG_SPLIT_NO_EMPTY ) as $c ) {
			$x = @iconv( 'UTF-8', 'Windows-1252', $c );
			if ( false === $x || '' === $x ) { $p = remove_accents( $c ); $x = preg_match( '/^[\x20-\x7E]+$/', $p ) ? $p : ( preg_match( '/^\p{M}$/u', $c ) ? '' : '?' ); }
			$o .= $x;
		}
		return strtr( $o, array( '\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => ' ', "\n" => ' ' ) );
	};
	$when = function ( $v ) { return wp_date( 'F j, Y, g:i:s a T', strtotime( $v . ' UTC' ), new DateTimeZone( 'America/Edmonton' ) ) . ' (' . $v . ' UTC)'; };
	$y = 730; $c = '';
	$put = function ( $text, $size = 10, $font = 'F1', $gap = 15, $x = 60 ) use ( &$y, &$c, $t ) {
		foreach ( explode( "\n", wordwrap( $text, (int) floor( 980 / $size ), "\n", true ) ) as $line ) { $c .= "BT /$font $size Tf $x $y Td (" . $t( $line ) . ") Tj ET\n"; $y -= max( $gap, $size + 4 ); }
	};
	$put( 'Signature certificate', 22, 'F2', 34 );
	$put( 'Document', 10, 'F2' ); $put( $f->name, 12, 'F1', 18 );
	$put( 'Fingerprint of the exact file that was signed (SHA-256)', 10, 'F2' ); $put( $s->hash, 9, 'F1', 26 );
	$c .= "0.8 G 60 " . ( $y + 8 ) . " m 552 " . ( $y + 8 ) . " l S\n"; $y -= 14;
	$put( 'Signed by the client', 13, 'F2', 12 );
	$iw = 220; $ih = round( $iw * $h / $w, 1 ); $y -= $ih;
	$c .= "q $iw 0 0 $ih 60 $y cm /Sg Do Q\n"; $y -= 18;
	$put( $s->signed_name, 12, 'F2', 17 ); $put( $s->email );
	$put( 'Signed: ' . $when( $s->signed_at ) ); $put( 'Link sent: ' . $when( $s->created_at ) ); $put( 'First opened: ' . $when( $s->opened_at ) ); $put( 'Internet address: ' . $s->ip ); $put( 'Device: ' . $s->agent, 9 );
	$put( 'The signer opened the document through a private link made for the person and email address above, ticked "I have read this document and I agree to sign it electronically", and signed.', 10, 'F1', 15 );
	$y -= 14;
	if ( '' !== $s->ours ) {
		$u = get_userdata( $s->user_id );
		$c .= "0.8 G 60 " . ( $y + 8 ) . " m 552 " . ( $y + 8 ) . " l S\n"; $y -= 14;
		$put( 'Signed for S2S Growth', 13, 'F2', 34 ); $put( $s->ours, 24, 'F3', 26 );
		$put( 'Sent and signed by ' . s2s_name( $s->user_id ) . ( $u ? ', ' . $u->user_email : '' ) . ', signed in to the S2S Operations Centre' ); $put( 'Signed: ' . $when( $s->created_at ) );
	}
	$y = 48; $put( 'Request ' . $s->id . '. Made by the S2S Operations Centre, ' . wp_parse_url( home_url(), PHP_URL_HOST ), 8 );
	$o = array( '<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R /F3 7 0 R >> /XObject << /Sg 8 0 R >> >> >>', '<< /Length ' . strlen( $c ) . " >>\nstream\n" . $c . "endstream" );
	foreach ( array( 'Helvetica', 'Helvetica-Bold', 'Times-Italic' ) as $n ) { $o[] = "<< /Type /Font /Subtype /Type1 /BaseFont /$n /Encoding /WinAnsiEncoding >>"; }
	$o[] = "<< /Type /XObject /Subtype /Image /Width $w /Height $h /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen( $jpg ) . " >>\nstream\n" . $jpg . "\nendstream";
	$p = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; $at = array();
	foreach ( $o as $i => $b ) { $at[] = strlen( $p ); $p .= ( $i + 1 ) . " 0 obj\n" . $b . "\nendobj\n"; }
	$x = strlen( $p ); $p .= "xref\n0 " . ( count( $o ) + 1 ) . "\n0000000000 65535 f \n";
	foreach ( $at as $a ) { $p .= sprintf( "%010d 00000 n \n", $a ); }
	return $p . 'trailer << /Size ' . ( count( $o ) + 1 ) . " /Root 1 0 R >>\nstartxref\n$x\n%%EOF";
}

/** The page a client sees. It holds nothing until the link has been checked. */
function s2s_sign_page() {
	header( "Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; font-src 'self'; img-src 'self' data: blob:; connect-src 'self'; worker-src 'self'; form-action 'none'; base-uri 'none'; frame-ancestors 'none'" );
	header( 'X-Frame-Options: DENY' ); header( 'X-Content-Type-Options: nosniff' ); header( 'Referrer-Policy: no-referrer' ); header( 'Content-Type: text/html; charset=utf-8' );
	status_header( 200 );
	$a = plugins_url( 'assets/', S2S_OPS_FILE );
	?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Sign a document, S2S Growth</title>
<link rel="stylesheet" href="<?php echo esc_url( $a . 'app.css?v=' . S2S_OPS_VERSION ); ?>"></head>
<body class="sign" data-api="<?php echo esc_url( rest_url( 's2s/v1/sign/' ) ); ?>"><main>
<img class="logo" src="<?php echo esc_url( $a . 'logo.png?v=' . S2S_OPS_VERSION ); ?>" alt="S2S Growth">
<h1 id="t">Opening your document&hellip;</h1><p id="m" class="mut pre" role="status"></p>
<div id="doc" hidden><div class="foot"><button id="get">Download the document</button></div><div id="pages" aria-label="The document" tabindex="0"></div></div>
<form id="f" class="card" hidden novalidate><h2>Sign</h2><p class="small mut" id="who"></p>
<label class="nm">Your full name<input id="n" type="text" autocomplete="name"></label>
<div class="hd"><b class="small" id="sl">Draw your signature with a finger or mouse</b><button type="button" class="txt small" id="clr">Clear</button></div>
<canvas id="c" width="900" height="270" aria-labelledby="sl"></canvas><button type="button" class="txt small" id="typ">Use my typed name instead</button>
<label class="tl"><input type="checkbox" id="ok"><span>I have read this document and I agree to sign it electronically.</span></label>
<p class="bad" id="e" role="alert"></p><button class="go" id="go" type="submit">Sign the document</button>
<p class="small mut">Your name, email, signature, the time, your internet address and your device are saved with the document as proof of signing.</p></form>
<div id="end" class="card" hidden><h2>Signed. Thank you.</h2><p id="em"></p><div class="foot"><button class="go" id="copy">Download my signed copy</button></div></div>
</main><noscript>Turn on JavaScript to read and sign this document.</noscript>
<script src="<?php echo esc_url( $a . 'pdf-lib.min.js?v=' . S2S_OPS_VERSION ); ?>"></script><script src="<?php echo esc_url( $a . 'merge.js?v=' . S2S_OPS_VERSION ); ?>"></script><script type="module" src="<?php echo esc_url( $a . 'sign.js?v=' . S2S_OPS_VERSION ); ?>"></script></body></html><?php
	exit;
}
