<?php
/** Business development: RFPs we found or applied for, and leads. Admins see it, and staff the owner allows. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const S2S_BD_RFP  = array( 'Found', 'Need the document', 'Writing it', 'Ready to send', 'Applied', 'Won', 'Not chosen', 'Ruled out', 'Closed' );
const S2S_BD_LEAD = array( 'New', 'Ready to email', 'Contacted', 'Replied', 'Interested', 'Call booked', 'Now a prospect', 'No reply', 'Do not contact' );
const S2S_BD_TEXT = array( 'name' => 300, 'work' => 500, 'type' => 100, 'place' => 200, 'budget' => 300, 'price' => 200, 'contact' => 300, 'email' => 200, 'how' => 600, 'reply' => 600, 'next' => 600 );

function s2s_sees_bd( $user_id ) { return s2s_sees_all( $user_id ) || ( 'staff' === s2s_role( $user_id ) && '1' === (string) get_user_meta( (int) $user_id, 's2s_bd', true ) ); }

function s2s_bd_table( $c ) {
	dbDelta( "CREATE TABLE " . s2s_t( 'bd' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(6) NOT NULL,
  ref varchar(100) NOT NULL DEFAULT '',
  name varchar(300) NOT NULL,
  work varchar(500) NOT NULL DEFAULT '',
  type varchar(100) NOT NULL DEFAULT '',
  place varchar(200) NOT NULL DEFAULT '',
  budget varchar(300) NOT NULL DEFAULT '',
  price varchar(200) NOT NULL DEFAULT '',
  due varchar(10) NOT NULL DEFAULT '',
  found_on varchar(10) NOT NULL DEFAULT '',
  sent_on varchar(10) NOT NULL DEFAULT '',
  status varchar(30) NOT NULL,
  link varchar(600) NOT NULL DEFAULT '',
  contact varchar(300) NOT NULL DEFAULT '',
  email varchar(200) NOT NULL DEFAULT '',
  how varchar(600) NOT NULL DEFAULT '',
  reply varchar(600) NOT NULL DEFAULT '',
  next varchar(600) NOT NULL DEFAULT '',
  notes text NOT NULL,
  owner_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  touched tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY kindref (kind,ref)
) $c;" );
}

add_action( 'rest_api_init', function () {
	$see = function () { return s2s_sees_bd( get_current_user_id() ); };
	$r   = function ( $path, $method, $cb ) use ( $see ) { register_rest_route( 's2s/v1', $path, array( 'methods' => $method, 'callback' => $cb, 'permission_callback' => $see ) ); };
	$r( '/bd', 'GET', 's2s_api_bd' );
	$r( '/bd', 'POST', 's2s_api_bd_save' );
	$r( '/bd/(?P<id>\d+)', 'POST', 's2s_api_bd_save' );
	$r( '/bd/(?P<id>\d+)', 'DELETE', 's2s_api_bd_delete' );
	$r( '/bd-sheet', 'POST', 's2s_api_bd_sheet' );
} );

function s2s_api_bd() {
	global $wpdb;
	$rows = $wpdb->get_results( 'SELECT * FROM ' . s2s_t( 'bd' ) . ' ORDER BY id LIMIT 20000' );
	foreach ( $rows as $r ) { foreach ( array( 'id', 'owner_id', 'user_id', 'touched' ) as $k ) { $r->$k = (int) $r->$k; } }
	return $rows;
}
function s2s_bd_link( $v ) {
	$v = s2s_line( $v, 600 );
	return preg_match( '#^https?://#i', $v ) && preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/i', (string) wp_parse_url( $v, PHP_URL_HOST ) ) ? esc_url_raw( $v ) : '';
}
/** The same cleaning for a row typed in and a row from the sheet. Only fields that were sent come back. */
function s2s_bd_clean( $in, $kind ) {
	$d = array();
	foreach ( S2S_BD_TEXT as $k => $max ) { if ( array_key_exists( $k, $in ) ) { $d[ $k ] = s2s_line( $in[ $k ], $max ); } }
	foreach ( array( 'due', 'sent_on', 'found_on' ) as $k ) { if ( array_key_exists( $k, $in ) ) { $d[ $k ] = s2s_day( $in[ $k ] ); } }
	if ( array_key_exists( 'notes', $in ) ) { $d['notes'] = s2s_text( $in['notes'], 6000 ); }
	if ( array_key_exists( 'link', $in ) ) { $d['link'] = s2s_bd_link( $in['link'] ); }
	if ( array_key_exists( 'status', $in ) ) { $d['status'] = s2s_pick( $in['status'], 'lead' === $kind ? S2S_BD_LEAD : S2S_BD_RFP, 'lead' === $kind ? 'New' : 'Found' ); }
	return $d;
}
function s2s_api_bd_save( $q ) {
	global $wpdb;
	$me  = get_current_user_id();
	$id  = (int) s2s_url( $q, 'id' );
	$in  = (array) $q->get_json_params();
	$old = $id ? s2s_row( 'bd', $id ) : null;
	if ( $id && ! $old ) { return s2s_err( 'That entry no longer exists.', 404 ); }
	$kind = $old ? $old->kind : s2s_pick( $in['kind'] ?? '', array( 'rfp', 'lead' ), 'rfp' );
	$d    = s2s_bd_clean( $in, $kind );
	if ( ( $old ? isset( $d['name'] ) : true ) && '' === ( $d['name'] ?? '' ) ) { return s2s_err( 'lead' === $kind ? 'Add the business name first.' : 'Add who the RFP is from first.' ); }
	if ( isset( $d['link'] ) && '' === $d['link'] && '' !== s2s_line( $in['link'] ) ) { return s2s_err( 'Paste the full link, starting with https://' ); }
	if ( isset( $in['owner_id'] ) ) {
		$d['owner_id'] = (int) $in['owner_id'];
		if ( $d['owner_id'] && $d['owner_id'] !== (int) ( $old->owner_id ?? 0 ) && ! s2s_sees_bd( $d['owner_id'] ) ) { return s2s_err( s2s_name( $d['owner_id'] ) . ' cannot see Business development. The owner can turn it on under Team.' ); }
	}
	$status = $d['status'] ?? ( $old->status ?? '' );
	if ( 'Applied' === $status && '' === ( $d['sent_on'] ?? ( $old->sent_on ?? '' ) ) ) { $d['sent_on'] = s2s_ab( 'Y-m-d' ); }
	$d['touched']    = 1;
	$d['updated_at'] = s2s_now();
	if ( $old ) { $ok = $wpdb->update( s2s_t( 'bd' ), $d, array( 'id' => $id ) ); }
	else {
		$d += array( 'kind' => $kind, 'status' => 'lead' === $kind ? 'New' : 'Found', 'notes' => '', 'found_on' => s2s_ab( 'Y-m-d' ), 'user_id' => $me, 'created_at' => s2s_now() );
		$ok = $wpdb->insert( s2s_t( 'bd' ), $d );
		$id = (int) $wpdb->insert_id;
	}
	if ( false === $ok ) { return s2s_err( 'That did not save. Try again.', 500 ); }
	$now  = s2s_row( 'bd', $id );
	$line = function ( $text ) use ( $now ) { return (object) array( 'id' => $now->id, 'title' => $now->name . ( $now->work && 'rfp' === $now->kind ? ', ' . $now->work : '' ), 'body' => $text ); };
	if ( ! $old ) { s2s_history( 'bd', $line( $now->status ), 'Added' ); }
	elseif ( $old->status !== $now->status ) { s2s_history( 'bd', $line( 'From ' . $old->status . ' to ' . $now->status ), 'Changed' ); }
	$out = array( 'id' => $id );
	$own = (int) $now->owner_id;
	if ( $own !== (int) ( $old->owner_id ?? 0 ) ) {
		s2s_history( 'bd', $line( s2s_moved( 'Assigned person', $old->owner_id ?? 0, $own ) ), 'Assigned' );
		if ( $own && $own !== $me ) {
			$out['told'] = s2s_tell( $own, ( 'lead' === $kind ? 'A lead for you: ' : 'An RFP for you: ' ) . $now->name, s2s_name( $me ) . " gave you this:\n\n" . $now->name . ( $now->work ? "\n" . $now->work : '' ) . ( $now->due ? "\nDeadline: " . wp_date( 'F j, Y', strtotime( $now->due . ' 12:00 UTC' ), new DateTimeZone( 'UTC' ) ) : '' ) . ( $now->next ? "\nNext: " . $now->next : '' ), '/?view=bd' );
		}
	}
	return $out;
}
function s2s_api_bd_delete( $q ) {
	global $wpdb;
	$row = s2s_row( 'bd', (int) s2s_url( $q, 'id' ) );
	if ( ! $row ) { return array( 'ok' => true ); }
	if ( ! s2s_sees_all( get_current_user_id() ) && (int) $row->user_id !== get_current_user_id() ) { return s2s_err( 'Only an admin, or the person who added this, can delete it.', 403 ); }
	s2s_history( 'bd', (object) array( 'id' => $row->id, 'title' => $row->name, 'body' => trim( $row->work . "\n" . $row->status ) ), 'Deleted' );
	$wpdb->delete( s2s_t( 'bd' ), array( 'id' => $row->id ) );
	s2s_audit( 'Deleted from Business development: ' . mb_substr( $row->name, 0, 120 ) );
	return array( 'ok' => true );
}
/** Rows from the daily sheet. New ones are added. Known ones are brought up to date, but what someone here typed is never written over. */
function s2s_api_bd_sheet( $q ) {
	global $wpdb;
	$rows = $q->get_json_params()['rows'] ?? null;
	if ( ! is_array( $rows ) || ! $rows || count( $rows ) > 3000 ) { return s2s_err( 'That sheet has no RFPs or leads to add.' ); }
	$have = array();
	foreach ( $wpdb->get_results( 'SELECT * FROM ' . s2s_t( 'bd' ) . " WHERE ref <> ''" ) as $r ) { $have[ $r->kind . '|' . $r->ref ] = $r; }
	$n = array( 'added' => 0, 'changed' => 0, 'same' => 0 );
	foreach ( $rows as $in ) {
		if ( ! is_array( $in ) ) { continue; }
		$kind = s2s_pick( $in['kind'] ?? '', array( 'rfp', 'lead' ), 'rfp' );
		$ref  = s2s_line( $in['ref'] ?? '', 100 );
		$d    = s2s_bd_clean( $in, $kind );
		if ( '' === $ref || '' === ( $d['name'] ?? '' ) ) { continue; }
		$old = $have[ $kind . '|' . $ref ] ?? null;
		if ( ! $old ) {
			$d += array( 'kind' => $kind, 'ref' => $ref, 'status' => 'lead' === $kind ? 'New' : 'Found', 'notes' => '', 'created_at' => s2s_now(), 'updated_at' => s2s_now() );
			if ( $wpdb->insert( s2s_t( 'bd' ), $d ) ) { $n['added']++; $have[ $kind . '|' . $ref ] = (object) ( $d + array( 'id' => $wpdb->insert_id, 'touched' => 0 ) ); }
			continue;
		}
		foreach ( $d as $k => $v ) {
			$was = (string) ( $old->$k ?? '' );
			if ( $v === $was || '' === $v || ( (int) $old->touched && '' !== $was ) ) { unset( $d[ $k ] ); }
		}
		if ( ! $d ) { $n['same']++; continue; }
		$d['updated_at'] = s2s_now();
		if ( false !== $wpdb->update( s2s_t( 'bd' ), $d, array( 'id' => $old->id ) ) ) { $n['changed']++; }
	}
	s2s_audit( 'Added the business development sheet: ' . $n['added'] . ' new, ' . $n['changed'] . ' updated' );
	return $n;
}
