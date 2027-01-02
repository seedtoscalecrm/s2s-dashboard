<?php
/** The activity log, emailed to the owner: every morning, every Monday, or never. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const S2S_DIGEST = array( 'daily' => 'Every morning', 'weekly' => 'Every Monday', 'off' => 'Never' );
function s2s_digest_how() { $h = (string) get_option( 's2s_digest', 'daily' ); return isset( S2S_DIGEST[ $h ] ) ? $h : 'daily'; }

/** Sends the list. Returns how many lines went out, 0 when there was nothing, or -1 when the email failed. */
function s2s_digest_send( $from, $to ) {
	global $wpdb;
	$o    = get_userdata( s2s_owner_id() );
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . s2s_t( 'audit' ) . ' WHERE created_at > %s AND created_at <= %s ORDER BY id DESC LIMIT 501', $from, $to ) );
	if ( ! $o || ! $rows ) { return 0; }
	$more = count( $rows ) > 500;
	$rows = array_slice( $rows, 0, 500 );
	$day  = '';
	$tr   = '';
	foreach ( $rows as $r ) {
		$ts = strtotime( $r->created_at . ' UTC' );
		$d  = s2s_ab( 'l, F j, Y', $ts );
		if ( $d !== $day ) { $tr .= '<tr><td colspan="3" style="padding:22px 0 6px;font-weight:bold;border-bottom:1px solid #111">' . esc_html( $d ) . '</td></tr>'; $day = $d; }
		$who = (int) $r->user_id ? s2s_name( $r->user_id ) : 'Someone not signed in';
		$tr .= '<tr><td style="padding:8px 14px 8px 0;white-space:nowrap;vertical-align:top;color:#5a5a5a;border-bottom:1px solid #ddd">' . esc_html( s2s_ab( 'g:i a', $ts ) ) . '</td><td style="padding:8px 14px 8px 0;vertical-align:top;font-weight:bold;border-bottom:1px solid #ddd">' . esc_html( $who ) . '</td><td style="padding:8px 0;vertical-align:top;border-bottom:1px solid #ddd">' . esc_html( $r->action ) . '</td></tr>';
	}
	$n    = count( $rows );
	$a    = s2s_ab( 'M j', strtotime( $from . ' UTC' ) );
	$b    = s2s_ab( 'M j', strtotime( $to . ' UTC' ) );
	$body = '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.5;color:#111;max-width:680px"><p>Hi ' . esc_html( s2s_call( $o->ID ) ) . ',</p><p>Here is what happened on the S2S Operations Centre from ' . esc_html( s2s_ab( 'F j, g:i a', strtotime( $from . ' UTC' ) ) ) . ' to ' . esc_html( s2s_ab( 'F j, g:i a', strtotime( $to . ' UTC' ) ) ) . ', newest first. All times are Alberta time.</p><table cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;font-size:15px">' . $tr . '</table>' . ( $more ? '<p>Only the newest 500 are shown here.</p>' : '' ) . '<p style="margin-top:24px">If something here does not look right, open Team and choose Switch off next to that person. It signs them out at once.</p><p><a href="' . esc_url( home_url( '/#security' ) ) . '" style="color:#2d7a3a">Open the full list, or change how often this email comes</a></p></div>';
	return wp_mail( $o->user_email, 'S2S activity log: ' . ( $a === $b ? $b : $a . ' to ' . $b ) . ' (' . $n . ( $more ? '+' : '' ) . ')', $body, array( 'Content-Type: text/html; charset=UTF-8' ) ) ? $n : -1;
}

/* Looked at every hour. Goes out at the first look after 7 in the morning, Alberta time. */
add_action( 'init', function () { if ( ! wp_next_scheduled( 's2s_digest' ) ) { wp_schedule_event( time() + 60, 'hourly', 's2s_digest' ); } } );
register_deactivation_hook( S2S_OPS_FILE, function () { wp_clear_scheduled_hook( 's2s_digest' ); } );
add_action( 's2s_digest', function () {
	$how = s2s_digest_how();
	if ( 'off' === $how || ! s2s_owner_id() || (int) s2s_ab( 'G' ) < 7 ) { return; }
	$last = (string) get_option( 's2s_digest_at', '' );
	$ago  = gmdate( 'Y-m-d H:i:s', time() - ( 'weekly' === $how ? 7 : 1 ) * DAY_IN_SECONDS );
	if ( $last && s2s_ab( 'Y-m-d', strtotime( $last . ' UTC' ) ) === s2s_ab( 'Y-m-d' ) ) { return; }
	if ( 'weekly' === $how && 1 !== (int) s2s_ab( 'N' ) && $last && $last > $ago ) { return; }
	$now = s2s_now();
	update_option( 's2s_digest_at', $now, false ); // Claimed first, so two visits at once cannot send it twice.
	if ( -1 === s2s_digest_send( $last ?: $ago, $now ) ) { update_option( 's2s_digest_at', $last, false ); }
} );

add_action( 'rest_api_init', function () {
	$own = function () { return 'owner' === s2s_role( get_current_user_id() ); };
	register_rest_route( 's2s/v1', '/digest', array( 'methods' => 'POST', 'callback' => 's2s_api_digest', 'permission_callback' => $own ) );
} );
function s2s_api_digest( $q ) {
	$in = (array) $q->get_json_params();
	if ( ! empty( $in['now'] ) ) {
		$n = s2s_digest_send( gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ), s2s_now() );
		return $n < 0 ? s2s_err( 'The email did not send. Check the site can send email, then try again.', 502 ) : array( 'sent' => $n );
	}
	$how = (string) ( $in['how'] ?? '' );
	if ( ! isset( S2S_DIGEST[ $how ] ) ) { return s2s_err( 'Choose how often.' ); }
	update_option( 's2s_digest', $how );
	s2s_audit( 'Set the activity log email to: ' . S2S_DIGEST[ $how ] );
	return array( 'how' => $how );
}
