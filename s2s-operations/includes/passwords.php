<?php
/** Password changes: the owner hears about every one, and can ask anyone to choose a new password. Nobody ever sees a password. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Emails the owner. $gap stops a stranger who keeps pressing the button from filling the inbox; the Security page still lists each one. */
function s2s_alert_owner( $subject, $body, $gap = '' ) {
	$o = get_userdata( s2s_owner_id() );
	if ( ! $o ) { return false; }
	if ( $gap ) { $k = 's2s_tell_' . md5( $gap ); if ( get_transient( $k ) ) { return false; } set_transient( $k, 1, 30 * MINUTE_IN_SECONDS ); }
	$when = wp_date( 'F j, Y, g:i a T', time(), new DateTimeZone( 'America/Edmonton' ) );
	return wp_mail( $o->user_email, s2s_line( $subject ), 'Hi ' . s2s_call( $o->ID ) . ",\n\n" . $body . "\n\nWhen: " . $when . "\nSee the full list: " . home_url( '/#security' ) . "\n\nS2S Operations Centre" );
}

/* WordPress has its own plain version of this email. Ours replaces it. */
remove_action( 'after_password_reset', 'wp_password_change_notification' );

/* Someone used "Forgot your password?" on the sign-in page. */
add_action( 'retrieve_password_key', function ( $login ) {
	$u = get_user_by( 'login', $login );
	if ( ! $u || ! empty( $GLOBALS['s2s_own_link'] ) ) { return; } // Our own invitations and reset emails are recorded where they are sent.
	s2s_audit( 'Asked for a password reset link for ' . s2s_name( $u->ID ), 0 );
	update_user_meta( $u->ID, 's2s_reset', s2s_now() );
	s2s_alert_owner( 'Password reset asked for: ' . s2s_name( $u->ID ), 'Someone used "Forgot your password?" for ' . s2s_name( $u->ID ) . ' (' . $u->user_email . "). We emailed a reset link to that address only.\n\nThe password has not changed yet. You will get another email if it does.\n\nIf " . s2s_name( $u->ID ) . ' did not ask for this, tell them to ignore the email.', 'ask' . $u->ID );
} );
/* Someone tried it with the owner's email. It is always refused. */
add_action( 'lostpassword_post', function ( $errors, $u ) {
	if ( ! $u instanceof WP_User || $u->ID !== s2s_owner_id() ) { return; }
	s2s_audit( 'Tried to reset the owner password. Refused.', 0 );
	s2s_alert_owner( 'Someone tried to reset your password', "Someone used \"Forgot your password?\" with your email address. It was refused and your password has not changed. Your password cannot be reset by email.\n\nIf this was you, sign in and change it in Sign-in settings.", 'owner' );
}, 10, 2 );

/* A password really changed: through a link, or in Sign-in settings. */
function s2s_password_changed( $id, $how ) {
	$first = 'link' === $how && $id !== s2s_owner_id() && ! get_user_meta( $id, 's2s_joined', true );
	$name  = s2s_name( $id );
	$u     = get_userdata( $id );
	$by    = get_current_user_id();
	update_user_meta( $id, 's2s_pass_at', s2s_now() );
	delete_user_meta( $id, 's2s_reset' );
	s2s_audit( $first ? 'Set their first password' : ( 'link' === $how ? 'Reset their password with an emailed link' : ( $by && $by !== $id ? 'Changed the password of ' . $name : 'Changed their password in Sign-in settings' ) ), 'link' === $how ? $id : ( $by ?: $id ) );
	if ( $id === s2s_owner_id() ) { s2s_alert_owner( 'Your password was changed', "Your own password for the S2S Operations Centre was changed.\n\nIf this was you, there is nothing to do. If not, contact SiteGround support straight away." ); return; }
	s2s_alert_owner( ( $first ? 'First password set: ' : 'Password changed: ' ) . $name, $name . ' (' . $u->user_email . ') ' . ( $first ? 'set their first password from your invitation. They can now sign in.' : ( 'link' === $how ? 'reset their password using a link sent to their email.' : 'changed their password in Sign-in settings.' ) ) . "\n\nIf this does not look right, open Team and choose Switch off next to their name. That signs them out at once." );
}
add_action( 'after_password_reset', function ( $u ) { s2s_password_changed( (int) $u->ID, 'link' ); }, 1 ); // Before the invitation is marked as used.
add_action( 'profile_update', function ( $id, $old ) {
	$u = get_userdata( $id );
	if ( $u && $old && $u->user_pass !== $old->user_pass && ( (int) $id === s2s_owner_id() || '' !== s2s_role( $id ) ) ) { s2s_password_changed( (int) $id, 'settings' ); }
}, 10, 2 );

/* The owner asks someone to choose a new password. */
add_action( 'rest_api_init', function () {
	register_rest_route( 's2s/v1', '/people/(?P<id>\d+)/reset', array( 'methods' => 'POST', 'callback' => 's2s_api_reset', 'permission_callback' => function () { return 'owner' === s2s_role( get_current_user_id() ); } ) );
} );
function s2s_api_reset( $q ) {
	$u = get_userdata( (int) s2s_url( $q, 'id' ) );
	if ( ! $u || ! in_array( s2s_role( $u->ID ), array( 'staff', 'manager' ), true ) ) { return s2s_deny(); }
	if ( ! get_user_meta( $u->ID, 's2s_joined', true ) ) { return s2s_err( 'They have not set their first password yet. Use Resend invitation.' ); }
	$GLOBALS['s2s_own_link'] = true;
	$key = get_password_reset_key( $u );
	$GLOBALS['s2s_own_link'] = false;
	if ( is_wp_error( $key ) ) { return s2s_err( 'The reset link could not be created. Try again.' ); }
	$link = network_site_url( 'wp-login.php?action=rp&key=' . $key . '&login=' . rawurlencode( $u->user_login ), 'login' );
	$sent = wp_mail( $u->user_email, 'Please choose a new S2S password', 'Hi ' . strtok( s2s_name( $u->ID ), ' ' ) . ",\n\n" . s2s_name( s2s_owner_id() ) . " has asked you to choose a new password for the S2S Operations Centre.\n\nChoose it here. The link works once and expires in 48 hours:\n" . $link . "\n\nYour current password keeps working until you do. Please don't share your password with anyone, including the team.\n\nS2S Growth" );
	if ( ! $sent ) { return s2s_err( 'The email did not send. Check the site can send email, then try again.', 502 ); }
	update_user_meta( $u->ID, 's2s_reset', s2s_now() );
	s2s_audit( 'Sent a password reset to ' . s2s_name( $u->ID ) );
	return array( 'ok' => true );
}
