<?php
/**
 * Re-evaluates order records after the owner saves the mapping or refreshes the lists (SPEC F4 Record lifecycle).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Jobs;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Eligibility;
use Performant\AccountingSync\Ledger;

/**
 * A job rather than the save request, so a store with thousands of `needs_mapping` records keeps the tab's
 * budget (§10, Must never 10). 200 records or 20 seconds a batch; the next batch 1 second later, by id.
 */
final class ReevaluateJob {

	public const HOOK  = 'perfacct_reevaluate';
	public const SIZE  = 200;
	private const SECS = 20;

	/**
	 * Re-evaluate the tenant's order records in the statuses, from the first. A run already going gets the
	 * statuses added and starts again from the first record.
	 *
	 * @param string   $tenant_id Xero tenant id.
	 * @param string[] $statuses  needs_mapping and/or needs_manual.
	 */
	public static function start( string $tenant_id, array $statuses ): void {
		$p = Runner::progress( 'reevaluate' );
		if ( ( $p['tenant'] ?? '' ) === $tenant_id ) {
			$statuses = array_merge( (array) ( $p['statuses'] ?? array() ), $statuses );
		}
		Runner::set_progress(
			'reevaluate',
			array(
				'tenant'   => $tenant_id,
				'statuses' => array_values( array_unique( array_map( 'strval', $statuses ) ) ),
				'after'    => 0,
			)
		);
		Runner::schedule( self::HOOK, 1 );
	}

	/**
	 * The perfacct_reevaluate action.
	 */
	public static function run(): void {
		self::batch();
	}

	/**
	 * One batch.
	 *
	 * @return int Records read.
	 */
	public static function batch(): int {
		$p = Runner::progress( 'reevaluate' );
		if ( empty( $p['tenant'] ) ) {
			return 0;
		}
		$started = Clock::now();
		$rows    = Ledger::orders_in( (string) $p['tenant'], (array) $p['statuses'], (int) $p['after'], self::SIZE );
		$read    = 0;
		$waiting = false;
		foreach ( $rows as $row ) {
			$waiting    = self::one( $row ) || $waiting;
			$p['after'] = (int) $row['id'];
			++$read;
			if ( Runner::out_of_time( $started, self::SECS ) ) {
				break;
			}
		}
		if ( $waiting ) {
			SyncJob::kick();
		}
		if ( self::SIZE > count( $rows ) && count( $rows ) === $read ) {
			Runner::set_progress( 'reevaluate', null );
			return $read;
		}
		Runner::set_progress( 'reevaluate', $p );
		Runner::schedule( self::HOOK, 1 );
		return $read;
	}

	/**
	 * Store the record's answer with one compare-and-set; a lost write drops the result.
	 *
	 * @param array<string, mixed> $row Order record.
	 * @return bool Whether the record is now `waiting`.
	 */
	private static function one( array $row ): bool {
		$answer = Eligibility::order( (int) $row['order_id'] );
		if ( $answer['status'] === $row['status'] && $answer['reason'] === $row['reason'] ) {
			return false;
		}
		$won = Ledger::write( (int) $row['id'], (int) $row['version'], SyncAnswer::eligibility_changes( $answer ) );
		return $won && 'waiting' === $answer['status'];
	}
}
