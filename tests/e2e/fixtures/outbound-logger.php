<?php
/**
 * Test-only outbound request logger (QUALITY §3 `no-outbound.spec`, the pilot plugins).
 * tests/ never ships (.distignore).
 *
 * tests/e2e/org/no-outbound.spec.ts copies this file into the tests site's wp-content/mu-plugins
 * and removes it, and its log, afterwards. It doesn't change any request: it only notes, on
 * `pre_http_request`, each request's URL, whether it is a loopback to the site itself, and every
 * PHP file on the call stack (relative to wp-content), so the spec can tell our requests from
 * core's and other plugins'. One JSON object per line in wp-content/perfacct-outbound.jsonl.
 *
 * @package Performant\AccountingSync
 */

add_filter(
	'pre_http_request',
	static function ( $preempt, $args, $url ) {
		$host     = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		$own      = array( (string) wp_parse_url( home_url(), PHP_URL_HOST ), (string) wp_parse_url( site_url(), PHP_URL_HOST ) );
		$callers  = array();
		$content  = wp_normalize_path( WP_CONTENT_DIR ) . '/';
		$includes = wp_normalize_path( ABSPATH );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- naming the caller is this logger's job.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$file = wp_normalize_path( (string) ( $frame['file'] ?? '' ) );
			if ( '' === $file || __FILE__ === $frame['file'] ) {
				continue;
			}
			$callers[] = str_starts_with( $file, $content ) ? substr( $file, strlen( $content ) ) : str_replace( $includes, '', $file );
		}
		$line = array(
			'url'      => (string) $url,
			'loopback' => in_array( $host, $own, true ),
			'callers'  => array_values( array_unique( $callers ) ),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test-only log.
		file_put_contents( WP_CONTENT_DIR . '/perfacct-outbound.jsonl', wp_json_encode( $line ) . "\n", FILE_APPEND | LOCK_EX );
		return $preempt;
	},
	PHP_INT_MAX,
	3
);
