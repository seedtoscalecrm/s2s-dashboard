<?php
/** Tables, roles and who can see what. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function s2s_t( $name ) { global $wpdb; return $wpdb->prefix . 's2s_' . $name; }
function s2s_now() { return gmdate( 'Y-m-d H:i:s' ); }

function s2s_ops_activate() {
	$host  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	$count = (int) wp_count_posts( 'page' )->publish + (int) wp_count_posts( 'post' )->publish;
	if ( in_array( $host, array( 's2sgrowth.com', 'www.s2sgrowth.com' ), true ) || class_exists( 'WooCommerce' ) || $count > 10 ) {
		wp_die( 'Not activated. S2S Operations Centre puts the whole site behind a login, so it must be installed on its own WordPress site, such as team.s2sgrowth.com, not on a public website. Nothing was changed.', 'Wrong site', array( 'back_link' => true ) );
	}
	if ( ! get_current_user_id() && ! get_option( 's2s_owner' ) ) {
		wp_die( 'Activate this plugin from the Plugins page while signed in as the owner.' );
	}
	s2s_ops_tables();
	add_role( 's2s_staff', 'S2S staff', array( 'read' => true ) );
	add_role( 's2s_manager', 'S2S manager', array( 'read' => true ) );
	if ( ! get_option( 's2s_owner' ) ) { update_option( 's2s_owner', get_current_user_id(), true ); }
	update_option( 'blog_public', 0 );
	update_option( 'users_can_register', 0 );
	s2s_audit( 'Turned on the Operations Centre' );
}

/** Uploading a newer version does not run activation, so tables are brought up to date here, once. */
add_action( 'init', function () {
	if ( (int) get_option( 's2s_db' ) >= 8 || ! get_option( 's2s_owner' ) ) { return; }
	if ( (int) get_option( 's2s_db_lock' ) && time() - (int) get_option( 's2s_db_lock' ) > 300 ) { delete_option( 's2s_db_lock' ); }
	if ( ! add_option( 's2s_db_lock', time(), '', false ) ) { return; }
	s2s_ops_tables();
	if ( (int) get_option( 's2s_db' ) >= 8 ) { s2s_add_own_brands(); }
	delete_option( 's2s_db_lock' );
}, 0 );

/** Psalmkin and Measurement Studio join the client list once, if they are not there already. */
function s2s_add_own_brands() {
	global $wpdb;
	if ( get_option( 's2s_brands' ) || ! (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . s2s_t( 'clients' ) ) ) { return; }
	update_option( 's2s_brands', 1 );
	foreach ( array( 'Psalmkin' => 'Bible animation series for kids', 'Measurement Studio' => 'Remote measuring tool for fashion designers' ) as $name => $what ) {
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . s2s_t( 'clients' ) . ' WHERE name = %s', $name ) ) ) {
			$wpdb->insert( s2s_t( 'clients' ), array( 'name' => $name, 'stage' => 'Active', 'lead_id' => s2s_owner_id(), 'industry' => $what, 'notes' => '', 'created_at' => s2s_now(), 'updated_at' => s2s_now() ) );
		}
	}
}

