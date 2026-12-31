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
<div class="logo"><div class="w"><img src="<?php echo esc_url( $a . 'logo.png?v=' . S2S_OPS_VERSION ); ?>" alt="Seed to Scale"></div></div>
<header class="band"><div class="w">
<div class="top"><h1>S2S Operations Centre</h1><div><button class="go" data-open="log">Log a reply or update</button><button data-open="task">Add task</button><button data-open="inquiry">Add inquiry</button><button data-open="client" id="addc" hidden>Add client</button></div></div>
<div class="hero"><span class="big" id="big">&ndash;</span><p id="lead">Loading&hellip;</p></div>
<div class="mix" id="mix"></div></div></header>
<nav aria-label="Sections"><div class="w"><a href="#today">Today</a><a href="#clients">Clients</a><a href="#replies">Replies and updates</a><a href="#tasks">Tasks</a><a href="#inquiries">Inquiries</a><a href="#history">History</a><a href="#team" class="bossy" hidden>Team</a><a href="#security" class="own" hidden>Security</a><span class="who"><span id="me"></span><a id="drv" target="_blank" rel="noopener" hidden>Google Drive</a><a id="prof">My sign-in</a><a id="out">Sign out</a></span></div></nav>
<main class="w"><p id="note" role="status" hidden></p>
<section id="v-today"><div id="loadw" class="bossy" hidden><h2>Who is doing what</h2><div class="list" id="load"></div></div><div class="two"><div><h2>My tasks</h2><div class="list" id="mine"></div><h2 class="gap">Needs attention</h2><div class="list" id="need"></div></div><div><h2>Latest from clients and team</h2><div class="list" id="feed"></div></div></div></section>
<section id="v-clients" hidden><h2>Clients</h2><div class="bar"><input id="q" type="search" placeholder="Search name, service or contact" aria-label="Search clients"><select id="fs" aria-label="Stage"></select><select id="fo" aria-label="Lead"></select></div><div id="clist"></div></section>
<section id="v-replies" hidden><h2>Replies and updates</h2><div class="bar"><select id="fk" aria-label="Show"><option value="">Everything</option><option value="owed">Still needs an answer</option><option value="reply">Client replies</option><option value="update">Team updates</option></select><select id="fc" aria-label="Client"></select></div><div class="list" id="rlist"></div></section>
<section id="v-tasks" hidden><h2>Tasks</h2><div class="bar"><select id="fw" aria-label="Whose tasks"></select><select id="fa" aria-label="Type of work"></select><button data-do="cleardone">Clear finished tasks</button></div><p class="mut small">Use the arrows to move a task along.</p><div class="board" id="tlist"></div></section>
<section id="v-inquiries" hidden><div class="hd"><h2>Inquiries</h2><button class="go" data-open="inquiry">Add inquiry</button></div><div class="bar"><select id="fi" aria-label="Show"><option value="">Waiting</option><option value="1">Cleared</option></select></div><div class="list" id="ilist"></div></section>
<section id="v-history" hidden><h2>History</h2><p class="mut">Everything cleared, finished, answered or deleted, and who did it. Nobody can edit or remove these lines.</p><div class="bar"><input id="hq" type="search" placeholder="Search history" aria-label="Search history"><select id="ha" aria-label="What happened"><option value="">Everything</option><option>Cleared</option><option>Finished</option><option>Answered</option><option>Brought back</option><option>Reopened</option><option>Deleted</option></select><select id="hw" aria-label="Who"></select></div><div class="list" id="hlist"></div></section>
<section id="v-team" hidden><div class="hd"><h2>Team</h2><button class="go own" data-open="person">Add staff</button></div><p class="mut">Staff see only the clients you assign. Managers see every client and can assign people to them. Only the owner can add or remove people.</p><div class="list" id="plist"></div></section>
<section id="v-security" hidden><h2>Security</h2><div class="list" id="checks"></div><h2 class="gap">Sign-ins and access changes</h2><div class="list" id="audit"></div></section>
</main>
<dialog id="dlg" aria-labelledby="dt"><div class="dh"><h2 id="dt"></h2><button class="txt" id="x">Close</button></div><div class="db" id="body"></div></dialog>
<noscript>This dashboard needs JavaScript.</noscript>
<script src="<?php echo esc_url( $a . 'app.js?v=' . S2S_OPS_VERSION ); ?>"></script></body></html><?php
	exit;
}, 0 );

add_action( 'login_enqueue_scripts', function () {
	echo '<style>body.login{background:#fff}.login h1 a{background:url(' . esc_url( plugins_url( 'assets/logo.png', S2S_OPS_FILE ) ) . ') center/contain no-repeat!important;width:150px!important;height:140px!important}.login .button-primary{background:#2d7a3a!important;border-color:#2d7a3a!important}</style>';
} );
add_filter( 'login_headerurl', function () { return home_url( '/' ); } );
add_filter( 'login_headertext', function () { return 'S2S Operations Centre'; } );
