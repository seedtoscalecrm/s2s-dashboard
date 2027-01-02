<?php
/** Every read and write goes through here, and every one checks who is asking. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const S2S_STAGES   = array( 'Active', 'Prospect', 'On hold', 'Past', 'To confirm' );
const S2S_CHANNELS = array( 'Email', 'Call', 'WhatsApp', 'Meeting', 'Social message', 'Other' );
const S2S_AREAS    = array( 'Client work', 'Follow-up', 'Recruitment', 'Business development', 'Content', 'Admin', 'Other' );
const S2S_STATUS   = array( 'To do', 'Doing', 'Waiting on client', 'Done' );

function s2s_err( $msg, $code = 400 ) { return new WP_Error( 's2s_error', $msg, array( 'status' => $code ) ); }
/** Address parts only: a field in the body can never stand in for them. */
function s2s_url( $q, $k ) { return $q->get_url_params()[ $k ] ?? ''; }
function s2s_deny() { return s2s_err( 'You do not have access to do that.', 403 ); }

add_action( 'rest_api_init', function () {
	$any   = function () { return '' !== s2s_role( get_current_user_id() ); };
	$owner = function () { return 'owner' === s2s_role( get_current_user_id() ); };
	$r     = function ( $path, $method, $cb, $perm ) {
		register_rest_route( 's2s/v1', $path, array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $perm ) );
	};
	$r( '/state', 'GET', 's2s_api_state', $any );
	$boss  = function () { return s2s_sees_all( get_current_user_id() ); };
	$r( '/(?P<kind>clients|log|tasks|comments|inquiries)', 'POST', 's2s_api_save', $any );
	$r( '/(?P<kind>clients|log|tasks|inquiries)/(?P<id>\d+)', 'POST', 's2s_api_save', $any );
	$r( '/clients/(?P<id>\d+)/team', 'POST', 's2s_api_team', $boss );
	$r( '/history', 'GET', 's2s_api_history', $any );
	$r( '/main-clients', 'POST', 's2s_api_main_clients', $boss );
	$r( '/clear-done', 'POST', 's2s_api_clear_done', $any );
	$r( '/repo', 'POST', 's2s_api_repo', $owner );
	$r( '/backup', 'GET', 's2s_api_backup', $owner );
	$r( '/drive', 'POST', 's2s_api_drive', $owner );
	$r( '/intake-key', 'POST', 's2s_api_intake_key', $owner );
	$r( '/intake', 'POST', 's2s_api_intake', 's2s_intake_allowed' );
	$r( '/(?P<kind>clients|log|tasks|comments|inquiries)/(?P<id>\d+)', 'DELETE', 's2s_api_delete', $any );
	$r( '/people', 'POST', 's2s_api_person', $owner );
	$r( '/people/(?P<id>\d+)', 'POST', 's2s_api_person', $owner );
	$r( '/people/(?P<id>\d+)/invite', 'POST', function ( $q ) {
		$u = get_userdata( (int) s2s_url( $q, 'id' ) );
		return $u && in_array( s2s_role( $u->ID ), array( 'staff', 'manager' ), true ) ? s2s_invite( $u ) : s2s_deny();
	}, $owner );
	$r( '/security', 'GET', 's2s_api_security', $owner );
	$r( '/two-step/(?P<do>send|confirm)', 'POST', 's2s_api_two_step', $owner );
	$r( '/import', 'POST', 's2s_api_import', $owner );
} );
add_filter( 'rest_post_dispatch', function ( $res, $server, $q ) {
	if ( 0 === strpos( $q->get_route(), '/s2s/' ) ) { $res->header( 'Cache-Control', 'no-store, private' ); }
	return $res;
}, 10, 3 );

