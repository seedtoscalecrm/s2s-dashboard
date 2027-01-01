<?php
/** Locks: one owner, two-step sign-in, everything behind a login. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/* Only the owner account has any WordPress powers, even if someone makes another administrator. */
add_filter( 'user_has_cap', function ( $all, $caps, $args, $user ) {
	$owner = s2s_owner_id();
	if ( ! $owner || (int) $user->ID === $owner ) { return $all; }
	return array_intersect_key( $all, array( 'read' => 1, 'level_0' => 1, 's2s_staff' => 1, 's2s_manager' => 1 ) );
}, 999, 4 );

/* Accounts that were switched off, or never given access, cannot sign in. */
add_filter( 'authenticate', function ( $user ) {
	if ( $user instanceof WP_User && s2s_owner_id() && ! s2s_role( $user->ID ) ) {
		return new WP_Error( 's2s_off', 'This account does not have access. Contact the S2S owner.' );
	}
	if ( $user instanceof WP_User && s2s_two_step_on() && ! class_exists( 'Two_Factor_Core' ) && 'owner' !== s2s_role( $user->ID ) ) {
		return new WP_Error( 's2s_2fa', 'Two-step sign-in is unavailable right now, so staff sign-in is paused. Contact the S2S owner.' );
	}
	return $user;
}, 98 );

/* Slow down password guessing: 5 misses for one name, or 30 in total, from one address in 15 minutes. */
function s2s_try_keys( $name ) {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
	return array( 's2s_a_' . md5( $ip . '|' . strtolower( (string) $name ) ) => 5, 's2s_i_' . md5( $ip ) => 30 );
}
add_filter( 'authenticate', function ( $user, $name ) {
	if ( '' === (string) $name ) { return $user; }
	foreach ( s2s_try_keys( $name ) as $k => $max ) {
		if ( (int) get_transient( $k ) >= $max ) {
			return new WP_Error( 's2s_wait', 'Too many wrong attempts. Wait 15 minutes, then try again.' );
		}
	}
	return $user;
}, 99, 2 );
add_action( 'wp_login_failed', function ( $name, $error = null ) {
	if ( $error instanceof WP_Error && 's2s_wait' === $error->get_error_code() ) { return; }
	foreach ( s2s_try_keys( $name ) as $k => $max ) {
		$n = (int) get_transient( $k ) + 1;
		set_transient( $k, $n, 15 * MINUTE_IN_SECONDS );
		if ( $n === $max ) { s2s_audit( 'Sign-in blocked for 15 minutes after repeated wrong passwords', 0 ); }
	}
}, 10, 2 );
add_filter( 'login_errors', function ( $m ) {
	global $errors;
	$codes = $errors instanceof WP_Error ? $errors->get_error_codes() : array();
	return array_intersect( $codes, array( 'invalid_username', 'invalid_email', 'incorrect_password', 'invalidcombo' ) ) ? 'Those details are not right. Check them and try again.' : $m;
} );

/* Nobody can reset the owner's password by email, and switched-off accounts cannot reset theirs. */
add_filter( 'allow_password_reset', function ( $ok, $user_id ) {
	if ( (int) $user_id === s2s_owner_id() || ! s2s_role( $user_id ) ) { return false; }
	return $ok;
}, 99, 2 );
add_filter( 'password_reset_expiration', function () { return 2 * DAY_IN_SECONDS; } );

function s2s_password_problem( $pass, $user ) {
	if ( mb_strlen( $pass ) < 12 ) { return 'Use at least 12 characters. Three or four random words work well.'; }
	foreach ( array( $user->user_login ?? '', $user->first_name ?? '', strtok( (string) ( $user->user_email ?? '' ), '@' ) ) as $bit ) {
		if ( mb_strlen( (string) $bit ) > 3 && false !== stripos( $pass, $bit ) ) { return 'Leave your name and email out of your password.'; }
	}
	return '';
}
add_action( 'validate_password_reset', function ( $errors, $user ) {
	if ( ! empty( $_POST['pass1'] ) && $user instanceof WP_User ) {
		$p = s2s_password_problem( wp_unslash( $_POST['pass1'] ), $user );
		if ( $p ) { $errors->add( 's2s_pass', $p ); }
	}
}, 10, 2 );
add_action( 'user_profile_update_errors', function ( $errors, $update, $user ) {
	if ( ! empty( $user->user_pass ) ) {
		$p = s2s_password_problem( wp_unslash( $user->user_pass ), $user );
		if ( $p ) { $errors->add( 's2s_pass', $p ); }
	}
}, 10, 3 );
/* Staff keep the email the owner gave them. */
add_filter( 'wp_pre_insert_user_data', function ( $data, $update, $id ) {
	if ( $update && $id && get_current_user_id() && get_current_user_id() !== s2s_owner_id() ) {
		$old = get_userdata( $id );
		if ( $old ) { $data['user_email'] = $old->user_email; $data['display_name'] = $old->display_name; }
	}
	return $data;
}, 10, 3 );
add_action( 'personal_options_update', function () {
	if ( get_current_user_id() !== s2s_owner_id() ) { unset( $_POST['email'] ); $u = wp_get_current_user(); $_POST['email'] = $u->user_email; }
}, 1 );

