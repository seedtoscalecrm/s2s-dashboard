<?php
/** Accounts: expenses, income, salaries, receipts and the tax checklist. The owner and account admins only. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const S2S_SPEND  = array( 'Software and subscriptions', 'Advertising and marketing', 'Website and hosting', 'Accounting and legal', 'Bank and payment fees', 'Phone and internet', 'Home office', 'Office rent and mailbox', 'Office supplies', 'Equipment and computers', 'Travel', 'Meals and entertainment', 'Vehicle', 'Training and courses', 'Insurance', 'Memberships and licences', 'Client project costs', 'Loan and card interest', 'Payroll deductions sent to the CRA', 'Income tax or GST paid to the CRA', 'Other' );
const S2S_EARN   = array( 'Client payment', 'Product sales', 'Grant', 'Interest', 'Other income', 'Owner put money in (not income)' );
const S2S_PAY    = array( 'Salary', 'Bonus', 'Commission', 'Contractor fee', 'Dividend to owner' );
const S2S_WORKER = array( 'Employee', 'Contractor in Canada', 'Contractor outside Canada', 'Owner' );
const S2S_PAID   = array( 'Paid', 'Not paid yet', 'Pay someone back' );
const S2S_TAXKEY = array( 'bank', 'invoices', 'home', 'mileage', 'equipment', 'payroll', 't4', 't4a', 'gst', 't2', 'at1', 'balance', 'accountant', 'keep' );

add_action( 'rest_api_init', function () {
	$boss = function () { return s2s_sees_money( get_current_user_id() ); };
	$own  = function () { return 'owner' === s2s_role( get_current_user_id() ); };
	$r    = function ( $path, $method, $cb, $perm ) { register_rest_route( 's2s/v1', $path, array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $perm ) ); };
	$r( '/books', 'GET', 's2s_api_books', $boss );
	$r( '/books', 'POST', 's2s_api_book_save', $boss );
	$r( '/books/(?P<id>\d+)', 'POST', 's2s_api_book_save', $boss );
	$r( '/books/(?P<id>\d+)', 'DELETE', 's2s_api_book_delete', $own );
	$r( '/books/(?P<id>\d+)/receipt', 'POST', 's2s_api_receipt_save', $boss );
	$r( '/receipts/(?P<id>\d+)', 'GET', 's2s_api_receipt', $boss );
	$r( '/receipts/(?P<id>\d+)', 'DELETE', 's2s_api_receipt_delete', $boss );
	$r( '/receipts-zip', 'GET', 's2s_api_receipts_zip', $boss );
	$r( '/books-settings', 'POST', 's2s_api_books_settings', $boss );
	$r( '/books-done', 'POST', 's2s_api_books_done', $boss );
} );

function s2s_books_set() {
	$s = (array) get_option( 's2s_books', array() );
	$m = (int) ( $s['start'] ?? 1 );
	return array( 'start' => $m >= 1 && $m <= 12 ? $m : 1, 'gst' => s2s_pick( $s['gst'] ?? '', array( 'yes', 'no' ), '' ) );
}
/** A tax year is named after the year it ends in. */
function s2s_books_year( $y, $start ) {
	$from = sprintf( '%04d-%02d-01', 1 === $start ? $y : $y - 1, $start );
	return array( $from, gmdate( 'Y-m-d', strtotime( $from . ' 00:00 UTC +1 year -1 day' ) ) );
}
function s2s_books_now( $start ) {
	$d = new DateTime( 'now', new DateTimeZone( 'America/Edmonton' ) );
	return (int) $d->format( 'Y' ) + ( $start > 1 && (int) $d->format( 'n' ) >= $start ? 1 : 0 );
}
function s2s_books_ask( $q, $set ) {
	$y = (int) $q->get_param( 'year' );
	return $y >= 2000 && $y <= 2100 ? $y : s2s_books_now( $set['start'] );
}
function s2s_api_books( $q ) {
	global $wpdb;
	$set = s2s_books_set();
	$y   = s2s_books_ask( $q, $set );
	list( $from, $to ) = s2s_books_year( $y, $set['start'] );
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . s2s_t( 'money' ) . ' WHERE day >= %s AND day <= %s ORDER BY day DESC, id DESC', min( $from, "$y-01-01" ), max( $to, "$y-12-31" ) ) );
	$got  = array();
	foreach ( $wpdb->get_results( 'SELECT id, money_id, name, bytes FROM ' . s2s_t( 'receipts' ) ) as $f ) { $got[ (int) $f->money_id ][] = array( 'id' => (int) $f->id, 'name' => $f->name, 'bytes' => (int) $f->bytes ); }
	foreach ( $rows as $r ) {
		foreach ( array( 'id', 'amount', 'gst', 'cpp', 'ei', 'tax', 'ecpp', 'client_id', 'use_pct', 'user_id' ) as $k ) { $r->$k = (int) $r->$k; }
		$r->rate  = (float) $r->rate;
		$r->files = $got[ $r->id ] ?? array();
		$r->who   = s2s_name( $r->user_id );
	}
	$done = (array) get_option( 's2s_books_done', array() );
	$tick = array();
	foreach ( (array) ( $done[ $y ] ?? array() ) as $k => $d ) { $tick[ $k ] = array( 'who' => s2s_name( $d['by'] ), 'at' => $d['at'] ); }
	$span = $wpdb->get_row( 'SELECT MIN(day) a, MAX(day) b FROM ' . s2s_t( 'money' ) );
	$now  = s2s_books_now( $set['start'] );
	return array( 'inv' => s2s_invoices(), 'bill' => s2s_invoice_set(), 'set' => $set, 'year' => $y, 'from' => $from, 'to' => $to, 'rows' => $rows, 'done' => (object) $tick, 'years' => range( max( $now, $y, (int) substr( (string) $span->b, 0, 4 ) ) + 1, min( $now - 1, $y, $span->a ? (int) substr( $span->a, 0, 4 ) : $now ) ), 'lists' => array( 'expense' => S2S_SPEND, 'income' => S2S_EARN, 'pay' => S2S_PAY, 'worker' => S2S_WORKER, 'cur' => S2S_CUR, 'paid' => S2S_PAID, 'tax' => array_keys( S2S_TAXES ), 'how' => S2S_HOW ) );
}