/* ---- Cleaning input ---- */
function s2s_line( $v, $max = 200 ) { return trim( preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', s2s_text( $v, $max ) ) ); }
function s2s_text( $v, $max = 8000 ) {
	if ( ! is_scalar( $v ) ) { return ''; }
	$v = str_replace( "\r\n", "\n", wp_check_invalid_utf8( (string) $v ) );
	return trim( mb_substr( preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v ), 0, $max ) );
}
function s2s_pick( $v, $list, $else ) { return in_array( $v, $list, true ) ? $v : $else; }
function s2s_link( $v ) { $v = s2s_line( $v, 500 ); return 0 === strpos( $v, 'https://' ) && preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/i', (string) wp_parse_url( $v, PHP_URL_HOST ) ) ? esc_url_raw( $v ) : ''; }
function s2s_day( $v ) { return is_string( $v ) && preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/', $v, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $v : ''; }
function s2s_row( $t, $id ) { global $wpdb; return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . s2s_t( $t ) . ' WHERE id = %d', $id ) ); }

/* ---- Reading ---- */
function s2s_api_state() {
	global $wpdb;
	$me   = get_current_user_id();
	$all  = s2s_sees_all( $me );
	$mine = $all ? null : s2s_client_ids( $me );
	$in   = $all ? '' : ' WHERE client_id IN (' . ( $mine ? implode( ',', $mine ) : '0' ) . ')';
	$inc  = $all ? '' : ' WHERE id IN (' . ( $mine ? implode( ',', $mine ) : '0' ) . ')';
	$num  = function ( $rows, $ints ) {
		foreach ( $rows as $r ) { foreach ( $ints as $k ) { $r->$k = (int) $r->$k; } }
		return $rows;
	};
	$bd     = s2s_sees_bd( $me );
	$access = array();
	foreach ( $wpdb->get_results( 'SELECT * FROM ' . s2s_t( 'access' ) ) as $a ) { $access[ (int) $a->client_id ][] = (int) $a->user_id; }
	$shots  = array();
	foreach ( $wpdb->get_results( 'SELECT user_id, kind, stamp FROM ' . s2s_t( 'photos' ) ) as $p ) { $shots[ (int) $p->user_id ][ $p->kind ] = $p->stamp; }
	$people = array();
	foreach ( s2s_people() as $u ) {
		$role = s2s_role( $u->ID );
		$off  = '' === $role;
		$p    = array( 'id' => $u->ID, 'name' => s2s_plain_name( $u->display_name ), 'role' => $off ? ( in_array( 's2s_manager', $u->roles, true ) ? 'manager' : 'staff' ) : s2s_shown_role( $u->ID ), 'off' => $off, 'face' => $shots[ $u->ID ]['face'] ?? '' );
		if ( $all ) {
			$p['email']   = $u->user_email;
			$p['pending'] = 'owner' !== $role && ! get_user_meta( $u->ID, 's2s_joined', true );
			$p['clients'] = s2s_client_ids( $u->ID );
			$p['bd']      = $off ? '1' === (string) get_user_meta( $u->ID, 's2s_bd', true ) : s2s_sees_bd( $u->ID );
		}
		if ( $me === s2s_owner_id() ) { $p['pass_at'] = (string) get_user_meta( $u->ID, 's2s_pass_at', true ); $p['reset'] = (string) get_user_meta( $u->ID, 's2s_reset', true ); }
		$people[] = $p;
	}
	$clients = $num( $wpdb->get_results( 'SELECT * FROM ' . s2s_t( 'clients' ) . $inc . ' ORDER BY name' ), array( 'id', 'lead_id' ) );
	foreach ( $clients as $c ) { $c->people = $access[ $c->id ] ?? array(); }
	$tasks = $num( $wpdb->get_results( 'SELECT * FROM ' . s2s_t( 'tasks' ) . " WHERE status <> 'Done' ORDER BY id" ), array( 'id', 'client_id', 'owner_id', 'user_id', 'cleared' ) );
	$done  = $num( $wpdb->get_results( 'SELECT * FROM ' . s2s_t( 'tasks' ) . " WHERE status = 'Done' ORDER BY updated_at DESC LIMIT 1000" ), array( 'id', 'client_id', 'owner_id', 'user_id', 'cleared' ) );
	return array(
		'me'       => array( 'id' => $me, 'role' => s2s_shown_role( $me ), 'bd' => $bd, 'name' => s2s_name( $me ), 'call' => s2s_call( $me ), 'theme' => (string) get_user_meta( $me, 's2s_theme', true ), 'cover' => $shots[ $me ]['cover'] ?? '' ),
		'people'   => $people,
		'clients'  => $clients,
		'log'      => $num( $wpdb->get_results( 'SELECT * FROM ' . s2s_t( 'log' ) . $in . ' ORDER BY day DESC, id DESC LIMIT 3000' ), array( 'id', 'client_id', 'user_id', 'needs_reply', 'answered' ) ),
		'tasks'    => array_values( array_filter( array_merge( $tasks, $done ), function ( $t ) use ( $me, $all, $mine, $bd ) {
			return $all || ( $t->client_id ? in_array( $t->client_id, $mine, true ) : in_array( $me, array( $t->owner_id, $t->user_id ), true ) || ( $bd && 'Business development' === $t->area ) );
		} ) ),
		'comments' => $num( $wpdb->get_results( 'SELECT * FROM ' . s2s_t( 'comments' ) . $in . ' ORDER BY id DESC LIMIT 3000' ), array( 'id', 'client_id', 'user_id' ) ),
		'inquiries' => $num( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . s2s_t( 'inquiries' ) . ' WHERE %d = 1 OR owner_id = %d OR user_id = %d ORDER BY cleared, id DESC LIMIT 1000', $all ? 1 : 0, $me, $me ) ), array( 'id', 'owner_id', 'user_id', 'cleared' ) ),
		'files'    => s2s_files_state( $me ),
		'drive'    => (string) get_option( 's2s_drive', '' ),
		'two_step' => s2s_two_step_on() && class_exists( 'Two_Factor_Core' ),
	);
}

