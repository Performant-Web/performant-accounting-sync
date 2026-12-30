<?php
/**
 * The large-data fixture of SPEC §12: 99,000 ledger records and 1,000 completed orders.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Lifecycle;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Fixture data goes straight into our own table.

/**
 * Fills the ledger with multi-row INSERTs: it is fixture data, not a path under test.
 */
final class LargeLedger {

	public const RECORDS = 99000;
	public const ORDERS  = 1000;
	public const DAYS    = 400;
	private const BATCH  = 1000;

	/**
	 * Where the seed's order ids start, far above any real order's id.
	 */
	public const FIRST_ID = 10000000;

	/**
	 * Status by position in each hundred: 90 created, 3 waiting, 2 failed, 2 skipped, 2 needs_check, 1 handled.
	 *
	 * @param int $i The record's number.
	 */
	public static function status( int $i ): string {
		$k = $i % 100;
		if ( $k < 90 ) {
			return 'created';
		}
		if ( $k < 93 ) {
			return 'waiting';
		}
		if ( $k < 95 ) {
			return 'failed';
		}
		if ( $k < 97 ) {
			return 'skipped';
		}
		return $k < 99 ? 'needs_check' : 'handled';
	}

	/**
	 * Insert the records for one tenant, newest first by number, spread over the last 400 days.
	 *
	 * @param string $tenant_id Xero tenant id.
	 */
	public static function seed_records( string $tenant_id ): void {
		global $wpdb;
		$now  = Clock::now();
		$step = intdiv( self::DAYS * 86400, self::RECORDS );
		for ( $from = 0; $from < self::RECORDS; $from += self::BATCH ) {
			$rows = array();
			for ( $i = $from; $i < $from + self::BATCH; $i++ ) {
				$rows[] = $wpdb->prepare(
					"(%s,'order',%d,%d,%s,%s,'10.0000','CAD',%s,%s,%s,%s)",
					$tenant_id,
					self::FIRST_ID + $i,
					self::FIRST_ID + $i,
					(string) ( self::FIRST_ID + $i ),
					gmdate( 'Y-m-d H:i:s', $now - $i * $step ),
					'perfacct-seed-' . $i,
					self::status( $i ),
					gmdate( 'Y-m-d H:i:s', $now ),
					gmdate( 'Y-m-d H:i:s', $now )
				);
			}
			$wpdb->query( 'INSERT INTO `' . Lifecycle::records_table() . '` (tenant_id,doc_type,doc_id,order_id,doc_number,doc_date,wc_total,currency,reference,status,created_at,updated_at) VALUES ' . implode( ',', $rows ) );
		}
	}

	/**
	 * Create the completed orders with multi-row INSERTs into whichever storage WooCommerce uses.
	 *
	 * @return int[] Their ids.
	 */
	public static function seed_orders(): array {
		global $wpdb;
		$now   = gmdate( 'Y-m-d H:i:s', Clock::now() );
		$hpos  = self::hpos();
		$table = $hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts;
		$rows  = array();
		for ( $i = 0; $i < self::ORDERS; $i++ ) {
			$rows[] = $hpos
				? $wpdb->prepare( "('wc-completed','shop_order','CAD','10.0000',%s,%s)", $now, $now )
				: $wpdb->prepare( "(1,'wc-completed','shop_order',%s,%s,%s,%s,'','','','','','','')", $now, $now, $now, $now );
		}
		$columns = $hpos
			? '(status,type,currency,total_amount,date_created_gmt,date_updated_gmt)'
			: '(post_author,post_status,post_type,post_date,post_date_gmt,post_modified,post_modified_gmt,post_title,post_excerpt,post_content,to_ping,pinged,post_content_filtered,post_name)';
		$wpdb->query( "INSERT INTO `{$table}` {$columns} VALUES " . implode( ',', $rows ) );
		$first = (int) $wpdb->insert_id;
		return range( $first, $first + self::ORDERS - 1 );
	}

	/**
	 * Delete the orders.
	 *
	 * @param int[] $ids Order ids.
	 */
	public static function drop_orders( array $ids ): void {
		global $wpdb;
		if ( ! $ids ) {
			return;
		}
		$list = implode( ',', array_map( 'intval', $ids ) );
		if ( self::hpos() ) {
			$wpdb->query( "DELETE FROM `{$wpdb->prefix}wc_orders` WHERE id IN ({$list})" );
		} else {
			$wpdb->query( "DELETE FROM `{$wpdb->posts}` WHERE ID IN ({$list})" );
		}
	}

	/**
	 * Whether orders live in WooCommerce's own tables.
	 */
	private static function hpos(): bool {
		return \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}
}
