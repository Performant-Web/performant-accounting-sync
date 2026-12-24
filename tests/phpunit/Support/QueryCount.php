<?php
/**
 * Counts the queries that are ours, the per-caller count SPEC §10 uses.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Support;

/**
 * A query is ours when the innermost frame that is either ours or WooCommerce's is ours. WooCommerce's
 * own load of an order (wc_get_order and its data stores) is therefore not counted, as SPEC §10 says.
 */
final class QueryCount {

	/**
	 * Starts recording: SAVEQUERIES on, the caches of WordPress warmed, the query log empty.
	 */
	public static function start(): void {
		global $wpdb;
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own switch.
		}
		wp_cache_flush();
		wp_load_alloptions(); // WordPress loads these before any of our code runs.
		wp_get_current_user(); // The signed-in user and their meta are loaded by WordPress before the route runs.
		get_userdata( get_current_user_id() ); // Multisite looks the user up again by ID.
		get_user_meta( get_current_user_id() );
		$wpdb->queries = array();
	}

	/**
	 * The queries of ours recorded since start().
	 *
	 * @return array<int, array{0:string,1:float,2:string}>
	 */
	public static function ours(): array {
		global $wpdb;
		return array_values(
			array_filter( (array) $wpdb->queries, array( self::class, 'is_ours' ) )
		);
	}

	/**
	 * Whether one recorded query is ours.
	 *
	 * @param mixed $query A row of $wpdb->queries: the SQL, the time and the caller summary.
	 */
	public static function is_ours( $query ): bool {
		// The summary runs outermost first, so the innermost frame that is ours or WooCommerce's is the last such one.
		foreach ( array_reverse( explode( ', ', (string) ( $query[2] ?? '' ) ) ) as $frame ) {
			if ( str_starts_with( $frame, 'Performant\\AccountingSync\\' ) ) {
				return true;
			}
			if ( str_starts_with( $frame, 'Automattic\\WooCommerce\\' ) || str_starts_with( $frame, 'WC_' ) || str_starts_with( $frame, 'wc_' ) ) {
				return false;
			}
		}
		return false;
	}
}