/* ---- Writing ---- */
function s2s_api_save( $q ) {
	global $wpdb;
	$me   = get_current_user_id();
	$kind = s2s_url( $q, 'kind' );
	$id   = (int) s2s_url( $q, 'id' );
	$in   = (array) $q->get_json_params();
	$old  = $id ? s2s_row( $kind, $id ) : null;
	if ( $id && ! $old ) { return s2s_err( 'That entry no longer exists.', 404 ); }
	$has = function ( $k ) use ( $in ) { return array_key_exists( $k, $in ); };
	$d   = array();

	if ( 'clients' === $kind ) {
		if ( $id ? ! s2s_can_client( $me, $id ) : ! s2s_sees_all( $me ) ) { return s2s_deny(); }
		foreach ( array( 'name' => 200, 'industry' => 200, 'services' => 400, 'contact' => 200, 'email' => 200 ) as $k => $max ) {
			if ( $has( $k ) ) { $d[ $k ] = s2s_line( $in[ $k ], $max ); }
		}
		if ( $has( 'link' ) ) { $d['link'] = s2s_link( $in['link'] ); if ( '' === $d['link'] && '' !== s2s_line( $in['link'] ) ) { return s2s_err( 'Paste the full link, starting with https://' ); } }
		if ( $has( 'notes' ) || ! $id ) { $d['notes'] = s2s_text( $in['notes'] ?? '' ); }
		if ( $has( 'stage' ) || ! $id ) { $d['stage'] = s2s_pick( $in['stage'] ?? '', S2S_STAGES, $old->stage ?? 'Prospect' ); }
		if ( ( $id && isset( $d['name'] ) && '' === $d['name'] ) || ( ! $id && empty( $d['name'] ) ) ) { return s2s_err( 'Add the client name first.' ); }
		if ( $has( 'lead_id' ) && (int) $in['lead_id'] !== (int) ( $old->lead_id ?? 0 ) ) {
			$lead = (int) $in['lead_id'];
			if ( ! s2s_sees_all( $me ) ) { return s2s_err( 'Only the owner or an admin can change the lead.', 403 ); }
			if ( $lead && ! s2s_role( $lead ) ) { return s2s_err( 'Choose a lead from the team.' ); }
			$d['lead_id'] = $lead;
		}
	} elseif ( 'log' === $kind ) {
		$cid = $old ? (int) $old->client_id : (int) ( $in['client_id'] ?? 0 );
		if ( ! s2s_can_client( $me, $cid ) ) { return s2s_deny(); }
		if ( ! s2s_row( 'clients', $cid ) ) { return s2s_err( 'Choose a client first.' ); }
		if ( $old && $has( 'client_id' ) && (int) $in['client_id'] !== $cid ) { return s2s_err( 'An entry stays with its client. Delete it and log it again under the right one.' ); }
		$edits = array_diff( array_keys( $in ), array( 'answered', 'needs_reply' ) );
		if ( $old && $edits && (int) $old->user_id !== $me && ! s2s_sees_all( $me ) ) { return s2s_err( 'Only the person who logged this can edit it.', 403 ); }
		if ( ! $id ) { $d['client_id'] = $cid; $d['user_id'] = $me; }
		if ( $has( 'kind' ) || ! $id ) { $d['kind'] = s2s_pick( $in['kind'] ?? '', array( 'reply', 'update' ), 'update' ); }
		if ( $has( 'channel' ) || ! $id ) { $d['channel'] = s2s_pick( $in['channel'] ?? '', S2S_CHANNELS, 'Other' ); }
		if ( $has( 'day' ) || ! $id ) { $d['day'] = s2s_day( $in['day'] ?? '' ); if ( ! $d['day'] ) { return s2s_err( 'Add the date first.' ); } }
		if ( $has( 'body' ) || ! $id ) { $d['body'] = s2s_text( $in['body'] ?? '' ); if ( '' === $d['body'] ) { return s2s_err( 'Write what was said or done first.' ); } }
		foreach ( array( 'needs_reply', 'answered' ) as $k ) { if ( $has( $k ) ) { $d[ $k ] = empty( $in[ $k ] ) ? 0 : 1; } }
		if ( 'update' === ( $d['kind'] ?? $old->kind ) ) { $d['needs_reply'] = 0; }
	} elseif ( 'tasks' === $kind ) {
		if ( $old && ! s2s_can_task( $me, $old ) ) { return s2s_deny(); }
		$cid = $has( 'client_id' ) ? (int) $in['client_id'] : (int) ( $old->client_id ?? 0 );
		if ( $cid && ( ! s2s_can_client( $me, $cid ) || ! s2s_row( 'clients', $cid ) ) ) { return s2s_deny(); }
		$own = $has( 'owner_id' ) ? (int) $in['owner_id'] : (int) ( $old->owner_id ?? 0 );
		if ( $own && ( $own !== (int) ( $old->owner_id ?? 0 ) || $cid !== (int) ( $old->client_id ?? 0 ) ) ) {
			if ( ! s2s_role( $own ) ) { return s2s_err( 'Choose an owner from the team.' ); }
			if ( $cid && ! s2s_can_client( $own, $cid ) ) {
				if ( ! s2s_sees_all( $me ) ) { return s2s_err( s2s_name( $own ) . ' cannot see this client yet. Ask an admin to assign it first.' ); }
				s2s_grant( $own, $cid );
			}
		}
		$d['client_id'] = $cid;
		$d['owner_id']  = $own;
		if ( $has( 'title' ) || ! $id ) { $d['title'] = s2s_line( $in['title'] ?? '', 400 ); if ( '' === $d['title'] ) { return s2s_err( 'Say what needs doing first.' ); } }
		if ( $has( 'link' ) ) { $d['link'] = s2s_link( $in['link'] ); if ( '' === $d['link'] && '' !== s2s_line( $in['link'] ) ) { return s2s_err( 'Paste the full link, starting with https://' ); } }
		if ( $has( 'details' ) ) { $d['details'] = s2s_text( $in['details'], 4000 ); }
		if ( $has( 'area' ) || ! $id ) { $d['area'] = s2s_pick( $in['area'] ?? '', S2S_AREAS, $old->area ?? ( $cid ? 'Client work' : 'Other' ) ); }
		if ( $has( 'due' ) ) { $d['due'] = s2s_day( $in['due'] ); }
		if ( $has( 'status' ) || ! $id ) { $d['status'] = s2s_pick( $in['status'] ?? '', S2S_STATUS, $old->status ?? 'To do' ); if ( 'Done' !== $d['status'] ) { $d['cleared'] = 0; } }
		if ( ! $id ) { $d['user_id'] = $me; }
	} elseif ( 'inquiries' === $kind ) {
		if ( $old && ! s2s_can_inquiry( $me, $old ) ) { return s2s_deny(); }
		foreach ( array( 'name' => 200, 'email' => 200, 'phone' => 60, 'source' => 100 ) as $k => $max ) { if ( $has( $k ) ) { $d[ $k ] = s2s_line( $in[ $k ], $max ); } }
		if ( ( $id && isset( $d['name'] ) && '' === $d['name'] ) || ( ! $id && empty( $d['name'] ) ) ) { return s2s_err( 'Add who the inquiry is from first.' ); }
		if ( $has( 'body' ) || ! $id ) { $d['body'] = s2s_text( $in['body'] ?? '' ); }
		if ( $has( 'cleared' ) ) { $d['cleared'] = empty( $in['cleared'] ) ? 0 : 1; }
		if ( $has( 'owner_id' ) ) { $d['owner_id'] = (int) $in['owner_id']; if ( $d['owner_id'] && ! s2s_role( $d['owner_id'] ) ) { return s2s_err( 'Choose someone from the team.' ); } }
		if ( ! $id ) { $d['user_id'] = $me; }
	} else {
		return s2s_comment( $me, $in );
	}

	if ( 'log' !== $kind ) { $d['updated_at'] = s2s_now(); }
	if ( $id ) { $ok = $wpdb->update( s2s_t( $kind ), $d, array( 'id' => $id ) ); }
	else { $d['created_at'] = s2s_now(); $ok = $wpdb->insert( s2s_t( $kind ), $d ); $id = (int) $wpdb->insert_id; }
	if ( false === $ok ) { return s2s_err( 'That did not save. Try again.', 500 ); }
	if ( $old ) {
		$now = s2s_row( $kind, $id );
		if ( isset( $old->cleared ) && (int) $old->cleared !== (int) $now->cleared ) { s2s_history( $kind, $now, $now->cleared ? 'Cleared' : 'Brought back' ); }
		elseif ( 'tasks' === $kind && $old->status !== $now->status && in_array( 'Done', array( $old->status, $now->status ), true ) ) { s2s_history( $kind, $now, 'Done' === $now->status ? 'Finished' : 'Reopened' ); }
		if ( 'log' === $kind && (int) $old->answered !== (int) $now->answered ) { s2s_history( $kind, $now, $now->answered ? 'Answered' : 'Reopened' ); }
	}
	foreach ( array( 'clients' => array( 'lead_id', 'Lead' ), 'tasks' => array( 'owner_id', 'Assigned person' ), 'inquiries' => array( 'owner_id', 'Assigned person' ) ) as $k => $f ) {
		if ( $k === $kind && isset( $d[ $f[0] ] ) && (int) $d[ $f[0] ] !== (int) ( $old->{$f[0]} ?? 0 ) ) { s2s_assigned( $kind, s2s_row( $kind, $id ), s2s_moved( $f[1], $old->{$f[0]} ?? 0, $d[ $f[0] ] ) ); }
	}
	if ( ! empty( $d['lead_id'] ) ) { s2s_grant( $d['lead_id'], $id ); }
	if ( 'clients' === $kind ) { s2s_audit( ( $old ? 'Edited client ' : 'Added client ' ) . ( $d['name'] ?? $old->name ) ); }
	$out = array( 'id' => $id );
	$own = (int) ( $d['owner_id'] ?? 0 );
	if ( 'tasks' === $kind && $own && $own !== $me && $own !== (int) ( $old->owner_id ?? 0 ) && s2s_role( $own ) ) { $out['told'] = s2s_tell_owner( $own, $id ); }
	if ( 'inquiries' === $kind && $own && $own !== $me && $own !== (int) ( $old->owner_id ?? 0 ) ) {
		$q2 = s2s_row( 'inquiries', $id );
		$out['told'] = s2s_tell( $own, 'An inquiry for you: ' . $q2->name, s2s_name( $me ) . " asked you to handle an inquiry:\n\nFrom: " . $q2->name . ( $q2->email ? ' (' . $q2->email . ')' : '' ) . "\n\n" . $q2->body, '/?view=inquiries' );
	}
	return $out;
}
/** One plain email to a team member. */
function s2s_tell( $to, $subject, $body, $path = '/' ) {
	$u    = get_userdata( $to );
	$sent = wp_mail( $u->user_email, s2s_line( $subject ), 'Hi ' . strtok( $u->display_name, ' ' ) . ",\n\n" . $body . "\n\nOpen it here:\n" . home_url( $path ) . "\n\nS2S Operations Centre" );
	return $sent ? 'Saved. ' . $u->display_name . ' has been emailed.' : 'Saved, but the email to ' . $u->display_name . ' did not send.';
}
/** Email someone at their registered address when a task becomes theirs. */
function s2s_tell_owner( $own, $id ) {
	$t = s2s_row( 'tasks', $id );
	$c = (int) $t->client_id ? s2s_row( 'clients', $t->client_id ) : null;
	return s2s_tell( $own, 'New task for you: ' . $t->title, s2s_name( get_current_user_id() ) . " gave you a task:\n\n" . $t->title . "\nClient: " . ( $c ? $c->name : 'S2S internal' ) . "\nDue: " . ( $t->due ? wp_date( 'F j, Y', strtotime( $t->due . ' 12:00 UTC' ), new DateTimeZone( 'UTC' ) ) : 'no date set' ) . ( $t->details ? "\n\n" . $t->details : '' ), $c ? '/?client=' . $c->id : '/' );
}