function s2s_ops_tables() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$c = $wpdb->get_charset_collate();
	s2s_bd_table( $c );
	dbDelta( "CREATE TABLE " . s2s_t( 'clients' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(200) NOT NULL,
  stage varchar(20) NOT NULL,
  lead_id bigint(20) unsigned NOT NULL DEFAULT 0,
  industry varchar(200) NOT NULL DEFAULT '',
  services varchar(400) NOT NULL DEFAULT '',
  contact varchar(200) NOT NULL DEFAULT '',
  email varchar(200) NOT NULL DEFAULT '',
  notes text NOT NULL,
  link varchar(500) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id)
) $c;" );
	dbDelta( "CREATE TABLE " . s2s_t( 'log' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_id bigint(20) unsigned NOT NULL,
  kind varchar(10) NOT NULL,
  channel varchar(20) NOT NULL,
  day varchar(10) NOT NULL,
  body text NOT NULL,
  needs_reply tinyint(1) NOT NULL DEFAULT 0,
  answered tinyint(1) NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY client_id (client_id)
) $c;" );
	dbDelta( "CREATE TABLE " . s2s_t( 'tasks' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_id bigint(20) unsigned NOT NULL DEFAULT 0,
  title varchar(400) NOT NULL,
  owner_id bigint(20) unsigned NOT NULL DEFAULT 0,
  due varchar(10) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL,
  area varchar(30) NOT NULL DEFAULT 'Client work',
  link varchar(500) NOT NULL DEFAULT '',
  details varchar(4000) NOT NULL DEFAULT '',
  cleared tinyint(1) NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY client_id (client_id)
) $c;" );
	dbDelta( "CREATE TABLE " . s2s_t( 'comments' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  body text NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY client_id (client_id)
) $c;" );
	dbDelta( "CREATE TABLE " . s2s_t( 'access' ) . " (
  client_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (client_id,user_id)
) $c;" );
	dbDelta( "CREATE TABLE " . s2s_t( 'audit' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  action varchar(300) NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id)
) $c;" );
	dbDelta( "CREATE TABLE " . s2s_t( 'inquiries' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(200) NOT NULL,
  email varchar(200) NOT NULL DEFAULT '',
  phone varchar(60) NOT NULL DEFAULT '',
  source varchar(100) NOT NULL DEFAULT '',
  body text NOT NULL,
  owner_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  cleared tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id)
) $c;" );
	dbDelta( "CREATE TABLE " . s2s_t( 'history' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(20) NOT NULL,
  ref_id bigint(20) unsigned NOT NULL,
  client_id bigint(20) unsigned NOT NULL DEFAULT 0,
  client varchar(200) NOT NULL DEFAULT '',
  title varchar(400) NOT NULL DEFAULT '',
  details text NOT NULL,
  action varchar(20) NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY client_id (client_id)
) $c;" );
	dbDelta( "CREATE TABLE " . s2s_t( 'days' ) . " (
  user_id bigint(20) unsigned NOT NULL,
  day varchar(10) NOT NULL,
  first_at datetime NOT NULL,
  last_at datetime NOT NULL,
  seconds int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (user_id,day)
) $c;" );
	dbDelta( "CREATE TABLE " . s2s_t( 'photos' ) . " (
  user_id bigint(20) unsigned NOT NULL,
  kind varchar(10) NOT NULL,
  stamp varchar(12) NOT NULL,
  data longtext NOT NULL,
  PRIMARY KEY  (user_id,kind)
) $c;" );
	dbDelta( "CREATE TABLE " . s2s_t( 'money' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(10) NOT NULL,
  day varchar(10) NOT NULL,
  party varchar(200) NOT NULL,
  category varchar(60) NOT NULL,
  currency varchar(3) NOT NULL DEFAULT 'CAD',
  rate decimal(16,8) NOT NULL DEFAULT 1,
  amount bigint(20) NOT NULL,
  gst bigint(20) NOT NULL DEFAULT 0,
  cpp bigint(20) NOT NULL DEFAULT 0,
  ei bigint(20) NOT NULL DEFAULT 0,
  tax bigint(20) NOT NULL DEFAULT 0,
  ecpp bigint(20) NOT NULL DEFAULT 0,
  worker varchar(40) NOT NULL DEFAULT '',
  client_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'Paid',
  use_pct int(10) unsigned NOT NULL DEFAULT 100,
  notes text NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY day (day)
) $c;" );
	dbDelta( "CREATE TABLE " . s2s_t( 'receipts' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  money_id bigint(20) unsigned NOT NULL,
  name varchar(200) NOT NULL,
  bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  data longtext NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY money_id (money_id)
) $c;" );
	dbDelta( "CREATE TABLE " . s2s_t( 'invoices' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  yr int(10) unsigned NOT NULL,
  num int(10) unsigned NOT NULL,
  client_id bigint(20) unsigned NOT NULL DEFAULT 0,
  bill_name varchar(200) NOT NULL,
  bill_email varchar(200) NOT NULL DEFAULT '',
  bill_address text NOT NULL,
  day varchar(10) NOT NULL,
  due varchar(10) NOT NULL,
  currency varchar(3) NOT NULL DEFAULT 'CAD',
  items longtext NOT NULL,
  tax_name varchar(20) NOT NULL DEFAULT 'No tax',
  sub bigint(20) NOT NULL DEFAULT 0,
  tax bigint(20) NOT NULL DEFAULT 0,
  total bigint(20) NOT NULL DEFAULT 0,
  notes text NOT NULL,
  biz text NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'Unpaid',
  paid_day varchar(10) NOT NULL DEFAULT '',
  method varchar(40) NOT NULL DEFAULT '',
  money_id bigint(20) unsigned NOT NULL DEFAULT 0,
  plan bigint(20) unsigned NOT NULL DEFAULT 0,
  part int(10) unsigned NOT NULL DEFAULT 0,
  parts int(10) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY yr_num (yr,num)
) $c;" );
	dbDelta( "CREATE TABLE " . s2s_t( 'files' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_id bigint(20) unsigned NOT NULL,
  name varchar(200) NOT NULL,
  label varchar(40) NOT NULL,
  private tinyint(1) NOT NULL DEFAULT 0,
  bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  hash varchar(64) NOT NULL,
  data longtext NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY client_id (client_id)
) $c;" );
	dbDelta( "CREATE TABLE " . s2s_t( 'signs' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  file_id bigint(20) unsigned NOT NULL,
  client_id bigint(20) unsigned NOT NULL DEFAULT 0,
  name varchar(200) NOT NULL,
  email varchar(200) NOT NULL,
  message text NOT NULL,
  token varchar(64) NOT NULL,
  status varchar(20) NOT NULL,
  hash varchar(64) NOT NULL,
  ours varchar(200) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  expires_at datetime NOT NULL,
  opened_at datetime DEFAULT NULL,
  signed_at datetime DEFAULT NULL,
  signed_name varchar(200) NOT NULL DEFAULT '',
  ip varchar(45) NOT NULL DEFAULT '',
  agent varchar(300) NOT NULL DEFAULT '',
  cert longtext NOT NULL,
  PRIMARY KEY  (id),
  KEY file_id (file_id)
) $c;" );
	foreach ( array( 'invoices' => 'parts', 'files' => 'data', 'signs' => 'cert', 'money' => 'use_pct', 'receipts' => 'data', 'clients' => 'link', 'tasks' => 'cleared', 'inquiries' => 'cleared', 'history' => 'action', 'days' => 'seconds', 'photos' => 'data', 'bd' => 'touched' ) as $t => $col ) {
		if ( ! in_array( $col, (array) $wpdb->get_col( 'SHOW COLUMNS FROM ' . s2s_t( $t ) ), true ) ) { return; } // Try again on the next visit.
	}
	if ( (int) get_option( 's2s_db' ) < 3 ) { // Anything cleared before history existed is listed without a name.
		foreach ( array( 'tasks', 'inquiries' ) as $t ) {
			foreach ( $wpdb->get_results( 'SELECT * FROM ' . s2s_t( $t ) . ' WHERE cleared = 1' ) as $row ) { s2s_history( $t, $row, 'Cleared', 0, $row->updated_at ); }
		}
	}
	update_option( 's2s_db', 8 );
}

/** The one owner account. 0 only if that account no longer exists. */
function s2s_owner_id() {
	static $ok = array();
	$id = (int) get_option( 's2s_owner' );
	if ( ! $id ) { return 0; }
	if ( ! isset( $ok[ $id ] ) ) { $ok[ $id ] = (bool) get_userdata( $id ); }
	return $ok[ $id ] ? $id : 0;
}

/** owner, manager, staff, or '' for no access. */
function s2s_role( $user_id ) {
	$user_id = (int) $user_id;
	if ( ! $user_id ) { return ''; }
	if ( $user_id === s2s_owner_id() ) { return 'owner'; }
	if ( get_user_meta( $user_id, 's2s_off', true ) ) { return ''; }
	$u = get_userdata( $user_id );
	if ( ! $u ) { return ''; }
	if ( in_array( 's2s_manager', $u->roles, true ) ) { return 'manager'; }
	if ( in_array( 's2s_staff', $u->roles, true ) ) { return 'staff'; }
	return '';
}
function s2s_sees_all( $user_id ) { return in_array( s2s_role( $user_id ), array( 'owner', 'manager' ), true ); }

/** Accounts, salaries and everyone's hours: the owner, and admins the owner has made account admins. */
function s2s_sees_money( $user_id ) { $r = s2s_role( $user_id ); return 'owner' === $r || ( 'manager' === $r && '1' === (string) get_user_meta( (int) $user_id, 's2s_money', true ) ); }
/** The role as shown to people. */
function s2s_shown_role( $user_id ) { $r = s2s_role( $user_id ); return 'manager' === $r && s2s_sees_money( $user_id ) ? 'accounts' : $r; }

function s2s_client_ids( $user_id ) {
	global $wpdb;
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT client_id FROM ' . s2s_t( 'access' ) . ' WHERE user_id = %d', $user_id ) ) );
}
function s2s_can_client( $user_id, $client_id ) {
	if ( s2s_sees_all( $user_id ) ) { return true; }
	return 'staff' === s2s_role( $user_id ) && in_array( (int) $client_id, s2s_client_ids( $user_id ), true );
}
function s2s_can_inquiry( $user_id, $q ) {
	return s2s_sees_all( $user_id ) || ( 'staff' === s2s_role( $user_id ) && in_array( (int) $user_id, array( (int) $q->owner_id, (int) $q->user_id ), true ) );
}
function s2s_can_task( $user_id, $t ) {
	if ( s2s_sees_all( $user_id ) ) { return true; }
	if ( 'staff' !== s2s_role( $user_id ) ) { return false; }
	if ( 'Business development' === $t->area && ! (int) $t->client_id && s2s_sees_bd( $user_id ) ) { return true; }
	return (int) $t->client_id ? s2s_can_client( $user_id, $t->client_id ) : in_array( (int) $user_id, array( (int) $t->owner_id, (int) $t->user_id ), true );
}

/** Everyone with an account here, switched off or not. */
function s2s_people() {
	$ids = get_users( array( 'role__in' => array( 's2s_staff', 's2s_manager' ), 'fields' => 'ID', 'orderby' => 'display_name' ) );
	if ( s2s_owner_id() ) { array_unshift( $ids, s2s_owner_id() ); }
	return array_map( 'get_userdata', array_unique( array_map( 'intval', $ids ) ) );
}
function s2s_name( $user_id ) {
	$u = $user_id ? get_userdata( $user_id ) : null;
	return $u ? s2s_plain_name( $u->display_name ) : 'Imported record';
}
/** WordPress uses the email address as the name when none was given. Show the part before the @ instead. */
function s2s_plain_name( $n ) { return is_email( $n ) ? ucwords( str_replace( array( '.', '_', '-' ), ' ', strtok( $n, '@' ) ) ) : $n; }
/** A permanent line for every item cleared, finished, answered, brought back or deleted. Nothing in the dashboard can edit or remove these. */
function s2s_history( $kind, $row, $action, $user_id = null, $at = null ) {
	global $wpdb;
	$cid  = 'clients' === $kind ? (int) $row->id : (int) ( $row->client_id ?? 0 );
	$body = (string) ( $row->body ?? $row->details ?? $row->notes ?? '' );
	$wpdb->insert( s2s_t( 'history' ), array(
		'kind'       => $kind,
		'ref_id'     => (int) $row->id,
		'client_id'  => $cid,
		'client'     => $cid ? (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM ' . s2s_t( 'clients' ) . ' WHERE id = %d', $cid ) ) : '',
		'title'      => mb_substr( (string) ( $row->title ?? $row->name ?? '' ), 0, 400 ),
		'details'    => mb_substr( $body, 0, 2000 ),
		'action'     => $action,
		'user_id'    => null === $user_id ? get_current_user_id() : $user_id,
		'created_at' => $at ?: s2s_now(),
	) );
}
/** A permanent line for every change of who is responsible: who, from whom, by whom and when. */
function s2s_assigned( $kind, $row, $text ) {
	if ( ! $row ) { return; }
	$row = clone $row;
	$row->body = $text;
	s2s_history( $kind, $row, 'Assigned' );
}
function s2s_moved( $what, $from, $to ) {
	$from = (int) $from; $to = (int) $to;
	if ( $from && $to ) { return $what . ' changed from ' . s2s_name( $from ) . ' to ' . s2s_name( $to ); }
	return $to ? $what . ' set to ' . s2s_name( $to ) : $what . ' removed: ' . s2s_name( $from );
}
/** A date in Alberta time. Alberta stopped changing its clocks on November 1, 2026 and stays at UTC-6. Older servers do not know that yet. */
function s2s_ab( $format, $ts = null ) {
	$ts = null === $ts ? time() : (int) $ts;
	return wp_date( $format, $ts, new DateTimeZone( $ts >= 1793520000 ? '-06:00' : 'America/Edmonton' ) );
}
function s2s_audit( $action, $user_id = null ) {
	global $wpdb;
	$wpdb->insert( s2s_t( 'audit' ), array( 'user_id' => null === $user_id ? get_current_user_id() : $user_id, 'action' => mb_substr( $action, 0, 300 ), 'created_at' => s2s_now() ) );
	if ( $wpdb->insert_id && 0 === $wpdb->insert_id % 200 ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . s2s_t( 'audit' ) . ' WHERE id < %d', $wpdb->insert_id - 5000 ) );
	}
}
