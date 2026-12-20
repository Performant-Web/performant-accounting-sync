<?php
/**
 * A named lock (the lock part of CORE C5).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Core;

/**
 * One option row per lock, holding its expiry. add_option() is atomic on the unique option_name;
 * an expired row is taken over by one conditional UPDATE, so two processes cannot both win.
 */
final class Lock {

	/**
	 * Take the lock.
	 *
	 * @param string $name Lock name, e.g. token or sync.
	 * @param int    $ttl  Seconds it lives.
	 */
	public static function acquire( string $name, int $ttl ): bool {
		global $wpdb;
		$key    = self::key( $name );
		$expiry = (string) ( Clock::now() + $ttl );

		self::flush( $key );
		if ( add_option( $key, $expiry, '', false ) ) {
			return true;
		}

		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock must see the database, not a cache.
		if ( null === $current || (int) $current > Clock::now() ) {
			return false;
		}

		$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $expiry, $key, $current ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic takeover.
		self::flush( $key );
		return 1 === $taken;
	}

	/**
	 * Release the lock.
	 *
	 * @param string $name Lock name.
	 */
	public static function release( string $name ): void {
		delete_option( self::key( $name ) );
		self::flush( self::key( $name ) );
	}

	/**
	 * Whether the lock is held and not expired.
	 *
	 * @param string $name Lock name.
	 */
	public static function held( string $name ): bool {
		global $wpdb;
		$key = self::key( $name );
		self::flush( $key );
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock must see the database, not a cache.
		return null !== $current && (int) $current > Clock::now();
	}

	/**
	 * The option name.
	 *
	 * @param string $name Lock name.
	 */
	private static function key( string $name ): string {
		return 'perfacct_lock_' . $name;
	}

	/**
	 * Clear the option's cache entries so a second process sees the database value.
	 *
	 * @param string $key Option name.
	 */
	private static function flush( string $key ): void {
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}
}
