<?php
/** Exchange rates. Bank of Canada first, because the CRA accepts it. Frankfurter for the rest, such as naira. Neither needs a key, and nothing about S2S is sent to them. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const S2S_CUR = array( 'CAD', 'USD', 'NGN', 'GBP', 'EUR', 'AUD', 'AED', 'BRL', 'BWP', 'CHF', 'CNY', 'CZK', 'DKK', 'EGP', 'ETB', 'GHS', 'HKD', 'HUF', 'IDR', 'ILS', 'INR', 'JMD', 'JPY', 'KES', 'KRW', 'KWD', 'MAD', 'MUR', 'MXN', 'MYR', 'NAD', 'NOK', 'NZD', 'PHP', 'PKR', 'PLN', 'QAR', 'RON', 'RWF', 'SAR', 'SEK', 'SGD', 'THB', 'TRY', 'TTD', 'TWD', 'TZS', 'UAH', 'UGX', 'VND', 'XAF', 'XOF', 'ZAR', 'ZMW' );
const S2S_BOC = array( 'AUD', 'BRL', 'CHF', 'CNY', 'EUR', 'GBP', 'HKD', 'INR', 'JPY', 'KRW', 'MXN', 'MYR', 'NOK', 'NZD', 'PLN', 'SEK', 'SGD', 'THB', 'TRY', 'TWD', 'USD', 'ZAR' );

add_action( 'rest_api_init', function () {
	register_rest_route( 's2s/v1', '/fx', array( 'methods' => 'GET', 'callback' => 's2s_api_fx', 'permission_callback' => function () { return s2s_sees_money( get_current_user_id() ); } ) );
} );

function s2s_fx_json( $url ) {
	$r = wp_safe_remote_get( $url, array( 'timeout' => 8, 'limit_response_size' => 400000, 'headers' => array( 'Accept' => 'application/json' ) ) );
	$j = is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ? null : json_decode( wp_remote_retrieve_body( $r ), true );
	return is_array( $j ) ? $j : array();
}
function s2s_fx_today() { return ( new DateTime( 'now', new DateTimeZone( 'America/Edmonton' ) ) )->format( 'Y-m-d' ); }
function s2s_fx_back( $day, $n ) { return gmdate( 'Y-m-d', strtotime( $day . ' 00:00 UTC -' . $n . ' days' ) ); }
function s2s_fx_row( $rate, $day, $by ) {
	$rate = round( (float) $rate, 8 );
	return $rate > 0 && $rate <= 1000 && preg_match( '/^\d{4}-\d\d-\d\d$/', (string) $day ) ? array( 'rate' => $rate, 'day' => $day, 'by' => $by ) : null;
}
/** Newest published Bank of Canada rate for each currency, up to the day. Weekends and holidays use the last business day. */
function s2s_fx_boc( $what, $day ) {
	$out = array();
	foreach ( (array) ( s2s_fx_json( 'https://www.bankofcanada.ca/valet/observations/' . $what . '/json?start_date=' . s2s_fx_back( $day, 10 ) . '&end_date=' . $day )['observations'] ?? array() ) as $o ) {
		foreach ( (array) $o as $k => $v ) {
			if ( ! preg_match( '/^FX([A-Z]{3})CAD$/', (string) $k, $m ) || ! in_array( $m[1], S2S_BOC, true ) || ( $o['d'] ?? '' ) > $day ) { continue; }
			$r = s2s_fx_row( $v['v'] ?? 0, $o['d'] ?? '', 'Bank of Canada' );
			if ( $r && ( ! isset( $out[ $m[1] ] ) || $out[ $m[1] ]['day'] < $r['day'] ) ) { $out[ $m[1] ] = $r; }
		}
	}
	return $out;
}
function s2s_fx_frank( $codes, $day = '' ) {
	$out = array();
	foreach ( s2s_fx_json( 'https://api.frankfurter.dev/v2/rates?base=CAD&quotes=' . implode( ',', $codes ) . ( $day ? '&date=' . $day : '' ) ) as $r ) {
		if ( ! is_array( $r ) || 'CAD' !== ( $r['base'] ?? '' ) || ! in_array( $r['quote'] ?? '', $codes, true ) || (float) ( $r['rate'] ?? 0 ) <= 0 ) { continue; }
		if ( $day && ( (string) $r['date'] > $day || (string) $r['date'] < s2s_fx_back( $day, 14 ) ) ) { continue; }
		$x = s2s_fx_row( 1 / (float) $r['rate'], $r['date'] ?? '', 'Frankfurter' );
		if ( $x ) { $out[ $r['quote'] ] = $x; }
	}
	return $out;
}
function s2s_fx_on( $cur, $day ) {
	$now = s2s_fx_today();
	$day = min( $day, $now );
	$key = 's2s_fx_' . $cur . '_' . $day;
	$hit = get_transient( $key );
	if ( is_array( $hit ) ) { return $hit; }
	$r = in_array( $cur, S2S_BOC, true ) ? ( s2s_fx_boc( 'FX' . $cur . 'CAD', $day )[ $cur ] ?? null ) : null;
	$r = $r ?: ( s2s_fx_frank( array( $cur ), $day )[ $cur ] ?? null );
	if ( $r ) { set_transient( $key, $r, $day >= s2s_fx_back( $now, 5 ) ? HOUR_IN_SECONDS : 60 * DAY_IN_SECONDS ); }
	return $r;
}
/** Latest rate for every currency, for the converter. If both sources are down, the last good set is used with its dates. */
function s2s_fx_all() {
	$hit = get_transient( 's2s_fx_now' );
	if ( is_array( $hit ) ) { return $hit; }
	$old = (array) get_option( 's2s_fx_last', array() );
	$new = array_merge( s2s_fx_frank( array_values( array_diff( S2S_CUR, array( 'CAD' ) ) ) ), s2s_fx_boc( 'group/FX_RATES_DAILY', s2s_fx_today() ) );
	$all = array_merge( $old, $new );
	if ( $new ) { update_option( 's2s_fx_last', $all, false ); }
	set_transient( 's2s_fx_now', $all, $new ? 4 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
	return $all;
}
function s2s_api_fx( $q ) {
	$cur = (string) $q->get_param( 'cur' );
	if ( '' === $cur ) { $all = s2s_fx_all(); return $all ? array( 'rates' => $all ) : s2s_err( 'Exchange rates are not loading right now. Try again in a few minutes.', 503 ); }
	$day = s2s_day( $q->get_param( 'day' ) );
	if ( 'CAD' === $cur || ! in_array( $cur, S2S_CUR, true ) || '' === $day ) { return s2s_err( 'Choose a currency and a date.' ); }
	return s2s_fx_on( $cur, $day ) ?: s2s_err( 'No rate found for that day. Type it yourself.', 404 );
}
