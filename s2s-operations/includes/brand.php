<?php
/** S2S branding on the pages WordPress draws itself: sign-in, password reset, sign-in settings, tab names, icon and emails. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const S2S_TITLE = 'S2S Operations Centre';
function s2s_asset( $f ) { return plugins_url( 'assets/' . $f, S2S_OPS_FILE ) . '?v=' . S2S_OPS_VERSION; }

/* The icon in the browser tab and on phone home screens, and the site name when nobody has chosen one. */
add_filter( 'get_site_icon_url', function ( $url, $size ) { return s2s_asset( $size <= 32 ? 'icon-32.png' : ( 180 === (int) $size ? 'icon-180.png' : 'icon-192.png' ) ); }, 99, 2 );
add_filter( 'option_blogname', function ( $n ) { return in_array( trim( (string) $n ), array( '', 'My WordPress', 'My Blog', 'WordPress' ), true ) ? S2S_TITLE : $n; } );
add_filter( 'wp_mail_from_name', function ( $n ) { return 'WordPress' === $n ? S2S_TITLE : $n; } );
remove_action( 'wp_head', 'wp_generator' );
add_filter( 'the_generator', '__return_empty_string' );

/* ---- Sign-in pages ---- */
add_filter( 'login_title', function ( $full, $title ) { return ( 'Log In' === $title || '' === $title ? 'Sign in' : $title ) . ' | ' . S2S_TITLE; }, 99, 2 );
add_filter( 'login_headerurl', function () { return home_url( '/' ); } );
add_filter( 'login_headertext', function () { return S2S_TITLE; } );
add_filter( 'login_display_language_dropdown', '__return_false' );
add_filter( 'login_site_html_link', '__return_empty_string' );
add_action( 'login_enqueue_scripts', function () { wp_enqueue_style( 's2s-brand', s2s_asset( 'brand.css' ), array( 'login' ), null ); }, 99 );
add_action( 'login_init', function () {
	add_filter( 'gettext', function ( $out, $text, $domain ) {
		static $say = array( 'Log In' => 'Sign in', 'Log in' => 'Back to sign in', 'Username or Email Address' => 'Work email', 'Remember Me' => 'Keep me signed in', 'Lost your password?' => 'Forgot your password?', 'Get New Password' => 'Email me a reset link', 'Please enter your username or email address. You will receive an email message with instructions on how to reset your password.' => '' );
		return 'default' === $domain && isset( $say[ $text ] ) ? $say[ $text ] : $out;
	}, 10, 3 );
} );
add_action( 'login_header', function () {
	if ( isset( $_REQUEST['interim-login'] ) ) { return; }
	echo '<div class="s2s-side"><p class="s2s-say">Every client, reply and task in <em>one place.</em></p><p class="s2s-steps"><span>Seed</span><span>Scale</span><span>Sustain</span></p></div>';
} );
add_filter( 'login_message', function ( $m ) {
	$do = isset( $_REQUEST['action'] ) ? sanitize_key( $_REQUEST['action'] ) : 'login';
	$h  = array( 'Sign in', 'This dashboard is for the Seed to Scale team.' );
	if ( did_action( 'wp_login' ) || false !== strpos( $do, '2fa' ) ) { $h = array( 'One more step', 'Confirm it is you to finish signing in.' ); }
	elseif ( in_array( $do, array( 'lostpassword', 'retrievepassword' ), true ) ) { $h = array( 'Reset your password', 'Enter your work email and we will send you a link to choose a new one.' ); }
	elseif ( in_array( $do, array( 'rp', 'resetpass' ), true ) ) { $h = array( 'Choose your password', 'Use one you do not use anywhere else.' ); }
	return '<div class="s2s-h"><h2>' . $h[0] . '</h2><p>' . $h[1] . '</p></div>' . ( '' === trim( wp_strip_all_tags( (string) $m ) ) ? '' : $m );
}, 99 );

/* ---- Inside: sign-in settings looks like ours, and the WordPress credits go everywhere else ---- */
add_filter( 'admin_title', function ( $full, $title ) { return ( 'profile.php' === ( $GLOBALS['pagenow'] ?? '' ) ? 'Sign-in settings' : $title ) . ' | ' . S2S_TITLE; }, 99, 2 );
add_filter( 'admin_footer_text', '__return_empty_string', 99 );
add_filter( 'update_footer', '__return_empty_string', 99 );
add_action( 'admin_bar_menu', function ( $bar ) { $bar->remove_node( 'wp-logo' ); }, 999 );
add_filter( 'admin_body_class', function ( $c ) { return 'profile.php' === ( $GLOBALS['pagenow'] ?? '' ) ? $c . ' s2s-me' : $c; } );
add_action( 'admin_enqueue_scripts', function ( $page ) { if ( 'profile.php' === $page ) { wp_enqueue_style( 's2s-brand', s2s_asset( 'brand.css' ), array(), null ); } }, 99 );
add_action( 'in_admin_header', function () {
	if ( 'profile.php' !== ( $GLOBALS['pagenow'] ?? '' ) ) { return; }
	echo '<div class="s2s-top"><a href="' . esc_url( home_url( '/' ) ) . '"><img src="' . esc_url( s2s_asset( 'logo.png' ) ) . '" alt="' . esc_attr( S2S_TITLE ) . '"></a><a class="s2s-back" href="' . esc_url( home_url( '/' ) ) . '">Back to the dashboard</a></div><div class="s2s-h"><h2>Sign-in settings</h2><p>Change your password, your name, or how you confirm it is you.</p></div>';
} );
