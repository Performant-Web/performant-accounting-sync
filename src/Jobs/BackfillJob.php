<?php
/**
 * Finds past orders and refunds that have no record yet (SPEC F4 Past orders and refunds).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Jobs;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Core\Lock;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Watcher;

/**
 * Reads orders, then refunds, in the backfill window, 200 documents or 20 seconds at a time.
 * Each document goes through the Watcher's own code. Makes no call to Xero.
 */
final class BackfillJob {

	public const HOOK  = 'perfacct_backfill';
	public const SIZE  = 200;
	private const SECS = 20;

	/**
	 * Start a run. False when one is running, recording is not active, or the run could not be scheduled.
	 */
	public static function start(): bool {
		$p = Runner::progress( 'backfill' );
		if ( 'running' === ( $p['status'] ?? '' ) && ( Lock::held( 'backfill' ) || Runner::pending( self::HOOK ) ) ) {
			return false;
		}
		if ( null === Watcher::recording_tenant() ) {
			return false;
		}
		Runner::set_progress(
			'backfill',
			array(
				'status'     => 'running',
				'phase'      => 'orders',
				'done'       => 0,
				'found'      => 0,
				'total'      => self::count( 'orders' ),
				'last_id'    => 0,
				'phase_done' => 0,
				'started_at' => Clock::mysql(),
			)
		);
		Runner::schedule( self::HOOK, 0 );
		if ( ! Runner::pending( self::HOOK ) ) {
			self::fail( Runner::progress( 'backfill' ), 'The run could not be scheduled.' );
			return false;
		}
		return true;
	}

	/**
	 * One batch (the perfacct_backfill action).
	 */
	public static function batch(): void {
		$p = Runner::progress( 'backfill' );
		if ( 'running' !== ( $p['status'] ?? '' ) || ! Lock::acquire( 'backfill', 60 ) ) {
			return;
		}
		try {
			self::run_batch( $p );
		} catch ( \Throwable $e ) {
			self::fail( $p, $e->getMessage() );
		} finally {
			Lock::release( 'backfill' );
		}
	}

	/**
	 * Read one page of the current phase and hand each document to the Watcher.
	 *
	 * @param array<string, mixed> $p Progress; kept as of the last document handled, so a failure reports what was inserted.
	 */
	private static function run_batch( array &$p ): void {
		$tenant = Watcher::recording_tenant();
		if ( null === $tenant ) {
			$p['status'] = 'stopped';
			Runner::set_progress( 'backfill', $p );
			return;
		}
		$started = Clock::now();
		$docs    = self::page( (string) $p['phase'], (int) $p['phase_done'] );
		$read    = 0;
		foreach ( $docs as $doc ) {
			$p['found']  += self::handle( $tenant, $doc );
			$p['last_id'] = $doc->get_id();
			++$p['done'];
			++$p['phase_done'];
			++$read;
			if ( Runner::out_of_time( $started, self::SECS ) ) {
				break;
			}
		}
		if ( count( $docs ) === $read && self::SIZE > $read ) {
			$p = self::next_phase( $p );
		}
		if ( 'running' !== $p['status'] ) {
			Runner::set_progress( 'backfill', $p );
			return;
		}
		Runner::set_progress( 'backfill', $p );
		Runner::schedule( self::HOOK, 0 );
		if ( ! Runner::pending( self::HOOK ) ) {
			self::fail( $p, 'The next batch could not be scheduled.' );
		}
	}

	/**
	 * After orders come refunds; after refunds the run is done.
	 *
	 * @param array<string, mixed> $p Progress.
	 * @return array<string, mixed>
	 */
	private static function next_phase( array $p ): array {
		if ( 'orders' === $p['phase'] ) {
			$p['phase']      = 'refunds';
			$p['phase_done'] = 0;
			$p['last_id']    = 0;
			$p['total']      = (int) $p['total'] + self::count( 'refunds' );
			return $p;
		}
		$p['status'] = 'done';
		return $p;
	}

	/**
	 * Hand one document to the Watcher; the number of records it inserted.
	 *
	 * @param string             $tenant Tenant id.
	 * @param \WC_Abstract_Order $doc    Order or refund.
	 */
	private static function handle( string $tenant, \WC_Abstract_Order $doc ): int {
		if ( $doc instanceof \WC_Order_Refund ) {
			return Watcher::catch_up_refund( $tenant, $doc );
		}
		return $doc instanceof \WC_Order && Watcher::catch_up_order( $tenant, $doc ) ? 1 : 0;
	}

	/**
	 * One page of documents of a phase.
	 *
	 * @param string $phase  orders|refunds.
	 * @param int    $offset Documents of the phase already read.
	 * @return array<int, \WC_Abstract_Order>
	 */
	private static function page( string $phase, int $offset ): array {
		$args = array(
			'limit'  => self::SIZE,
			'offset' => $offset,
		);
		return array_values( array_filter( (array) wc_get_orders( self::query( $phase, $args ) ), fn( $d ) => $d instanceof \WC_Abstract_Order ) );
	}

	/**
	 * The documents of a phase in the window.
	 *
	 * @param string $phase orders|refunds.
	 */
	private static function count( string $phase ): int {
		$found = wc_get_orders(
			self::query(
				$phase,
				array(
					'paginate' => true,
					'limit'    => 1,
					'return'   => 'ids',
				)
			)
		);
		return (int) ( is_object( $found ) ? $found->total : 0 );
	}

	/**
	 * The query of a phase: orders as the scan reads them; refunds created in the window, by ID.
	 *
	 * @param string               $phase orders|refunds.
	 * @param array<string, mixed> $extra Paging arguments.
	 * @return array<string, mixed>
	 */
	private static function query( string $phase, array $extra ): array {
		if ( 'orders' === $phase ) {
			return ScanJob::query( $extra );
		}
		$window = Settings::backfill_window();
		return array_merge(
			array(
				'type'         => 'shop_order_refund',
				'date_created' => strtotime( $window['from'] . ' UTC' ) . '...' . strtotime( $window['to'] . ' UTC' ),
				'orderby'      => 'ID',
				'order'        => 'ASC',
			),
			$extra
		);
	}

	/**
	 * A run ends failed and is logged; it never sits in running with nothing to run it.
	 *
	 * @param array<string, mixed> $p       Progress.
	 * @param string               $message What went wrong.
	 */
	private static function fail( array $p, string $message ): void {
		Events::failure( 'backfill', $message );
		$p['status'] = 'failed';
		Runner::set_progress( 'backfill', $p );
	}
}
