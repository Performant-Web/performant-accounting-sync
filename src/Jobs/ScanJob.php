<?php
/**
 * Finds the tax sets in the backfill window (SPEC F2).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Jobs;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Core\Lock;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;

/**
 * Reads orders 200 at a time (or for 20 seconds), counting orders per tax set; the list replaces the old one at the end.
 */
final class ScanJob {

	public const HOOK  = 'perfacct_scan';
	private const SIZE = 200;
	private const SECS = 20;

	/**
	 * Start a scan. False when one is already running.
	 */
	public static function start(): bool {
		$p = Runner::progress( 'scan' );
		if ( 'running' === ( $p['status'] ?? '' ) && ( Lock::held( 'scan' ) || Runner::pending( self::HOOK ) ) ) {
			return false;
		}
		$paging = array(
			'paginate' => true,
			'limit'    => 1,
			'return'   => 'ids',
		);
		$count  = wc_get_orders( self::query( $paging ) );
		Runner::set_progress(
			'scan',
			array(
				'status'     => 'running',
				'done'       => 0,
				'total'      => (int) ( is_object( $count ) ? $count->total : 0 ),
				'sets'       => array(),
				'started_at' => Clock::mysql(),
			)
		);
		Runner::schedule( self::HOOK, 0 );
		if ( ! Runner::pending( self::HOOK ) ) {
			self::fail_unscheduled( Runner::progress( 'scan' ) );
			return false;
		}
		return true;
	}

	/**
	 * A scan must never sit in running with nothing to run it: mark it failed and log it once.
	 *
	 * @param array<string, mixed> $p Progress.
	 */
	private static function fail_unscheduled( array $p ): void {
		Events::failure( 'scan', 'The scan could not be scheduled.' );
		$p['status'] = 'failed';
		Runner::set_progress( 'scan', $p );
	}

	/**
	 * One batch (the perfacct_scan action).
	 */
	public static function batch(): void {
		$p = Runner::progress( 'scan' );
		if ( 'running' !== ( $p['status'] ?? '' ) || ! Lock::acquire( 'scan', 60 ) ) {
			return;
		}
		try {
			self::run_batch( $p );
		} catch ( \Throwable $e ) {
			Events::failure( 'scan', $e->getMessage() );
			$p['status'] = 'failed';
			Runner::set_progress( 'scan', $p );
		} finally {
			Lock::release( 'scan' );
		}
	}

	/**
	 * Add the document's sets that the list does not have yet, with an order count of 1.
	 *
	 * @param \WC_Abstract_Order $doc Order or refund.
	 */
	public static function note_sets( \WC_Abstract_Order $doc ): void {
		$found = Mapping::document_sets( $doc );
		$sets  = $found['sets'];
		if ( $found['has_untaxed'] ) {
			$sets[] = '';
		}
		$list  = Settings::cache()['tax_sets'] ?? array();
		$list  = is_array( $list ) ? $list : array();
		$added = false;
		foreach ( $sets as $set ) {
			if ( ! isset( $list[ $set ] ) ) {
				$list[ $set ] = self::entry( $set, 1 );
				$added        = true;
			}
		}
		if ( $added ) {
			Settings::update_cache( array( 'tax_sets' => $list ) );
		}
	}

	/**
	 * Read one page of orders and count them.
	 *
	 * @param array<string, mixed> $p Progress.
	 */
	private static function run_batch( array $p ): void {
		$started = Clock::now();
		$page    = array(
			'limit'  => self::SIZE,
			'offset' => (int) $p['done'],
		);
		$orders  = wc_get_orders( self::query( $page ) );
		$sets    = (array) $p['sets'];
		$read    = 0;
		foreach ( (array) $orders as $order ) {
			foreach ( self::order_sets( $order ) as $set ) {
				$sets[ $set ] = (int) ( $sets[ $set ] ?? 0 ) + 1;
			}
			++$read;
			if ( Runner::out_of_time( $started, self::SECS ) ) {
				break;
			}
		}
		$p['sets']  = $sets;
		$p['done'] += $read;

		if ( count( (array) $orders ) === $read && self::SIZE > $read ) {
			self::finish( $p );
			return;
		}
		Runner::set_progress( 'scan', $p );
		Runner::schedule( self::HOOK, 0 );
		if ( ! Runner::pending( self::HOOK ) ) {
			self::fail_unscheduled( $p );
		}
	}

	/**
	 * Store the list and mark the scan done.
	 *
	 * @param array<string, mixed> $p Progress.
	 */
	private static function finish( array $p ): void {
		$list = array();
		foreach ( (array) $p['sets'] as $set => $orders ) {
			$list[ (string) $set ] = self::entry( (string) $set, (int) $orders );
		}
		uksort( $list, 'strnatcmp' );
		Settings::update_cache(
			array(
				'tax_sets'   => $list,
				'scanned_at' => Clock::mysql(),
			)
		);
		$p['status'] = 'done';
		$p['sets']   = array();
		Runner::set_progress( 'scan', $p );
	}

	/**
	 * The distinct sets of an order, '' meaning a line with no tax.
	 *
	 * @param \WC_Abstract_Order $order Order.
	 * @return string[]
	 */
	private static function order_sets( \WC_Abstract_Order $order ): array {
		$sets = array();
		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			$sets[ Mapping::tax_set( $item ) ] = true;
		}
		return array_map( 'strval', array_keys( $sets ) );
	}

	/**
	 * A stored list entry: the set's rates with names and percentages, and its order count.
	 *
	 * @param string $set    Tax set.
	 * @param int    $orders Order count.
	 * @return array{rates:array<int,array{id:int,name:string,percent:string}>,orders:int}
	 */
	private static function entry( string $set, int $orders ): array {
		$rates = array();
		foreach ( '' === $set ? array() : explode( '+', $set ) as $id ) {
			$rate    = \WC_Tax::_get_tax_rate( (int) $id );
			$rates[] = array(
				'id'      => (int) $id,
				'name'    => is_array( $rate ) ? (string) $rate['tax_rate_name'] : '#' . (int) $id,
				'percent' => is_array( $rate ) ? (string) $rate['tax_rate'] : '',
			);
		}
		return array(
			'rates'  => $rates,
			'orders' => $orders,
		);
	}

	/**
	 * The order query: trigger status (and completed for processing), in the backfill window, by ID.
	 *
	 * @param array<string, mixed> $extra Paging arguments.
	 * @return array<string, mixed>
	 */
	private static function query( array $extra ): array {
		$trigger  = (string) Settings::get()['trigger_status'];
		$statuses = 'processing' === $trigger ? array( 'processing', 'completed' ) : array( $trigger );
		$window   = Settings::backfill_window();
		$query    = array(
			'status'       => $statuses,
			'date_created' => strtotime( $window['from'] . ' UTC' ) . '...' . strtotime( $window['to'] . ' UTC' ),
			'orderby'      => 'ID',
			'order'        => 'ASC',
		);
		return array_merge( $query, $extra );
	}
}