/* Two-step sign-in, using the Two Factor plugin. Everyone gets an emailed code unless they set up an app. */
function s2s_two_step_on() { return (bool) get_option( 's2s_two_step' ) && ! ( defined( 'S2S_OPS_RECOVERY' ) && S2S_OPS_RECOVERY ); }
add_filter( 'two_factor_enabled_providers_for_user', function ( $on ) {
	if ( s2s_two_step_on() && ! array_diff( (array) $on, array( 'Two_Factor_Backup_Codes' ) ) ) { $on[] = 'Two_Factor_Email'; }
	return $on;
}, 99 );
add_filter( 'two_factor_providers', function ( $p ) { unset( $p['Two_Factor_Dummy'] ); return $p; }, 99 );

/* Sessions end after 12 hours, or 7 days with Remember Me. */
add_filter( 'auth_cookie_expiration', function ( $s, $id, $remember ) { return $remember ? 7 * DAY_IN_SECONDS : 12 * HOUR_IN_SECONDS; }, 99, 3 );

/* Side doors closed. */
add_filter( 'wp_is_application_passwords_available', '__return_false', 99 );
add_filter( 'xmlrpc_enabled', '__return_false' );
add_filter( 'xmlrpc_methods', '__return_empty_array', 99 );
add_filter( 'pre_option_users_can_register', function () { return '0'; } );
add_filter( 'pre_option_blog_public', function () { return '0'; } );
add_filter( 'rest_authentication_errors', function ( $r ) {
	if ( is_wp_error( $r ) ) { return $r; }
	if ( in_array( untrailingslashit( (string) ( $GLOBALS['wp']->query_vars['rest_route'] ?? '' ) ), array( '/s2s/v1/intake', '/s2s/v1/sign/open', '/s2s/v1/sign/done' ), true ) ) { return $r; } // Each checks its own key.
	return s2s_role( get_current_user_id() ) ? $r : new WP_Error( 's2s_signin', 'Sign in first.', array( 'status' => 401 ) );
}, 200 );
add_filter( 'rest_pre_dispatch', function ( $r, $server, $request ) {
	if ( get_current_user_id() === s2s_owner_id() || preg_match( '#^/(s2s|two-factor)/#', $request->get_route() ) ) { return $r; }
	return new WP_Error( 's2s_no', 'Not available.', array( 'status' => 403 ) );
}, 10, 3 );

/* Someone signed in loses access the moment they are switched off. */
add_action( 'init', function () {
	$id = get_current_user_id();
	if ( $id && s2s_owner_id() && ! s2s_role( $id ) ) {
		WP_Session_Tokens::get_instance( $id )->destroy_all();
		wp_clear_auth_cookie();
		wp_die( 'This account does not have access. Contact the S2S owner.', 'No access', array( 'response' => 403 ) );
	}
}, 1 );
/* Staff get their own profile page (password and sign-in methods) and nothing else in WordPress. */
add_action( 'admin_init', function () {
	global $pagenow;
	if ( get_current_user_id() === s2s_owner_id() ) { return; }
	if ( ! in_array( $pagenow, array( 'profile.php', 'admin-ajax.php', 'admin-post.php' ), true ) ) { wp_safe_redirect( home_url( '/' ) ); exit; }
} );
add_filter( 'login_redirect', function ( $to ) {
	return 0 === strpos( (string) $to, home_url( '/' ) ) && false === strpos( $to, 'wp-admin' ) && false === strpos( $to, 'wp-login' ) ? $to : home_url( '/' );
}, 99 );
add_filter( 'show_admin_bar', '__return_false' );

/* History of sign-ins. */
add_action( 'wp_login', function ( $login, $user ) {
	if ( ! s2s_two_step_on() || ! class_exists( 'Two_Factor_Core' ) ) { s2s_audit( 'Signed in', $user->ID ); }
}, 1, 2 );
add_action( 'two_factor_user_authenticated', function ( $user ) { s2s_audit( 'Signed in with two steps', $user->ID ); } );
add_action( 'wp_logout', function ( $id = 0 ) { if ( $id && '' !== s2s_role( $id ) ) { s2s_audit( 'Signed out', (int) $id ); } } );
add_action( 'after_password_reset', function ( $user ) { s2s_audit( 'Set a new password', $user->ID ); } );
