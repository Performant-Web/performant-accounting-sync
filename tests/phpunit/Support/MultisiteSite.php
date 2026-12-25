<?php
/**
 * Helpers for tests that work on several sites of a network.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Support;

use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Xero\OAuth;
use Performant\AccountingSync\Tests\XeroLab;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests inspect our own tables.

/**
 * Switch to a site, connect it, list what of ours is left on it.
 */
trait MultisiteSite {

	private function exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Run a callback on a site.
	 *
	 * @param int      $id Site id.
	 * @param callable $callback Callback.
	 * @return mixed
	 */
	private function on( int $id, callable $callback ) {
		switch_to_blog( $id );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	private function connect_here(): void {
		OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
		OAuth::authorize_url( 1 );
		OAuth::callback( array( 'state' => (string) get_transient( 'perfacct_oauth_1' ) ), 1 );
	}

	private function our_leftovers_here(): array {
		global $wpdb;
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfacct' ) . '%' ) );
		$names  = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%perfacct%'" );
		return array_merge( $tables, array_values( array_filter( $names, static fn( $n ) => false === strpos( $n, 'cron' ) ) ) );
	}

	private function log_line(): array {
		return array(
			'ts'      => time(),
			'time'    => gmdate( 'Y-m-d H:i:s' ),
			'type'    => 'kept',
			'level'   => 'info',
			'message' => '',
			'context' => array(),
		);
	}
}