/** "1,200.50" to cents. False when it is not an amount. */
function s2s_cents( $v ) {
	$v = str_replace( array( ',', ' ', '$' ), '', is_scalar( $v ) ? (string) $v : 'x' );
	if ( '' === $v ) { return 0; }
	if ( ! preg_match( '/^(\d{1,11})(?:\.(\d{1,2}))?$/', $v, $m ) ) { return false; }
	return (int) $m[1] * 100 + (int) str_pad( $m[2] ?? '', 2, '0' );
}
/** Social insurance and card numbers do not belong in here. */
function s2s_private_number( $v ) {
	if ( ! preg_match_all( '/\b\d{3}[ -]\d{3}[ -]\d{3}\b|\b(?:\d[ -]?){13,19}\b/', $v, $m ) ) { return false; }
	foreach ( $m[0] as $n ) {
		$sum = 0;
		foreach ( str_split( strrev( preg_replace( '/\D/', '', $n ) ) ) as $i => $d ) { $x = (int) $d * ( $i % 2 ? 2 : 1 ); $sum += $x > 9 ? $x - 9 : $x; }
		if ( 0 === $sum % 10 ) { return true; }
	}
	return false;
}
function s2s_book_line( $r ) {
	return array( 'expense' => 'Expense', 'income' => 'Income', 'pay' => 'Salary or contractor' )[ $r->kind ] . ', ' . $r->day . ', ' . number_format( $r->amount / 100, 2 ) . ' ' . $r->currency . ', ' . $r->category . ', ' . $r->status;
}
function s2s_book_history( $r, $action, $text ) {
	s2s_history( 'money', (object) array( 'id' => $r->id, 'title' => $r->party, 'body' => $text ), $action );
}

