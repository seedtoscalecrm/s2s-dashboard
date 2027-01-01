<?php
/** Invoices and receipts. Marking an invoice paid records the income, so nothing is typed twice. Owner and account admins only. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const S2S_TAXES = array( 'No tax' => 0, 'GST 5%' => 5, 'HST 13%' => 13, 'HST 14%' => 14, 'HST 15%' => 15 );
const S2S_HOW   = array( 'Interac e-Transfer', 'Bank transfer', 'Card', 'PayPal', 'Stripe', 'Wise', 'Cheque', 'Cash', 'Other' );

add_action( 'rest_api_init', function () {
	$boss = function () { return s2s_sees_money( get_current_user_id() ); };
	$own  = function () { return 'owner' === s2s_role( get_current_user_id() ); };
	$r    = function ( $path, $cb, $perm ) { register_rest_route( 's2s/v1', $path, array( 'methods' => 'POST', 'callback' => $cb, 'permission_callback' => $perm ) ); };
	$r( '/invoices', 's2s_api_invoice_save', $boss );
	$r( '/invoices/(?P<id>\d+)', 's2s_api_invoice_save', $boss );
	$r( '/invoices/(?P<id>\d+)/paid', 's2s_api_invoice_paid', $boss );
	$r( '/invoices/(?P<id>\d+)/cancel', 's2s_api_invoice_cancel', $boss );
	$r( '/plans', 's2s_api_plan_save', $boss );
	$r( '/plans/(?P<id>\d+)', 's2s_api_plan_save', $boss );
	$r( '/invoice-settings', 's2s_api_invoice_settings', $own ); // Payment details decide where clients send money, so only the owner changes them.
} );

function s2s_invoice_set() {
	$s = (array) get_option( 's2s_invoice', array() );
	$o = array( 'days' => min( 120, max( 0, (int) ( $s['days'] ?? 14 ) ) ) );
	foreach ( array( 'name', 'address', 'email', 'gst_no', 'pay', 'cc' ) as $k ) { $o[ $k ] = (string) ( $s[ $k ] ?? '' ); }
	return $o;
}
function s2s_api_invoice_settings( $q ) {
	$in = (array) $q->get_json_params();
	$o  = array( 'name' => s2s_line( $in['name'] ?? '' ), 'address' => s2s_text( $in['address'] ?? '', 400 ), 'email' => sanitize_email( $in['email'] ?? '' ), 'cc' => sanitize_email( $in['cc'] ?? '' ), 'gst_no' => s2s_line( $in['gst_no'] ?? '', 40 ), 'pay' => s2s_text( $in['pay'] ?? '', 1500 ), 'days' => min( 120, max( 0, (int) ( $in['days'] ?? 14 ) ) ) );
	if ( '' === $o['name'] ) { return s2s_err( 'Add the business name that goes on invoices.' ); }
	update_option( 's2s_invoice', $o, false );
	s2s_audit( 'Changed the invoice and payment details' );
	return array( 'ok' => true );
}
function s2s_invoice_no( $r ) { return sprintf( 'S2S-%d-%03d', $r->yr, $r->num ); }
function s2s_invoices() {
	global $wpdb;
	$out = array();
	foreach ( $wpdb->get_results( 'SELECT * FROM ' . s2s_t( 'invoices' ) . ' ORDER BY yr DESC, num DESC LIMIT 2000' ) as $r ) {
		foreach ( array( 'id', 'yr', 'num', 'client_id', 'sub', 'tax', 'total', 'money_id', 'plan', 'part', 'parts', 'user_id' ) as $k ) { $r->$k = (int) $r->$k; }
		$r->no    = s2s_invoice_no( $r );
		$r->items = json_decode( $r->items, true );
		$r->biz   = json_decode( $r->biz, true );
		$r->who   = s2s_name( $r->user_id );
		$out[]    = $r;
	}
	return $out;
}
function s2s_invoice_history( $r, $action, $text ) {
	s2s_history( 'money', (object) array( 'id' => $r->id, 'title' => 'Invoice ' . s2s_invoice_no( $r ) . ', ' . $r->bill_name, 'body' => $text . ' ' . number_format( $r->total / 100, 2 ) . ' ' . $r->currency ), $action );
}

function s2s_api_invoice_save( $q ) { return s2s_invoice_put( (int) s2s_url( $q, 'id' ), (array) $q->get_json_params() ); }
/** $more holds the payment plan fields. They never come from the browser directly. */
function s2s_invoice_put( $id, $in, $more = array(), $check = false ) {
	global $wpdb;
	$old = $id ? s2s_row( 'invoices', $id ) : null;
	if ( $id && ! $old ) { return s2s_err( 'That invoice no longer exists.', 404 ); }
	if ( $old && 'Unpaid' !== $old->status ) { return s2s_err( 'Only an unpaid invoice can be changed.' ); }
	$biz = s2s_invoice_set();
	if ( '' === $biz['name'] ) { return s2s_err( 'The owner needs to fill in the invoice details first.' ); }
	$client = s2s_row( 'clients', (int) ( $in['client_id'] ?? 0 ) );
	$d      = array(
		'client_id' => $client ? (int) $client->id : 0,
		'bill_name' => s2s_line( $in['bill_name'] ?? '' ) ?: ( $client ? $client->name : '' ),
		'bill_email' => sanitize_email( $in['bill_email'] ?? '' ),
		'bill_address' => s2s_text( $in['bill_address'] ?? '', 400 ),
		'day'       => s2s_day( $in['day'] ?? '' ),
		'due'       => s2s_day( $in['due'] ?? '' ),
		'currency'  => s2s_pick( $in['currency'] ?? '', S2S_CUR, 'CAD' ),
		'tax_name'  => 'yes' === s2s_books_set()['gst'] ? s2s_pick( $in['tax_name'] ?? '', array_keys( S2S_TAXES ), 'No tax' ) : 'No tax',
		'notes'     => s2s_text( $in['notes'] ?? '', 1500 ),
	);
	if ( '' === $d['bill_name'] ) { return s2s_err( 'Choose the client first.' ); }
	if ( '' === $d['day'] || '' === $d['due'] ) { return s2s_err( 'Add both dates.' ); }
	if ( $d['due'] < $d['day'] ) { return s2s_err( 'The due date is before the invoice date.' ); }
	$items = array();
	$sub   = 0;
	foreach ( array_slice( is_array( $in['items'] ?? null ) ? $in['items'] : array(), 0, 30 ) as $i ) {
		$i = (array) $i;
		$t = s2s_line( $i['d'] ?? '', 300 );
		$n = s2s_cents( $i['q'] ?? '1' );
		$p = s2s_cents( $i['p'] ?? '' );
		if ( '' === $t && ! $p ) { continue; }
		if ( '' === $t ) { return s2s_err( 'Say what each line is for.' ); }
		if ( false === $n || false === $p || $n < 1 || $p < 1 || $n > 10000000 ) { return s2s_err( 'Type the quantity and price as plain numbers, like 2 and 350.00.' ); }
		$a       = (int) round( $n * $p / 100 );
		$sub    += $a;
		$items[] = array( 'd' => $t, 'q' => $n, 'p' => $p, 'a' => $a );
	}
	if ( ! $items ) { return s2s_err( 'Add at least one line.' ); }
	if ( $sub > 1000000000000 ) { return s2s_err( 'That total is too large.' ); }
	$d['items'] = wp_json_encode( $items );
	$d['sub']   = $sub;
	$d['tax']   = (int) round( $sub * S2S_TAXES[ $d['tax_name'] ] / 100 );
	$d['total'] = $sub + $d['tax'];
	if ( $d['tax'] && '' === $biz['gst_no'] ) { return s2s_err( 'Add the GST number in the invoice details before charging tax. Clients need it on the invoice.' ); }
	if ( $check ) { return array( 'total' => $d['total'] ); }
	$d              += $more;
	$d['biz']        = wp_json_encode( $biz );
	$d['updated_at'] = s2s_now();
	if ( $old ) {
		if ( false === $wpdb->update( s2s_t( 'invoices' ), $d, array( 'id' => $id, 'status' => 'Unpaid' ) ) ) { return s2s_err( 'That did not save. Try again.', 500 ); }
		s2s_invoice_history( s2s_row( 'invoices', $id ), 'Changed', 'Was ' . number_format( $old->total / 100, 2 ) . ' ' . $old->currency . '. Now' );
		return array( 'id' => $id );
	}
	$d += array( 'status' => 'Unpaid', 'user_id' => get_current_user_id(), 'created_at' => s2s_now(), 'yr' => (int) substr( $d['day'], 0, 4 ), 'paid_day' => '', 'method' => '', 'money_id' => 0 );
	$quiet = $wpdb->suppress_errors( true );
	for ( $try = 0; $try < 5; $try++ ) { // The database refuses a number twice, so two people saving together each get their own.
		$d['num'] = 1 + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(num) FROM ' . s2s_t( 'invoices' ) . ' WHERE yr = %d', $d['yr'] ) );
		if ( $wpdb->insert( s2s_t( 'invoices' ), $d ) ) { $id = (int) $wpdb->insert_id; break; }
	}
	$wpdb->suppress_errors( $quiet );
	return $id ? array( 'id' => $id ) : s2s_err( 'That did not save. Try again.', 500 );
}

