<?php
/**
 * Test-only performance harness (QUALITY §5, the pilot plugins). tests/ never ships (.distignore).
 *
 * tests/e2e/org/frontend-zero.spec.ts copies this file into the tests site's wp-content/mu-plugins
 * and removes it afterwards. It measures only requests that carry the `X-Perfacct-Perf` header, so
 * the browser's other page loads and WP-CLI calls in between leave no trace.
 *
 * For each measured request it adds one sample to wp-content/perfacct-perf.json, an object keyed by
 * the request URI: { "<uri>": [ { queries, query_ms, memory, total_ms }, … ] }. The sample is taken
 * after every shutdown callback (the plugin's INSERT included), so the plugin's whole cost counts.
 *
 * @package Performant\AccountingSync
 */

if ( empty( $_SERVER['HTTP_X_PERFACCT_PERF'] ) || defined( 'WP_CLI' ) ) {
	return;
}

// wpdb checks SAVEQUERIES on each query, so query times are recorded from here on; the count
// ($wpdb->num_queries) covers every query of the request.
if ( ! defined( 'SAVEQUERIES' ) ) {
	define( 'SAVEQUERIES', true );
}

add_action(
	'shutdown',
	static function () {
		// Registered now, it runs after WordPress's own shutdown hook has finished.
		register_shutdown_function( 'perfacct_perf_record' );
	},
	PHP_INT_MAX
);

/**
 * Add this request's sample to the JSON log.
 */
function perfacct_perf_record(): void {
	global $wpdb;
	$query_seconds = 0.0;
	foreach ( (array) $wpdb->queries as $query ) {
		$query_seconds += (float) ( $query[1] ?? 0 );
	}
	$start  = (float) ( $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime( true ) );
	$sample = array(
		'queries'  => (int) $wpdb->num_queries,
		'query_ms' => round( $query_seconds * 1000, 3 ),
		'memory'   => memory_get_peak_usage(),
		'total_ms' => round( ( microtime( true ) - $start ) * 1000, 3 ),
	);
	$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

	// phpcs:disable WordPress.WP.AlternativeFunctions -- a test-only log, written after WordPress has shut down.
	$handle = fopen( WP_CONTENT_DIR . '/perfacct-perf.json', 'c+' );
	if ( false === $handle ) {
		return;
	}
	flock( $handle, LOCK_EX );
	$log = json_decode( (string) stream_get_contents( $handle ), true );
	$log = is_array( $log ) ? $log : array();

	$log[ $uri ][] = $sample;
	ftruncate( $handle, 0 );
	rewind( $handle );
	fwrite( $handle, (string) wp_json_encode( $log ) );
	flock( $handle, LOCK_UN );
	fclose( $handle );
	// phpcs:enable
}
