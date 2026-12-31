<?php
/** The dashboard is the whole public side of the site. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'template_redirect', function () {
	if ( ! s2s_owner_id() ) { return; }
	if ( ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); }
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow' );
	$want = isset( $_GET['client'] ) ? absint( $_GET['client'] ) : 0; // Links in emails.
	if ( ! is_user_logged_in() ) { wp_safe_redirect( wp_login_url( home_url( $want ? '/?client=' . $want : '/' ) ) ); exit; }
	if ( isset( $_GET['view'] ) && 'inquiries' === $_GET['view'] ) { wp_safe_redirect( home_url( '/#inquiries' ) ); exit; }
	if ( $want ) { wp_safe_redirect( home_url( '/#client-' . $want ) ); exit; }
	$path = untrailingslashit( (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH ) );
	$home = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
	if ( $path !== $home && $path !== $home . '/index.php' || ! empty( $_GET ) ) { wp_safe_redirect( home_url( '/' ) ); exit; }
	header( "Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; font-src 'self'; img-src 'self' data:; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'" );
	header( 'X-Frame-Options: DENY' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Referrer-Policy: same-origin' );
	header( 'Content-Type: text/html; charset=utf-8' );
	status_header( 200 );
	$a   = plugins_url( 'assets/', S2S_OPS_FILE );
	$cfg = array(
		'api'     => rest_url( 's2s/v1/' ),
		'nonce'   => wp_create_nonce( 'wp_rest' ),
		'logout'  => html_entity_decode( wp_logout_url() ),
		'profile' => admin_url( 'profile.php' ),
	);
	?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title>S2S Operations Centre</title>
<link rel="stylesheet" href="<?php echo esc_url( $a . 'app.css?v=' . S2S_OPS_VERSION ); ?>"></head>
<body data-cfg="<?php echo esc_attr( wp_json_encode( $cfg ) ); ?>">
<svg width="0" height="0" class="defs" aria-hidden="true"><defs><symbol id="i-home" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.900" stroke-linecap="round" stroke-linejoin="round"><path d="M4 11l8-7 8 7v8a1.5 1.5 0 0 1-1.5 1.5h-13A1.5 1.5 0 0 1 4 19z"/><path d="M9.5 20.500v-5h5v5"/></symbol><symbol id="i-clients" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.900" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8.500" r="3.500"/><path d="M2.500 19.500c.6-3.600 3.200-5.500 6.500-5.500s5.900 1.900 6.500 5.500"/><path d="M15.500 5.300a3.400 3.400 0 0 1 0 6.400M18 14.700c2 .8 3.200 2.500 3.500 4.800"/></symbol><symbol id="i-replies" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.900" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5.500h16a1.500 1.500 0 0 1 1.500 1.500v8.500A1.500 1.500 0 0 1 20 17h-7l-4.500 3.500V17H4a1.500 1.500 0 0 1-1.500-1.500V7A1.500 1.500 0 0 1 4 5.500z"/></symbol><symbol id="i-tasks" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.900" stroke-linecap="round" stroke-linejoin="round"><rect x="3.500" y="3.500" width="17" height="17" rx="4"/><path d="M8 12.300l2.800 2.700L16 9.500"/></symbol><symbol id="i-inquiries" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.900" stroke-linecap="round" stroke-linejoin="round"><path d="M3 13.500l2.600-8h12.800l2.600 8v5a1.500 1.500 0 0 1-1.500 1.500h-15A1.500 1.500 0 0 1 3 18.500z"/><path d="M3 13.500h5.500a3.500 3.500 0 0 0 7 0H21"/></symbol><symbol id="i-history" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.900" stroke-linecap="round" stroke-linejoin="round"><path d="M4 12a8 8 0 1 0 2.500-5.800L4 8.500"/><path d="M4 4v4.500h4.500M12 8v4.300l3 1.900"/></symbol><symbol id="i-team" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.900" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20.500S3.500 15.700 3.500 9.600A4.500 4.500 0 0 1 12 7.500a4.500 4.500 0 0 1 8.500 2.100c0 6.100-8.500 10.900-8.500 10.900z"/></symbol><symbol id="i-time" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.900" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="13" r="7.500"/><path d="M12 9v4.300l2.700 1.700M9.500 2.500h5"/></symbol><symbol id="i-security" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.900" stroke-linecap="round" stroke-linejoin="round"><rect x="4.500" y="10.500" width="15" height="10" rx="3"/><path d="M8 10.500V8a4 4 0 0 1 8 0v2.500"/></symbol><symbol id="i-drive" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.900" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7a2 2 0 0 1 2-2h4l2 2.500h8a2 2 0 0 1 2 2V17a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></symbol><symbol id="i-plus" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.900" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></symbol></defs></svg>
<div class="app"><aside class="side"><img class="logo" src="<?php echo esc_url( $a . 'logo.png?v=' . S2S_OPS_VERSION ); ?>" alt="Seed to Scale">
<nav aria-label="Sections"><a href="#today"><svg class="ic" aria-hidden="true"><use href="#i-home"/></svg><span>Today</span><b class="ct" id="ct-today" hidden></b></a><a href="#clients"><svg class="ic" aria-hidden="true"><use href="#i-clients"/></svg><span>Clients</span><b class="ct" id="ct-clients" hidden></b></a><a href="#replies"><svg class="ic" aria-hidden="true"><use href="#i-replies"/></svg><span>Replies and updates</span><b class="ct" id="ct-replies" hidden></b></a><a href="#tasks"><svg class="ic" aria-hidden="true"><use href="#i-tasks"/></svg><span>Tasks</span><b class="ct" id="ct-tasks" hidden></b></a><a href="#inquiries"><svg class="ic" aria-hidden="true"><use href="#i-inquiries"/></svg><span>Inquiries</span><b class="ct" id="ct-inquiries" hidden></b></a><a href="#history"><svg class="ic" aria-hidden="true"><use href="#i-history"/></svg><span>History</span><b class="ct" id="ct-history" hidden></b></a><a href="#team" class="bossy" hidden><svg class="ic" aria-hidden="true"><use href="#i-team"/></svg><span>Team</span><b class="ct" id="ct-team" hidden></b></a><a href="#time" class="bossy" hidden><svg class="ic" aria-hidden="true"><use href="#i-time"/></svg><span>Time</span><b class="ct" id="ct-time" hidden></b></a><a href="#security" class="own" hidden><svg class="ic" aria-hidden="true"><use href="#i-security"/></svg><span>Security</span><b class="ct" id="ct-security" hidden></b></a><a id="drv" target="_blank" rel="noopener" hidden><svg class="ic" aria-hidden="true"><use href="#i-drive"/></svg><span>Google Drive</span></a></nav>
<div class="meb"><button data-open="me" class="mebtn"><span class="av" id="meav"></span><span><b id="me"></b><small>My look and photo</small></span></button><p><a id="prof">Sign-in settings</a> <a id="out">Sign out</a></p></div></aside>
<div class="main"><header class="hero" id="hero"><div class="cover" id="cover"></div>
<div class="hi"><span id="hav"></span><div class="ht"><p id="clock"></p><h1 id="hello">Hello</h1><p class="sum"><span id="big">&ndash;</span> <span id="lead">Loading&hellip;</span></p></div>
<div class="quick"><button class="go" data-open="log"><svg class="ic" aria-hidden="true"><use href="#i-replies"/></svg>Log a reply or update</button><button data-open="task"><svg class="ic" aria-hidden="true"><use href="#i-plus"/></svg>Task</button><button data-open="inquiry"><svg class="ic" aria-hidden="true"><use href="#i-plus"/></svg>Inquiry</button><button data-open="client" id="addc" hidden><svg class="ic" aria-hidden="true"><use href="#i-plus"/></svg>Client</button></div></div></header>
<main><p id="note" role="status" hidden></p>
<section id="v-today"><div class="mix" id="mix"></div><div id="loadw" class="bossy" hidden><h2>Who is doing what</h2><div class="list" id="load"></div></div><div class="two"><div><h2>My tasks</h2><div class="list" id="mine"></div><h2 class="gap">Needs attention</h2><div class="list" id="need"></div></div><div><h2>Latest from clients and team</h2><div class="list" id="feed"></div></div></div></section>
<section id="v-clients" hidden><h2>Clients</h2><div class="bar"><input id="q" type="search" placeholder="Search name, service or contact" aria-label="Search clients"><select id="fs" aria-label="Stage"></select><select id="fo" aria-label="Lead"></select></div><div id="clist"></div></section>
<section id="v-replies" hidden><h2>Replies and updates</h2><div class="bar"><select id="fk" aria-label="Show"><option value="">Everything</option><option value="owed">Still needs an answer</option><option value="reply">Client replies</option><option value="update">Team updates</option></select><select id="fc" aria-label="Client"></select></div><div class="list" id="rlist"></div></section>
<section id="v-tasks" hidden><h2>Tasks</h2><div class="bar"><select id="fw" aria-label="Whose tasks"></select><select id="fa" aria-label="Type of work"></select><button data-do="cleardone">Clear finished tasks</button></div><p class="mut small">Use the arrows to move a task along.</p><div class="board" id="tlist"></div></section>
<section id="v-inquiries" hidden><div class="hd"><h2>Inquiries</h2><button class="go" data-open="inquiry">Add inquiry</button></div><div class="bar"><select id="fi" aria-label="Show"><option value="">Waiting</option><option value="1">Cleared</option></select></div><div class="list" id="ilist"></div></section>
<section id="v-history" hidden><h2>History</h2><p class="mut">Everything cleared, finished, answered or deleted, and who did it. Nobody can edit or remove these lines.</p><div class="bar"><input id="hq" type="search" placeholder="Search history" aria-label="Search history"><select id="ha" aria-label="What happened"><option value="">Everything</option><option>Cleared</option><option>Finished</option><option>Answered</option><option>Brought back</option><option>Reopened</option><option>Deleted</option></select><select id="hw" aria-label="Who"></select></div><div class="list" id="hlist"></div></section>
<section id="v-team" hidden><div class="hd"><h2>Team</h2><button class="go own" data-open="person">Add staff</button></div><p class="mut">Staff see only the clients you assign. Admins see every client, assign people and can see time. Only the owner can add or remove people.</p><div class="list" id="plist"></div></section>
<section id="v-time" hidden><h2>Time</h2><p class="mut">Counts minutes when the dashboard is open and being used. Work in Canva, email or other apps is not counted. The team can see a note that this is saved.</p><div class="people" id="times"></div></section>
<section id="v-security" hidden><h2>Security</h2><div class="list" id="checks"></div><h2 class="gap">Sign-ins and access changes</h2><div class="list" id="audit"></div></section>
</main><p class="foot2">Your sign-in and sign-out times and your time on this dashboard are saved. Only the owner and admins can see them.</p></div></div>
<dialog id="dlg" aria-labelledby="dt"><div class="dh"><h2 id="dt"></h2><button class="txt" id="x">Close</button></div><div class="db" id="body"></div></dialog>
<noscript>This dashboard needs JavaScript.</noscript>
<script src="<?php echo esc_url( $a . 'app.js?v=' . S2S_OPS_VERSION ); ?>"></script></body></html><?php
	exit;
}, 0 );

add_action( 'login_enqueue_scripts', function () {
	$u = esc_url( plugins_url( 'assets/', S2S_OPS_FILE ) );
	echo '<style>@font-face{font-family:Schibsted;src:url(' . $u . 'schibsted.woff2) format("woff2");font-weight:400 900}body.login{background:#fff;font-family:Schibsted,sans-serif;color:#1c1a1f}.login h1 a{background:#fff url(' . $u . 'logo.png) center/contain no-repeat!important;width:130px!important;height:124px!important}.login form{border:0!important;border-radius:16px!important;box-shadow:0 0 0 1px #e8e5ea,0 12px 32px #1c1a1f0d!important}.login input[type=text],.login input[type=password]{border-radius:10px!important;border-color:#cfcad3!important}.login .button-primary{background:#c93f2b!important;border-color:#c93f2b!important;border-radius:10px!important;padding:2px 22px!important;font-weight:700}.login .message,.login .notice,.login #login_error{border-radius:14px;border-left-width:0!important}.login #nav a,.login #backtoblog a{color:#1c1a1f!important}</style>';
} );
add_filter( 'login_headerurl', function () { return home_url( '/' ); } );
add_filter( 'login_headertext', function () { return 'S2S Operations Centre'; } );