function s2s_api_invoice_paid( $q ) {
	global $wpdb;
	$r  = s2s_row( 'invoices', (int) s2s_url( $q, 'id' ) );
	$in = (array) $q->get_json_params();
	if ( ! $r ) { return s2s_err( 'That invoice no longer exists.', 404 ); }
	$day = s2s_day( $in['day'] ?? '' );
	$how = s2s_pick( $in['method'] ?? '', S2S_HOW, '' );
	if ( '' === $day ) { return s2s_err( 'Add the date the money arrived.' ); }
	if ( '' === $how ) { return s2s_err( 'Choose how they paid.' ); }
	// Only one click can turn it from unpaid to paid, so the income is never recorded twice.
	if ( 1 !== $wpdb->update( s2s_t( 'invoices' ), array( 'status' => 'Paid', 'paid_day' => $day, 'method' => $how, 'updated_at' => s2s_now() ), array( 'id' => $r->id, 'status' => 'Unpaid' ) ) ) { return s2s_err( 'This invoice is already paid or cancelled.' ); }
	$ask = new WP_REST_Request( 'POST' );
	$ask->set_header( 'Content-Type', 'application/json' );
	$ask->set_body( wp_json_encode( array( 'kind' => 'income', 'day' => $day, 'party' => $r->bill_name, 'category' => 'Client payment', 'client_id' => (int) $r->client_id, 'currency' => $r->currency, 'rate' => $in['rate'] ?? '', 'amount' => sprintf( '%d.%02d', intdiv( $r->total, 100 ), $r->total % 100 ), 'gst' => sprintf( '%d.%02d', intdiv( $r->tax, 100 ), $r->tax % 100 ), 'status' => 'Paid', 'notes' => 'Invoice ' . s2s_invoice_no( $r ) . '. Paid by ' . $how . '.' ) ) );
	$m = s2s_api_book_save( $ask );
	if ( ! is_array( $m ) ) {
		$wpdb->update( s2s_t( 'invoices' ), array( 'status' => 'Unpaid', 'paid_day' => '', 'method' => '' ), array( 'id' => $r->id ) );
		return $m;
	}
	$wpdb->update( s2s_t( 'invoices' ), array( 'money_id' => $m['id'] ), array( 'id' => $r->id ) );
	s2s_invoice_history( $r, 'Paid', 'Paid by ' . $how . ' on ' . $day . ':' );
	return array( 'id' => (int) $r->id, 'money_id' => $m['id'] );
}
/** When an income entry is deleted, its invoice goes back to unpaid. */
function s2s_invoice_unpay( $money_id ) {
	global $wpdb;
	$wpdb->update( s2s_t( 'invoices' ), array( 'status' => 'Unpaid', 'paid_day' => '', 'method' => '', 'money_id' => 0, 'updated_at' => s2s_now() ), array( 'money_id' => (int) $money_id ) );
}
function s2s_api_invoice_cancel( $q ) {
	global $wpdb;
	$r  = s2s_row( 'invoices', (int) s2s_url( $q, 'id' ) );
	$on = ! empty( ( (array) $q->get_json_params() )['cancel'] );
	if ( ! $r || 1 !== $wpdb->update( s2s_t( 'invoices' ), array( 'status' => $on ? 'Cancelled' : 'Unpaid', 'updated_at' => s2s_now() ), array( 'id' => $r->id, 'status' => $on ? 'Unpaid' : 'Cancelled' ) ) ) { return s2s_err( 'A paid invoice cannot be cancelled. Delete its income entry first.' ); }
	s2s_invoice_history( $r, $on ? 'Cancelled' : 'Reopened', $on ? 'Cancelled.' : 'Reopened.' );
	return array( 'ok' => true );
}