function s2s_grant( $user_id, $client_id ) {
	global $wpdb;
	if ( in_array( (int) $client_id, s2s_client_ids( $user_id ), true ) ) { return; }
	$wpdb->insert( s2s_t( 'access' ), array( 'client_id' => $client_id, 'user_id' => $user_id ) );
	s2s_audit( 'Gave ' . s2s_name( $user_id ) . ' access to ' . ( s2s_row( 'clients', $client_id )->name ?? '' ) );
	s2s_assigned( 'clients', s2s_row( 'clients', $client_id ), 'Added ' . s2s_name( $user_id ) . ' to the team' );
}

function s2s_api_delete( $q ) {
	global $wpdb;
	$me   = get_current_user_id();
	$kind = s2s_url( $q, 'kind' );
	$row  = s2s_row( $kind, (int) s2s_url( $q, 'id' ) );
	if ( ! $row ) { return array( 'ok' => true ); }
	if ( 'clients' === $kind ) { $ok = 'owner' === s2s_role( $me ); }
	elseif ( 'inquiries' === $kind ) { $ok = s2s_sees_all( $me ); }
	elseif ( 'tasks' === $kind ) { $ok = s2s_can_task( $me, $row ) && ( s2s_sees_all( $me ) || (int) $row->user_id === $me ); }
	else { $ok = s2s_can_client( $me, $row->client_id ) && ( s2s_sees_all( $me ) || (int) $row->user_id === $me ); }
	if ( ! $ok ) { return s2s_err( 'Only the person who added this, or the owner, can delete it.', 403 ); }
	if ( 'clients' === $kind && (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . s2s_t( 'signs' ) . " WHERE client_id = %d AND status = 'Signed'", $row->id ) ) ) { return s2s_err( 'This client has signed documents. Move them to Past instead. To delete them for good, delete the signed files first.' ); }
	s2s_history( $kind, $row, 'Deleted' );
	$wpdb->delete( s2s_t( $kind ), array( 'id' => $row->id ) );
	if ( 'clients' === $kind ) {
		foreach ( array( 'log', 'tasks', 'comments', 'access', 'files', 'signs' ) as $t ) { $wpdb->delete( s2s_t( $t ), array( 'client_id' => $row->id ) ); }
	}
	s2s_audit( 'Deleted ' . array( 'clients' => 'client', 'log' => 'entry', 'tasks' => 'task', 'comments' => 'comment', 'inquiries' => 'inquiry from' )[ $kind ] . ': ' . mb_substr( $row->name ?? $row->title ?? $row->body, 0, 120 ) );
	return array( 'ok' => true );
}

/* ---- Comments, with an email to anyone named ---- */
function s2s_comment( $me, $in ) {
	global $wpdb;
	$cid = (int) ( $in['client_id'] ?? 0 );
	if ( ! s2s_can_client( $me, $cid ) ) { return s2s_deny(); }
	$client = s2s_row( 'clients', $cid );
	$body   = s2s_text( $in['body'] ?? '' );
	if ( ! $client || '' === $body ) { return s2s_err( 'Write a comment first.' ); }
	if ( false === $wpdb->insert( s2s_t( 'comments' ), array( 'client_id' => $cid, 'user_id' => $me, 'body' => $body, 'created_at' => s2s_now() ) ) ) { return s2s_err( 'That did not save. Try again.', 500 ); }
	$out = array( 'id' => (int) $wpdb->insert_id, 'emailed' => array(), 'failed' => array(), 'blocked' => array() );
	foreach ( s2s_mentions( $body ) as $u ) {
		if ( $u->ID === $me ) { continue; }
		if ( ! s2s_can_client( $u->ID, $cid ) ) { $out['blocked'][] = $u->display_name; continue; }
		$sent = wp_mail( $u->user_email, s2s_line( s2s_name( $me ) . ' mentioned you on ' . $client->name ),
			"Hi " . strtok( $u->display_name, ' ' ) . ",\n\n" . s2s_name( $me ) . ' wrote on ' . $client->name . ":\n\n" . $body . "\n\nOpen the client to answer:\n" . home_url( '/?client=' . $cid ) . "\n\nS2S Operations Centre" );
		$out[ $sent ? 'emailed' : 'failed' ][] = $u->display_name;
	}
	return $out;
}
/** People named with @First or @First Last. A first name two people share needs the full name. */
function s2s_mentions( $body ) {
	$active = array_filter( s2s_people(), function ( $u ) { return '' !== s2s_role( $u->ID ); } );
	$first  = array_count_values( array_map( function ( $u ) { return mb_strtolower( strtok( $u->display_name, ' ' ) ); }, $active ) );
	return array_values( array_filter( $active, function ( $u ) use ( $body, $first ) {
		$f    = strtok( $u->display_name, ' ' );
		$tags = 1 === $first[ mb_strtolower( $f ) ] ? array( $u->display_name, $f ) : array( $u->display_name );
		foreach ( $tags as $t ) { if ( preg_match( '/(?<![\p{L}\p{N}])@' . preg_quote( $t, '/' ) . '(?![\p{L}\p{N}])/iu', $body ) ) { return true; } }
		return false;
	} ) );
}

