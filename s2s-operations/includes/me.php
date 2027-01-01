<?php
/** Each person's own touches (name, colour, photos), and time on the dashboard for the owner and account admins. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** What to call someone in a greeting. */
function s2s_call( $id ) {
	$n = trim( (string) get_user_meta( $id, 's2s_call', true ) );
	if ( '' === $n ) { $n = (string) strtok( s2s_name( $id ), ' ' ); }
	return mb_strtoupper( mb_substr( $n, 0, 1 ) ) . mb_substr( $n, 1 );
}

add_action( 'rest_api_init', function () {
	$any  = function () { return '' !== s2s_role( get_current_user_id() ); };
	$boss = function () { return s2s_sees_money( get_current_user_id() ); };
	$r    = function ( $path, $method, $cb, $perm ) { register_rest_route( 's2s/v1', $path, array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $perm ) ); };
	$r( '/me', 'POST', 's2s_api_me', $any );
	$r( '/me/photo/(?P<kind>face|cover)', 'POST', 's2s_api_photo_save', $any );
	$r( '/photo/(?P<id>\d+)/(?P<kind>face|cover)', 'GET', 's2s_api_photo', $any );
	$r( '/beat', 'POST', 's2s_api_beat', $any );
	$r( '/time', 'GET', 's2s_api_time', $boss );
} );

function s2s_api_me( $q ) {
	$me = get_current_user_id();
	$in = (array) $q->get_json_params();
	if ( isset( $in['call'] ) ) { update_user_meta( $me, 's2s_call', wp_slash( s2s_line( $in['call'], 40 ) ) ); }
	if ( isset( $in['theme'] ) ) { update_user_meta( $me, 's2s_theme', s2s_pick( $in['theme'], array( 'peach', 'berry', 'sky', 'plum', 'leaf' ), 'peach' ) ); }
	if ( isset( $in['name'] ) && $me === s2s_owner_id() ) { // Staff names are set by the owner.
		$n = s2s_line( $in['name'], 100 );
		if ( '' === $n ) { return s2s_err( 'Add your name first.' ); }
		wp_update_user( wp_slash( array( 'ID' => $me, 'display_name' => $n, 'nickname' => $n ) ) );
	}
	return array( 'ok' => true );
}

/** Photos arrive already shrunk by the browser. They are redrawn here, so only a plain picture is ever kept. */
function s2s_api_photo_save( $q ) {
	global $wpdb;
	$me   = get_current_user_id();
	$kind = s2s_url( $q, 'kind' );
	$raw  = (string) ( $q->get_json_params()['data'] ?? '' );
	if ( '' === $raw ) { $wpdb->delete( s2s_t( 'photos' ), array( 'user_id' => $me, 'kind' => $kind ) ); return array( 'ok' => true ); }
	$bin  = strlen( $raw ) < 1400000 ? base64_decode( $raw, true ) : false;
	$info = $bin ? @getimagesizefromstring( $bin ) : false;
	if ( ! $info || IMAGETYPE_JPEG !== $info[2] || $info[0] > 1700 || $info[1] > 1700 || ! function_exists( 'imagecreatefromstring' ) ) { return s2s_err( 'That picture could not be used. Try a JPG or PNG photo.' ); }
	$im = @imagecreatefromstring( $bin );
	if ( ! $im ) { return s2s_err( 'That picture could not be used. Try a JPG or PNG photo.' ); }
	ob_start();
	imagejpeg( $im, null, 82 );
	$out = ob_get_clean();
	$ok  = $wpdb->replace( s2s_t( 'photos' ), array( 'user_id' => $me, 'kind' => $kind, 'stamp' => substr( md5( $out ), 0, 10 ), 'data' => base64_encode( $out ) ) );
	return $ok ? array( 'ok' => true ) : s2s_err( 'That did not save. Try a smaller photo.', 500 );
}
function s2s_api_photo( $q ) {
	global $wpdb;
	$id   = (int) s2s_url( $q, 'id' );
	$kind = s2s_url( $q, 'kind' );
	if ( 'cover' === $kind && $id !== get_current_user_id() ) { return s2s_deny(); }
	$d = $wpdb->get_var( $wpdb->prepare( 'SELECT data FROM ' . s2s_t( 'photos' ) . ' WHERE user_id = %d AND kind = %s', $id, $kind ) );
	return $d ? array( 'data' => $d ) : s2s_err( 'No photo.', 404 );
}