/* ---- Payment plans. Each payment is an invoice with its own due date, so paying one, its receipt and its income all work the same way. ---- */
function s2s_api_plan_save( $q ) {
	global $wpdb;
	$plan = (int) s2s_url( $q, 'id' );
	$in   = (array) $q->get_json_params();
	$t    = s2s_t( 'invoices' );
	$have = array();
	foreach ( $plan ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE plan = %d AND status <> 'Cancelled' ORDER BY due, id", $plan ) ) : array() as $r ) { $have[ (int) $r->id ] = $r; }
	if ( $plan && ! $have ) { return s2s_err( 'That payment plan no longer exists.', 404 ); }
	$what = s2s_line( $in['title'] ?? '', 200 );
	if ( '' === $what ) { return s2s_err( 'Say what the plan is for.' ); }
	$paid = array_filter( $have, function ( $r ) { return 'Unpaid' !== $r->status; } );
	$new  = array();
	foreach ( array_slice( is_array( $in['parts'] ?? null ) ? $in['parts'] : array(), 0, 36 ) as $p ) {
		$p  = (array) $p;
		$id = (int) ( $p['id'] ?? 0 );
		if ( isset( $paid[ $id ] ) ) { continue; }
		$due = s2s_day( $p['due'] ?? '' );
		if ( '' === $due || ! s2s_cents( $p['amount'] ?? '' ) ) { return s2s_err( 'Each payment needs a date and an amount, like 1500.00.' ); }
		$new[] = array( 'id' => isset( $have[ $id ] ) ? $id : 0, 'due' => $due, 'amount' => (string) $p['amount'] );
	}
	if ( count( $new ) + count( $paid ) < 2 ) { return s2s_err( 'A plan needs at least two payments. For one payment, make an invoice.' ); }
	usort( $new, function ( $a, $b ) { return strcmp( $a['due'], $b['due'] ); } );
	$n     = count( $paid );
	$of    = $n + count( $new );
	$days  = s2s_invoice_set()['days'];
	$today = s2s_fx_today();
	foreach ( $new as $i => $p ) {
		$n++;
		$day       = max( min( $today, $p['due'] ), s2s_fx_back( $p['due'], $days ) ); // Dated when it would normally go out, not months early.
		if ( $p['id'] ) { $day = min( $have[ $p['id'] ]->day, $p['due'] ); if ( $have[ $p['id'] ]->due !== $p['due'] ) { $day = max( min( $today, $p['due'] ), s2s_fx_back( $p['due'], $days ) ); } }
		$new[ $i ] = array( 'id' => $p['id'], 'part' => $n, 'inv' => array( 'day' => $day, 'due' => $p['due'], 'items' => array( array( 'd' => $what . ', payment ' . $n . ' of ' . $of, 'q' => '1', 'p' => $p['amount'] ) ) ) + array_intersect_key( $in, array_flip( array( 'client_id', 'bill_name', 'bill_email', 'bill_address', 'currency', 'tax_name', 'notes' ) ) ) );
		$ok        = s2s_invoice_put( 0, $new[ $i ]['inv'], array(), true ); // Every payment is checked before any is saved.
		if ( ! is_array( $ok ) ) { return $ok; }
	}
	$keep = array();
	foreach ( $new as $p ) {
		$r = s2s_invoice_put( $p['id'], $p['inv'], array( 'plan' => $plan, 'part' => $p['part'], 'parts' => $of ) );
		if ( ! is_array( $r ) ) { return $r; }
		$keep[] = (int) $r['id'];
		if ( ! $plan ) { $plan = (int) $r['id']; $wpdb->update( $t, array( 'plan' => $plan ), array( 'id' => $plan ) ); }
	}
	foreach ( $have as $id => $r ) {
		if ( isset( $paid[ $id ] ) ) { $wpdb->update( $t, array( 'parts' => $of ), array( 'id' => $id ) ); continue; }
		if ( ! in_array( $id, $keep, true ) && $wpdb->update( $t, array( 'status' => 'Cancelled', 'updated_at' => s2s_now() ), array( 'id' => $id, 'status' => 'Unpaid' ) ) ) { s2s_invoice_history( $r, 'Cancelled', 'Taken out of the payment plan.' ); }
	}
	return array( 'id' => $plan );
}