/* ---- Staff: owner only ---- */
function s2s_api_person( $q ) {
	global $wpdb;
	$id = (int) s2s_url( $q, 'id' );
	$in = (array) $q->get_json_params();
	if ( $id && ( $id === s2s_owner_id() || ! array_intersect( array( 's2s_staff', 's2s_manager' ), get_userdata( $id )->roles ?? array() ) ) ) { return s2s_deny(); }
	$role  = isset( $in['role'] ) ? ( in_array( $in['role'], array( 'manager', 'accounts' ), true ) ? 's2s_manager' : 's2s_staff' ) : null;
	$cash  = 'accounts' === ( $in['role'] ?? '' );
	$label = array( 's2s_manager' => $cash ? 'an account admin' : 'an admin', 's2s_staff' => 'staff' )[ $role ?: 's2s_staff' ];
	$first = null;
	$moved = false;
	if ( $id && isset( $in['email'] ) ) { // A wrong address: everything we send, sign-in codes included, goes to the new one.
		$u     = get_userdata( $id );
		$email = sanitize_email( $in['email'] );
		if ( ! is_email( $email ) ) { return s2s_err( 'Add a working email address.' ); }
		if ( strtolower( $email ) !== strtolower( $u->user_email ) ) {
			$taken = array_filter( array( (int) email_exists( $email ), (int) username_exists( $email ) ), function ( $x ) use ( $id ) { return $x && $x !== $id; } );
			if ( $taken ) { return s2s_err( 'Someone already uses that email here.' ); }
			add_filter( 'send_email_change_email', '__return_false' );
			$ok = wp_update_user( array( 'ID' => $id, 'user_email' => $email ) );
			if ( is_wp_error( $ok ) ) { return s2s_err( $ok->get_error_message() ); }
			WP_Session_Tokens::get_instance( $id )->destroy_all();
			$wpdb->update( $wpdb->users, array( 'user_activation_key' => '' ), array( 'ID' => $id ) ); // Links sent to the old address stop working.
			clean_user_cache( $id );
			s2s_audit( 'Changed the email for ' . s2s_name( $id ) . ' from ' . $u->user_email . ' to ' . $email );
			$moved = true;
		}
	}
	if ( ! $id ) {
		if ( ! s2s_two_step_on() || ! class_exists( 'Two_Factor_Core' ) ) { return s2s_err( 'Turn on two-step sign-in under Security before you add staff.' ); }
		$name  = s2s_line( $in['name'] ?? '', 100 );
		$email = sanitize_email( $in['email'] ?? '' );
		if ( '' === $name ) { return s2s_err( 'Add their name first.' ); }
		if ( ! is_email( $email ) ) { return s2s_err( 'Add a working email address.' ); }
		if ( email_exists( $email ) || username_exists( $email ) ) { return s2s_err( 'Someone already uses that email here.' ); }
		$id = wp_insert_user( array( 'user_login' => $email, 'user_email' => $email, 'user_pass' => wp_generate_password( 40, true, true ), 'display_name' => $name, 'nickname' => $name, 'first_name' => strtok( $name, ' ' ), 'user_nicename' => 'member-' . strtolower( wp_generate_password( 10, false ) ), 'role' => $role ?: 's2s_staff' ) );
		if ( is_wp_error( $id ) ) { return s2s_err( $id->get_error_message() ); }
		if ( $cash ) { update_user_meta( $id, 's2s_money', '1' ); }
		s2s_audit( 'Added ' . $name . ' as ' . $label );
		$first = true;
	} elseif ( $role && ( ! in_array( $role, get_userdata( $id )->roles, true ) || $cash !== ( '1' === (string) get_user_meta( $id, 's2s_money', true ) ) ) ) {
		if ( $cash ) { update_user_meta( $id, 's2s_money', '1' ); } else { delete_user_meta( $id, 's2s_money' ); }
		if ( ! in_array( $role, get_userdata( $id )->roles, true ) ) { ( new WP_User( $id ) )->set_role( $role ); }
		s2s_audit( 'Made ' . s2s_name( $id ) . ' ' . $label );
	}
	if ( isset( $in['clients'] ) && is_array( $in['clients'] ) ) {
		$want = array_unique( array_map( 'absint', $in['clients'] ) );
		$have = s2s_client_ids( $id );
		foreach ( array_diff( $want, $have ) as $c ) { if ( s2s_row( 'clients', $c ) ) { s2s_grant( $id, $c ); } }
		foreach ( array_diff( $have, $want ) as $c ) {
			$wpdb->delete( s2s_t( 'access' ), array( 'client_id' => $c, 'user_id' => $id ) );
			$was = s2s_row( 'clients', $c );
			if ( $was && (int) $was->lead_id === $id ) { s2s_assigned( 'clients', $was, s2s_moved( 'Lead', $id, 0 ) ); }
			s2s_assigned( 'clients', $was, 'Removed ' . s2s_name( $id ) . ' from the team' );
			$wpdb->update( s2s_t( 'clients' ), array( 'lead_id' => 0 ), array( 'id' => $c, 'lead_id' => $id ) );
			s2s_audit( 'Removed ' . s2s_name( $id ) . ' from ' . ( s2s_row( 'clients', $c )->name ?? 'a deleted client' ) );
		}
	}
	if ( isset( $in['bd'] ) && (bool) $in['bd'] !== ( '1' === (string) get_user_meta( $id, 's2s_bd', true ) ) ) {
		if ( $in['bd'] ) { update_user_meta( $id, 's2s_bd', '1' ); } else { delete_user_meta( $id, 's2s_bd' ); }
		s2s_audit( ( $in['bd'] ? 'Opened' : 'Closed' ) . ' Business development for ' . s2s_name( $id ) );
	}
	if ( isset( $in['off'] ) ) {
		if ( $in['off'] ) {
			update_user_meta( $id, 's2s_off', 1 );
			WP_Session_Tokens::get_instance( $id )->destroy_all();
			$wpdb->update( $wpdb->users, array( 'user_activation_key' => '' ), array( 'ID' => $id ) );
			clean_user_cache( $id );
			s2s_audit( 'Switched off ' . s2s_name( $id ) );
		} else {
			delete_user_meta( $id, 's2s_off' );
			s2s_audit( 'Switched ' . s2s_name( $id ) . ' back on' );
		}
	}
	if ( $first ) {
		$sent = s2s_invite( get_userdata( $id ) );
		return array( 'id' => $id, 'invited' => ! is_wp_error( $sent ) );
	}
	if ( $moved && '' !== s2s_role( $id ) && ! get_user_meta( $id, 's2s_joined', true ) ) {
		$sent = s2s_invite( get_userdata( $id ) );
		return array( 'id' => $id, 'again' => ! is_wp_error( $sent ) );
	}
	return array( 'id' => $id );
}
function s2s_invite( $u ) {
	$GLOBALS['s2s_own_link'] = true;
	$key = get_password_reset_key( $u );
	$GLOBALS['s2s_own_link'] = false;
	if ( is_wp_error( $key ) ) { return s2s_err( 'The invitation could not be created. Try again.' ); }
	$link = network_site_url( 'wp-login.php?action=rp&key=' . $key . '&login=' . rawurlencode( $u->user_login ), 'login' );
	$sent = wp_mail( $u->user_email, 'Your S2S Operations Centre login', 'Hi ' . strtok( $u->display_name, ' ' ) . ",\n\n" . s2s_name( s2s_owner_id() ) . " has set up your login for the S2S Operations Centre, where we keep track of our clients.\n\nSet your own password here. The link works once and expires in 48 hours:\n" . $link . "\n\nThen sign in at " . home_url( '/' ) . " with this email address. Each time you sign in, we'll email you a short code to enter.\n\nPlease don't share your password with anyone, including the team.\n\nS2S Growth" );
	if ( ! $sent ) { return s2s_err( 'The account is ready, but the invitation email did not send. Check the site can send email, then resend it.', 502 ); }
	s2s_audit( 'Sent an invitation to ' . $u->display_name );
	return array( 'ok' => true );
}
add_action( 'after_password_reset', function ( $user ) { update_user_meta( $user->ID, 's2s_joined', 1 ); } );