/* ---- Time. The page checks in once a minute while it is open and being used. ---- */
function s2s_api_beat( $q ) {
	global $wpdb;
	$me  = get_current_user_id();
	$tz  = (string) ( $q->get_json_params()['tz'] ?? '' );
	$old = (string) get_user_meta( $me, 's2s_tz', true );
	if ( $tz !== $old && in_array( $tz, timezone_identifiers_list( DateTimeZone::ALL_WITH_BC ), true ) ) { update_user_meta( $me, 's2s_tz', $tz ); $old = $tz; }
	$day = ( new DateTime( 'now', new DateTimeZone( $old ?: 'America/Edmonton' ) ) )->format( 'Y-m-d' );
	$now = s2s_now();
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . s2s_t( 'days' ) . ' WHERE user_id = %d AND day = %s', $me, $day ) );
	if ( ! $row ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . s2s_t( 'days' ) . ' WHERE user_id = %d AND day < %s', $me, gmdate( 'Y-m-d', time() - 400 * DAY_IN_SECONDS ) ) );
		$wpdb->insert( s2s_t( 'days' ), array( 'user_id' => $me, 'day' => $day, 'first_at' => $now, 'last_at' => $now, 'seconds' => 0 ) );
		return array( 'ok' => true );
	}
	// Time only counts when the last check-in was moments ago, so two open tabs never count twice and gaps never count.
	$gap = strtotime( $now . ' UTC' ) - strtotime( $row->last_at . ' UTC' );
	$wpdb->update( s2s_t( 'days' ), array( 'last_at' => $now, 'seconds' => (int) $row->seconds + ( $gap > 0 && $gap <= 100 ? $gap : 0 ) ), array( 'user_id' => $me, 'day' => $day ) );
	return array( 'ok' => true );
}
/** The last 14 days for everyone. The owner's own time is shown to the owner only. */
function s2s_api_time() {
	global $wpdb;
	$out = array();
	foreach ( s2s_people() as $u ) {
		if ( '' === s2s_role( $u->ID ) || ( $u->ID === s2s_owner_id() && get_current_user_id() !== $u->ID ) ) { continue; }
		$tz    = (string) get_user_meta( $u->ID, 's2s_tz', true ) ?: 'America/Edmonton';
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT day, first_at, last_at, seconds FROM ' . s2s_t( 'days' ) . ' WHERE user_id = %d AND day >= %s ORDER BY day', $u->ID, gmdate( 'Y-m-d', time() - 14 * DAY_IN_SECONDS ) ) );
		foreach ( $rows as $r ) { $r->seconds = (int) $r->seconds; }
		$last  = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(last_at) FROM ' . s2s_t( 'days' ) . ' WHERE user_id = %d', $u->ID ) );
		$signs = $wpdb->get_results( $wpdb->prepare( 'SELECT created_at AS at, action FROM ' . s2s_t( 'audit' ) . " WHERE user_id = %d AND action IN ('Signed in', 'Signed in with two steps', 'Signed out') AND created_at >= %s ORDER BY id", $u->ID, gmdate( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS ) ) );
		foreach ( $signs as $s ) { $s->out = 'Signed out' === $s->action; unset( $s->action ); }
		$end   = end( $signs );
		$left  = $end && $end->out && $end->at >= (string) $last;
		$out[] = array( 'signs' => $signs, 'left' => $left, 'id' => $u->ID, 'tz' => $tz, 'today' => ( new DateTime( 'now', new DateTimeZone( $tz ) ) )->format( 'Y-m-d' ), 'last' => (string) $last, 'here' => ! $left && $last && time() - strtotime( $last . ' UTC' ) < 150, 'days' => $rows );
	}
	return $out;
}
