<?php
/** New versions come from one GitHub repository that the owner names. Nothing installs until the owner clicks Update. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function s2s_repo_url( $file ) {
	$repo = (string) get_option( 's2s_repo' );
	return preg_match( '#^[A-Za-z0-9][A-Za-z0-9-]*/[A-Za-z0-9._-]+$#', $repo ) ? 'https://raw.githubusercontent.com/' . $repo . '/main/' . $file : '';
}
/** What the repository offers, or a WP_Error. */
function s2s_latest() {
	$url = s2s_repo_url( 'update.json' );
	if ( ! $url ) { return new WP_Error( 's2s_repo', 'No repository is set.' ); }
	$r = wp_remote_get( $url, array( 'timeout' => 10, 'redirection' => 0 ) );
	$j = is_wp_error( $r ) || 200 !== wp_remote_retrieve_response_code( $r ) ? null : json_decode( wp_remote_retrieve_body( $r ), true );
	if ( ! is_array( $j ) || ! preg_match( '/^\d+\.\d+\.\d+$/', (string) ( $j['version'] ?? '' ) ) || ! preg_match( '/^[a-f0-9]{64}$/', (string) ( $j['sha256'] ?? '' ) ) ) {
		return new WP_Error( 's2s_repo', 'No dashboard updates were found in that repository.' );
	}
	return $j;
}
add_filter( 'update_plugins_raw.githubusercontent.com', function ( $update, $data, $file ) {
	if ( plugin_basename( S2S_OPS_FILE ) !== $file ) { return $update; }
	$j = s2s_latest();
	if ( is_wp_error( $j ) ) { return $update; }
	return array( 'id' => 's2s-operations', 'slug' => 's2s-operations', 'version' => $j['version'], 'url' => 'https://github.com/' . get_option( 's2s_repo' ), 'package' => s2s_repo_url( 's2s-operations.zip' ), 'requires_php' => '7.4' );
}, 10, 3 );
/* The file must match the fingerprint published with it. */
add_filter( 'upgrader_pre_download', function ( $reply, $package ) {
	if ( ! $package || s2s_repo_url( 's2s-operations.zip' ) !== $package ) { return $reply; }
	$j = s2s_latest();
	if ( is_wp_error( $j ) ) { return $j; }
	require_once ABSPATH . 'wp-admin/includes/file.php';
	$f = download_url( $package );
	if ( is_wp_error( $f ) ) { return $f; }
	if ( ! hash_equals( $j['sha256'], hash_file( 'sha256', $f ) ) ) { wp_delete_file( $f ); return new WP_Error( 's2s_hash', 'The update file did not match its fingerprint, so nothing was changed. Try again in a few minutes.' ); }
	return $f;
}, 10, 2 );
add_filter( 'auto_update_plugin', function ( $on, $item ) { return isset( $item->plugin ) && plugin_basename( S2S_OPS_FILE ) === $item->plugin ? false : $on; }, 99, 2 );

function s2s_api_repo( $q ) {
	$v = s2s_line( $q->get_json_params()['repo'] ?? '', 200 );
	$v = trim( preg_replace( '#^https://github\.com/|\.git$#', '', $v ), '/' );
	if ( '' !== $v && ! preg_match( '#^[A-Za-z0-9][A-Za-z0-9-]*/[A-Za-z0-9._-]+$#', $v ) ) { return s2s_err( 'Paste the repository link, like https://github.com/name/repository' ); }
	$old = get_option( 's2s_repo' );
	update_option( 's2s_repo', $v );
	if ( '' !== $v ) {
		$j = s2s_latest();
		if ( is_wp_error( $j ) ) { update_option( 's2s_repo', $old ); return s2s_err( $j->get_error_message() ); }
	}
	delete_site_transient( 'update_plugins' );
	s2s_audit( '' === $v ? 'Turned off dashboard updates' : 'Set dashboard updates to come from ' . $v );
	return array( 'latest' => $j['version'] ?? '' );
}