/* ---- Security page: owner only ---- */
function s2s_api_security() {
	global $wpdb;
	$others = array();
	foreach ( get_users( array( 'role' => 'administrator' ) ) as $u ) { if ( $u->ID !== s2s_owner_id() ) { $others[] = $u->user_login; } }
	$me = wp_get_current_user();
	return array(
		'two_step'     => s2s_two_step_on() && class_exists( 'Two_Factor_Core' ),
		'plugin'       => class_exists( 'Two_Factor_Core' ),
		'https'        => 0 === strpos( home_url(), 'https://' ) && is_ssl(),
		'other_admins' => $others,
		'my_email'     => $me->user_email,
		'recovery'     => defined( 'S2S_OPS_RECOVERY' ) && S2S_OPS_RECOVERY,
		'version'      => S2S_OPS_VERSION,
		'repo'         => (string) get_option( 's2s_repo', '' ),
		'newer'        => get_site_transient( 'update_plugins' )->response[ plugin_basename( S2S_OPS_FILE ) ]->new_version ?? '',
		'updates'      => admin_url( 'update-core.php?force-check=1' ),
		'digest'       => s2s_digest_how(),
		'intake'       => (bool) get_option( 's2s_intake' ),
		'can_import'   => ! (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . s2s_t( 'clients' ) ),
		'audit'        => array_map( function ( $a ) { return array( 'who' => $a->user_id ? s2s_name( $a->user_id ) : 'Someone not signed in', 'what' => $a->action, 'at' => $a->created_at ); }, $wpdb->get_results( 'SELECT * FROM ' . s2s_t( 'audit' ) . ' ORDER BY id DESC LIMIT 200' ) ),
	);
}
/** Turning it on needs a code that reached the owner's inbox, so a site that cannot send email never locks anyone out. */
function s2s_api_two_step( $q ) {
	if ( ! class_exists( 'Two_Factor_Core' ) ) { return s2s_err( 'Turn on the Two Factor plugin first.' ); }
	$u = wp_get_current_user();
	if ( 'send' === s2s_url( $q, 'do' ) ) {
		$code = (string) random_int( 10000000, 99999999 );
		set_transient( 's2s_setup_code', array( wp_hash( $code ), 0 ), 15 * MINUTE_IN_SECONDS );
		return wp_mail( $u->user_email, 'Your S2S setup code', "Enter this code to turn on two-step sign-in:\n\n" . $code . "\n\nIt expires in 15 minutes." ) ? array( 'ok' => true ) : s2s_err( 'This site could not send the email. Fix email sending in SiteGround, then try again.', 502 );
	}
	$have = get_transient( 's2s_setup_code' );
	$code = preg_replace( '/\D/', '', (string) ( $q->get_json_params()['code'] ?? '' ) );
	if ( ! is_array( $have ) || $have[1] >= 5 ) { return s2s_err( 'That code has expired. Send a new one.' ); }
	if ( ! hash_equals( $have[0], wp_hash( $code ) ) ) {
		set_transient( 's2s_setup_code', array( $have[0], $have[1] + 1 ), 15 * MINUTE_IN_SECONDS );
		return s2s_err( 'That code is not right. Check the latest email.' );
	}
	delete_transient( 's2s_setup_code' );
	update_option( 's2s_two_step', 1 );
	s2s_audit( 'Turned on two-step sign-in for everyone' );
	return array( 'ok' => true );
}