function s2s_api_book_save( $q ) {
	global $wpdb;
	$id  = (int) s2s_url( $q, 'id' );
	$in  = (array) $q->get_json_params();
	$old = $id ? s2s_row( 'money', $id ) : null;
	if ( $id && ! $old ) { return s2s_err( 'That entry no longer exists.', 404 ); }
	$get  = function ( $k, $else = '' ) use ( $in, $old ) { return array_key_exists( $k, $in ) ? $in[ $k ] : ( $old->$k ?? $else ); };
	$cash = function ( $k ) use ( $in, $old ) { return array_key_exists( $k, $in ) ? s2s_cents( $in[ $k ] ) : (int) ( $old->$k ?? 0 ); };
	$kind = $old ? $old->kind : s2s_pick( $in['kind'] ?? '', array( 'expense', 'income', 'pay' ), '' );
	if ( '' === $kind ) { return s2s_err( 'Choose expense, income or salary.' ); }
	$d = array(
		'kind'     => $kind,
		'day'      => s2s_day( $get( 'day' ) ),
		'party'    => s2s_line( $get( 'party' ) ),
		'category' => s2s_pick( $get( 'category' ), 'expense' === $kind ? S2S_SPEND : ( 'income' === $kind ? S2S_EARN : S2S_PAY ), '' ),
		'currency' => s2s_pick( $get( 'currency', 'CAD' ), S2S_CUR, 'CAD' ),
		'amount'   => $cash( 'amount' ),
		'gst'      => $cash( 'gst' ), 'cpp' => $cash( 'cpp' ), 'ei' => $cash( 'ei' ), 'tax' => $cash( 'tax' ), 'ecpp' => $cash( 'ecpp' ),
		'worker'   => 'pay' === $kind ? s2s_pick( $get( 'worker' ), S2S_WORKER, 'Employee' ) : '',
		'client_id' => (int) $get( 'client_id', 0 ),
		'status'   => s2s_pick( $get( 'status', 'Paid' ), S2S_PAID, 'Paid' ),
		'use_pct'  => min( 100, max( 1, (int) $get( 'use_pct', 100 ) ?: 100 ) ),
		'notes'    => s2s_text( $get( 'notes' ), 2000 ),
	);
	foreach ( array( 'amount', 'gst', 'cpp', 'ei', 'tax', 'ecpp' ) as $k ) { if ( false === $d[ $k ] ) { return s2s_err( 'Type amounts as plain numbers, like 1200.50.' ); } }
	if ( '' === $d['day'] ) { return s2s_err( 'Add the date first.' ); }
	if ( '' === $d['party'] ) { return s2s_err( 'pay' === $kind ? 'Add who was paid first.' : ( 'income' === $kind ? 'Add who paid you first.' : 'Add who you paid first.' ) ); }
	if ( $d['amount'] < 1 ) { return s2s_err( 'Add the amount first.' ); }
	if ( '' === $d['category'] ) { return s2s_err( 'Choose the type first.' ); }
	if ( 'pay' === $kind ) { $d['gst'] = in_array( $d['worker'], array( 'Contractor in Canada' ), true ) ? $d['gst'] : 0; $d['use_pct'] = 100; } else { $d['cpp'] = $d['ei'] = $d['tax'] = $d['ecpp'] = 0; }
	if ( 'pay' === $kind && 'Employee' !== $d['worker'] && 'Owner' !== $d['worker'] ) { $d['cpp'] = $d['ei'] = $d['tax'] = $d['ecpp'] = 0; }
	if ( 'expense' !== $kind ) { $d['use_pct'] = 100; }
	if ( $d['gst'] >= $d['amount'] ) { return s2s_err( 'The GST or HST has to be less than the total.' ); }
	if ( $d['cpp'] + $d['ei'] + $d['tax'] > $d['amount'] ) { return s2s_err( 'The deductions are more than the pay before deductions.' ); }
	$rate = $get( 'rate', 1 );
	$rate = 'CAD' === $d['currency'] ? 1 : ( is_numeric( $rate ) ? (float) $rate : 0 );
	if ( 'CAD' !== $d['currency'] && ( $rate <= 0 || $rate > 1000 || ( ! array_key_exists( 'rate', $in ) && ( ! $old || $old->currency !== $d['currency'] ) ) ) ) { return s2s_err( 'Add what 1 ' . $d['currency'] . ' was worth in Canadian dollars that day.' ); }
	$d['rate'] = number_format( $rate, 8, '.', '' );
	if ( $d['client_id'] && ! s2s_row( 'clients', $d['client_id'] ) ) { $d['client_id'] = 0; }
	if ( s2s_private_number( $d['party'] . ' ' . $d['notes'] ) ) { return s2s_err( 'That looks like a social insurance or card number. Leave it out. Your accountant or payroll service keeps those.' ); }
	$d['updated_at'] = s2s_now();
	if ( $old ) {
		if ( false === $wpdb->update( s2s_t( 'money' ), $d, array( 'id' => $id ) ) ) { return s2s_err( 'That did not save. Try again.', 500 ); }
		$a = s2s_book_line( $old ); $b = s2s_book_line( s2s_row( 'money', $id ) );
		s2s_book_history( s2s_row( 'money', $id ), 'Changed', $a === $b ? 'Details changed. ' . $b : 'Was: ' . $a . "\nNow: " . $b );
	} else {
		$d['user_id'] = get_current_user_id(); $d['created_at'] = s2s_now();
		if ( ! $wpdb->insert( s2s_t( 'money' ), $d ) ) { return s2s_err( 'That did not save. Try again.', 500 ); }
		$id = (int) $wpdb->insert_id;
	}
	return array( 'id' => $id );
}
function s2s_api_book_delete( $q ) {
	global $wpdb;
	$r = s2s_row( 'money', (int) s2s_url( $q, 'id' ) );
	if ( ! $r ) { return array( 'ok' => true ); }
	s2s_book_history( $r, 'Deleted', s2s_book_line( $r ) . ( $r->notes ? "\n" . $r->notes : '' ) );
	$wpdb->delete( s2s_t( 'receipts' ), array( 'money_id' => $r->id ) );
	$wpdb->delete( s2s_t( 'money' ), array( 'id' => $r->id ) );
	s2s_invoice_unpay( $r->id );
	return array( 'ok' => true );
}