/* ---- Who works on a client: owner and managers ---- */
function s2s_api_team( $q ) {
	global $wpdb;
	$me = get_current_user_id();
	$c  = s2s_row( 'clients', (int) s2s_url( $q, 'id' ) );
	$in = (array) $q->get_json_params();
	if ( ! $c || ! is_array( $in['people'] ?? null ) ) { return s2s_err( 'That client no longer exists.', 404 ); }
	$lead = (int) ( $in['lead_id'] ?? $c->lead_id );
	$want = array_unique( array_filter( array_merge( array_map( 'absint', $in['people'] ), array( $lead ) ), 's2s_role' ) );
	if ( $lead && ! s2s_role( $lead ) ) { return s2s_err( 'Choose a lead from the team.' ); }
	$have = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM ' . s2s_t( 'access' ) . ' WHERE client_id = %d', $c->id ) ) );
	foreach ( array_diff( $have, $want ) as $u ) {
		$wpdb->delete( s2s_t( 'access' ), array( 'client_id' => $c->id, 'user_id' => $u ) );
		s2s_audit( 'Removed ' . s2s_name( $u ) . ' from ' . $c->name );
		s2s_assigned( 'clients', $c, 'Removed ' . s2s_name( $u ) . ' from the team' );
	}
	if ( $lead !== (int) $c->lead_id ) { s2s_assigned( 'clients', $c, s2s_moved( 'Lead', $c->lead_id, $lead ) ); }
	$wpdb->update( s2s_t( 'clients' ), array( 'lead_id' => $lead, 'updated_at' => s2s_now() ), array( 'id' => $c->id ) );
	$ok = array(); $bad = array();
	foreach ( array_diff( $want, $have ) as $u ) {
		s2s_grant( $u, $c->id );
		if ( $u === $me ) { continue; }
		$m = s2s_tell( $u, 'You are now on ' . $c->name, s2s_name( $me ) . ' assigned you to ' . $c->name . ( $u === $lead ? ' as the lead.' : '.' ), '/?client=' . $c->id );
		if ( false === strpos( $m, 'did not' ) ) { $ok[] = s2s_name( $u ); } else { $bad[] = s2s_name( $u ); }
	}
	return array( 'told' => trim( ( $ok ? 'Saved. Emailed ' . implode( ', ', $ok ) . '.' : 'Saved.' ) . ( $bad ? ' The email to ' . implode( ', ', $bad ) . ' did not send.' : '' ) ) );
}

/* ---- Main clients become Active and everyone else a prospect. Past clients are left alone. ---- */
function s2s_api_main_clients( $q ) {
	global $wpdb;
	$ids = $q->get_json_params()['ids'] ?? null;
	$ids = is_array( $ids ) ? array_filter( array_map( 'absint', $ids ) ) : array();
	if ( ! $ids ) { return s2s_err( 'Tick at least one main client.' ); }
	$up = 0; $down = 0;
	foreach ( $wpdb->get_results( 'SELECT id, name, stage FROM ' . s2s_t( 'clients' ) . " WHERE stage <> 'Past'" ) as $c ) {
		$to = in_array( (int) $c->id, $ids, true ) ? 'Active' : 'Prospect';
		if ( $to === $c->stage ) { continue; }
		$wpdb->update( s2s_t( 'clients' ), array( 'stage' => $to, 'updated_at' => s2s_now() ), array( 'id' => $c->id ) );
		s2s_audit( 'Moved ' . $c->name . ' from ' . $c->stage . ' to ' . $to );
		if ( 'Active' === $to ) { $up++; } else { $down++; }
	}
	return array( 'told' => 'Saved. ' . $up . ' moved to main clients and ' . $down . ' to prospects.' );
}

/* ---- Clearing finished tasks off the board. They stay in the records. ---- */
function s2s_api_clear_done() {
	global $wpdb;
	$me = get_current_user_id();
	$w  = array();
	if ( ! s2s_sees_all( $me ) ) { $w['owner_id'] = $me; }
	$n = 0;
	foreach ( $wpdb->get_results( 'SELECT * FROM ' . s2s_t( 'tasks' ) . " WHERE status = 'Done' AND cleared = 0" ) as $t ) {
		if ( isset( $w['owner_id'] ) && (int) $t->owner_id !== $me ) { continue; }
		if ( $wpdb->update( s2s_t( 'tasks' ), array( 'cleared' => 1 ), array( 'id' => $t->id, 'cleared' => 0 ) ) ) { s2s_history( 'tasks', $t, 'Cleared' ); $n++; }
	}
	return array( 'cleared' => $n );
}
/** Owner and managers see everything. Staff see their own actions and their own clients. */
function s2s_api_history() {
	global $wpdb;
	$me   = get_current_user_id();
	$mine = s2s_client_ids( $me );
	$w    = s2s_sees_all( $me ) ? ( s2s_sees_money( $me ) ? '1 = 1' : "kind <> 'money' AND NOT (kind = 'files' AND client_id = 0)" ) : "kind NOT IN ('money', 'files') AND (" . $wpdb->prepare( 'user_id = %d', $me ) . ( s2s_sees_bd( $me ) ? " OR kind = 'bd'" : '' ) . ( $mine ? ' OR client_id IN (' . implode( ',', $mine ) . ')' : '' ) . ')';
	$rows = $wpdb->get_results( 'SELECT * FROM ' . s2s_t( 'history' ) . " WHERE $w ORDER BY created_at DESC, id DESC LIMIT 2000" );
	$off  = array();
	foreach ( array( 'tasks', 'inquiries' ) as $t ) { $off[ $t ] = array_flip( $wpdb->get_col( 'SELECT id FROM ' . s2s_t( $t ) . ' WHERE cleared = 1' ) ); }
	$seen = array();
	foreach ( $rows as $r ) {
		$k       = $r->kind . $r->ref_id;
		$row     = isset( $off[ $r->kind ][ $r->ref_id ] ) && 'Cleared' === $r->action && ! isset( $seen[ $k ] ) ? s2s_row( $r->kind, $r->ref_id ) : null;
		$r->back = $row && ( 'tasks' === $r->kind ? s2s_can_task( $me, $row ) : s2s_can_inquiry( $me, $row ) );
		$r->who  = (int) $r->user_id ? s2s_name( $r->user_id ) : ( 'files' === $r->kind ? ( (int) $r->client_id ? 'The client' : 'The person signing' ) : 'Not recorded' );
		foreach ( array( 'id', 'ref_id', 'client_id', 'user_id' ) as $i ) { $r->$i = (int) $r->$i; }
		$seen[ $k ] = 1;
	}
	return $rows;
}
/** Every record in one file, for the owner to keep. No passwords, codes or keys. */
function s2s_api_backup() {
	global $wpdb;
	$out = array( 'format' => 's2s-backup-1', 'made' => s2s_now(), 'people' => array_map( function ( $u ) { return array( 'id' => $u->ID, 'name' => $u->display_name, 'email' => $u->user_email, 'role' => s2s_role( $u->ID ) ?: 'switched off' ); }, s2s_people() ) );
	foreach ( array( 'clients', 'log', 'tasks', 'comments', 'inquiries', 'access', 'history', 'audit', 'days', 'money', 'invoices', 'bd' ) as $t ) { $out[ $t ] = $wpdb->get_results( 'SELECT * FROM ' . s2s_t( $t ) ); }
	$out['files'] = $wpdb->get_results( 'SELECT id, client_id, name, label, private, bytes, hash, user_id, created_at FROM ' . s2s_t( 'files' ) );
	$out['signs'] = $wpdb->get_results( 'SELECT id, file_id, name, email, status, hash, ours, user_id, created_at, opened_at, signed_at, signed_name, ip, agent FROM ' . s2s_t( 'signs' ) );
	$out['receipts'] = $wpdb->get_results( 'SELECT id, money_id, name, bytes, user_id, created_at FROM ' . s2s_t( 'receipts' ) );
	s2s_audit( 'Downloaded a backup' );
	return $out;
}
function s2s_api_drive( $q ) {
	$v = s2s_line( $q->get_json_params()['link'] ?? '', 500 );
	$l = s2s_link( $v );
	if ( '' !== $v && '' === $l ) { return s2s_err( 'Paste the full link, starting with https://' ); }
	update_option( 's2s_drive', $l );
	return array( 'ok' => true );
}