/* ---- Receipts. Pictures are redrawn, so only a plain picture is kept. PDFs are only ever downloaded, never opened inside the dashboard. ---- */
function s2s_api_receipt_save( $q ) {
	global $wpdb;
	$r   = s2s_row( 'money', (int) s2s_url( $q, 'id' ) );
	$in  = (array) $q->get_json_params();
	$raw = is_string( $in['data'] ?? null ) ? $in['data'] : '';
	if ( ! $r ) { return s2s_err( 'Save the entry first.', 404 ); }
	if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . s2s_t( 'receipts' ) . ' WHERE money_id = %d', $r->id ) ) >= 6 ) { return s2s_err( 'An entry can hold 6 receipts.' ); }
	$bin = strlen( $raw ) < 4300000 ? base64_decode( $raw, true ) : false;
	if ( ! $bin ) { return s2s_err( 'That file is too big. Use one under 3 MB.' ); }
	$name = trim( preg_replace( '/[^\p{L}\p{N} ._-]+/u', ' ', pathinfo( s2s_line( $in['name'] ?? '', 120 ), PATHINFO_FILENAME ) ) ) ?: 'Receipt';
	if ( 0 === strpos( $bin, '%PDF-' ) ) { $ext = '.pdf'; }
	else {
		$info = @getimagesizefromstring( $bin );
		$im   = $info && IMAGETYPE_JPEG === $info[2] && $info[0] <= 2400 && $info[1] <= 2400 && function_exists( 'imagecreatefromstring' ) ? @imagecreatefromstring( $bin ) : false;
		if ( ! $im ) { return s2s_err( 'Use a photo or a PDF.' ); }
		ob_start(); imagejpeg( $im, null, 80 ); $bin = ob_get_clean(); $ext = '.jpg';
	}
	$ok = $wpdb->insert( s2s_t( 'receipts' ), array( 'money_id' => $r->id, 'name' => mb_substr( $name, 0, 100 ) . $ext, 'bytes' => strlen( $bin ), 'data' => base64_encode( $bin ), 'user_id' => get_current_user_id(), 'created_at' => s2s_now() ) );
	return $ok ? array( 'id' => (int) $wpdb->insert_id ) : s2s_err( 'The receipt did not save. Try a smaller file.', 500 );
}
function s2s_api_receipt( $q ) {
	$f = s2s_row( 'receipts', (int) s2s_url( $q, 'id' ) );
	return $f ? array( 'name' => $f->name, 'data' => $f->data ) : s2s_err( 'That receipt no longer exists.', 404 );
}
function s2s_api_receipt_delete( $q ) {
	global $wpdb;
	$f = s2s_row( 'receipts', (int) s2s_url( $q, 'id' ) );
	if ( ! $f ) { return array( 'ok' => true ); }
	$r = s2s_row( 'money', $f->money_id );
	if ( $r ) { s2s_book_history( $r, 'Deleted', 'Removed the receipt ' . $f->name . '. ' . s2s_book_line( $r ) ); }
	$wpdb->delete( s2s_t( 'receipts' ), array( 'id' => $f->id ) );
	return array( 'ok' => true );
}
function s2s_api_receipts_zip( $q ) {
	global $wpdb;
	if ( ! class_exists( 'ZipArchive' ) ) { return s2s_err( 'This site cannot make a zip file. Open receipts one by one, or ask SiteGround to turn on the PHP zip extension.' ); }
	$set = s2s_books_set();
	$y   = s2s_books_ask( $q, $set );
	list( $from, $to ) = s2s_books_year( $y, $set['start'] );
	$ids = $wpdb->get_results( $wpdb->prepare( 'SELECT f.id, m.day, m.party, m.kind FROM ' . s2s_t( 'receipts' ) . ' f JOIN ' . s2s_t( 'money' ) . ' m ON m.id = f.money_id WHERE m.day >= %s AND m.day <= %s ORDER BY m.day, f.id', $from, $to ) );
	if ( ! $ids ) { return s2s_err( 'No receipts for this year yet.' ); }
	$path = tempnam( get_temp_dir(), 's2s' );
	$zip  = new ZipArchive();
	if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) { return s2s_err( 'The zip file could not be made. Try again.', 500 ); }
	foreach ( $ids as $n => $i ) {
		$f = s2s_row( 'receipts', $i->id );
		$zip->addFromString( $i->kind . '/' . $i->day . ' ' . trim( preg_replace( '/[^\p{L}\p{N} _-]+/u', ' ', $i->party ) ) . ' ' . $i->id . ' ' . $f->name, base64_decode( $f->data ) );
		unset( $f );
		if ( 0 === ( $n + 1 ) % 20 ) { $zip->close(); $zip->open( $path ); $wpdb->flush(); }
	}
	$zip->close();
	s2s_audit( 'Downloaded the ' . $y . ' receipts' );
	nocache_headers();
	header( 'Content-Type: application/zip' );
	header( 'Content-Length: ' . filesize( $path ) );
	readfile( $path );
	unlink( $path );
	exit;
}
function s2s_api_books_settings( $q ) {
	$in = (array) $q->get_json_params();
	$m  = (int) ( $in['start'] ?? 1 );
	update_option( 's2s_books', array( 'start' => $m >= 1 && $m <= 12 ? $m : 1, 'gst' => s2s_pick( $in['gst'] ?? '', array( 'yes', 'no' ), '' ) ), false );
	s2s_audit( 'Changed the Accounts settings' );
	return array( 'ok' => true );
}
function s2s_api_books_done( $q ) {
	$in  = (array) $q->get_json_params();
	$y   = (int) ( $in['year'] ?? 0 );
	$key = s2s_pick( $in['key'] ?? '', S2S_TAXKEY, '' );
	if ( '' === $key || $y < 2000 || $y > 2100 ) { return s2s_err( 'That item is not on the list.' ); }
	$all = (array) get_option( 's2s_books_done', array() );
	if ( empty( $in['done'] ) ) { unset( $all[ $y ][ $key ] ); } else { $all[ $y ][ $key ] = array( 'by' => get_current_user_id(), 'at' => s2s_now() ); }
	update_option( 's2s_books_done', $all, false );
	return array( 'ok' => true );
}