/* ---- Website forms can drop an inquiry in with a private key. They can never read anything. ---- */
function s2s_api_intake_key() {
	$key = wp_generate_password( 40, false );
	update_option( 's2s_intake', wp_hash( $key ) );
	s2s_audit( 'Made a new key for website inquiries' );
	return array( 'key' => $key, 'url' => rest_url( 's2s/v1/intake' ) );
}
function s2s_intake_allowed( $q ) {
	$have = (string) get_option( 's2s_intake' );
	return '' !== $have && hash_equals( $have, wp_hash( (string) $q->get_header( 'x_s2s_key' ) ) );
}
function s2s_api_intake( $q ) {
	global $wpdb;
	$n = (int) get_transient( 's2s_intake_n' );
	if ( $n >= 60 ) { return s2s_err( 'Too many inquiries this hour.', 429 ); }
	set_transient( 's2s_intake_n', $n + 1, HOUR_IN_SECONDS );
	$p    = $q->get_params();
	$name = s2s_line( $p['name'] ?? '' );
	$mail = s2s_line( $p['email'] ?? '' );
	if ( '' === $name && '' === $mail ) { return s2s_err( 'A name or email is needed.' ); }
	$ok = $wpdb->insert( s2s_t( 'inquiries' ), array( 'name' => $name ?: $mail, 'email' => $mail, 'phone' => s2s_line( $p['phone'] ?? '', 60 ), 'source' => s2s_line( $p['source'] ?? 'Website', 100 ), 'body' => s2s_text( $p['message'] ?? '' ), 'created_at' => s2s_now(), 'updated_at' => s2s_now() ) );
	return $ok ? array( 'ok' => true ) : s2s_err( 'That did not save.', 500 );
}

/* ---- Bringing records in, once, while the dashboard is empty ---- */
function s2s_api_import( $q ) {
	global $wpdb;
	$in = (array) $q->get_json_params();
	if ( 's2s-records-1' !== ( $in['format'] ?? '' ) || ! is_array( $in['clients'] ?? null ) ) { return s2s_err( 'That is not an S2S records file.' ); }
	if ( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . s2s_t( 'clients' ) ) ) { return s2s_err( 'There are already clients here, so nothing was imported.' ); }
	$map = array( '' => 0 );
	$own = s2s_owner_id();
	$n   = array( 'clients' => 0, 'log' => 0, 'tasks' => 0 );
	foreach ( $in['clients'] as $c ) {
		$ok = $wpdb->insert( s2s_t( 'clients' ), array( 'name' => s2s_line( $c['name'] ?? '' ), 'stage' => s2s_pick( $c['stage'] ?? '', S2S_STAGES, 'To confirm' ), 'lead_id' => empty( $c['mine'] ) ? 0 : $own, 'industry' => s2s_line( $c['industry'] ?? '' ), 'services' => s2s_line( $c['services'] ?? '', 400 ), 'contact' => s2s_line( $c['contact'] ?? '' ), 'email' => s2s_line( $c['email'] ?? '' ), 'notes' => s2s_text( $c['notes'] ?? '' ), 'created_at' => s2s_now(), 'updated_at' => s2s_now() ) );
		if ( $ok ) { $map[ (string) ( $c['id'] ?? '' ) ] = (int) $wpdb->insert_id; $n['clients']++; }
	}
	foreach ( (array) ( $in['log'] ?? array() ) as $l ) {
		$cid = $map[ (string) ( $l['client'] ?? '' ) ] ?? 0;
		if ( $cid && s2s_day( $l['day'] ?? '' ) && $wpdb->insert( s2s_t( 'log' ), array( 'client_id' => $cid, 'kind' => s2s_pick( $l['kind'] ?? '', array( 'reply', 'update' ), 'update' ), 'channel' => s2s_pick( $l['channel'] ?? '', S2S_CHANNELS, 'Other' ), 'day' => $l['day'], 'body' => s2s_text( $l['body'] ?? '' ), 'needs_reply' => empty( $l['needs_reply'] ) ? 0 : 1, 'answered' => empty( $l['answered'] ) ? 0 : 1, 'user_id' => 0, 'created_at' => s2s_now() ) ) ) { $n['log']++; }
	}
	foreach ( (array) ( $in['tasks'] ?? array() ) as $t ) {
		if ( $wpdb->insert( s2s_t( 'tasks' ), array( 'client_id' => $map[ (string) ( $t['client'] ?? '' ) ] ?? 0, 'title' => s2s_line( $t['title'] ?? '', 400 ), 'owner_id' => empty( $t['mine'] ) ? 0 : $own, 'due' => s2s_day( $t['due'] ?? '' ), 'status' => s2s_pick( $t['status'] ?? '', S2S_STATUS, 'To do' ), 'user_id' => $own, 'created_at' => s2s_now(), 'updated_at' => s2s_now() ) ) ) { $n['tasks']++; }
	}
	s2s_add_own_brands();
	s2s_audit( 'Imported ' . $n['clients'] . ' clients, ' . $n['log'] . ' entries and ' . $n['tasks'] . ' tasks' );
	return $n;
}
