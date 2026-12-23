<?php
/**
 * Steps 1 and 2 of F4: recovery of `sending` records and lookup first.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Jobs;

use Performant\AccountingSync\Builder\Money;
use Performant\AccountingSync\Contacts;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Eligibility;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Xero\Client;
use Performant\AccountingSync\Xero\Lookup;

/**
 * Part of the Jobs component (SPEC §9).
 *
 * @internal
 */
final class SyncRecovery {

	private const RECOVER_AT = 600;

	/**
	 * Step 1: each `sending` record older than 10 minutes is looked up by its exact reference.
	 *
	 * @param Client $client  Client.
	 * @param string $tenant  Organisation id.
	 * @param int    $limit   Most calls.
	 * @param int    $started Batch start.
	 * @param int    $calls   Calls made so far (updated).
	 * @param int    $last    Time of the last call (updated).
	 * @return string|null Why the batch must stop, or null.
	 */
	public static function recover( Client $client, string $tenant, int $limit, int $started, int &$calls, int &$last ): ?string {
		foreach ( Ledger::stale_sending( $tenant, Clock::now() - self::RECOVER_AT, $limit ) as $row ) {
			if ( $calls >= $limit || Runner::out_of_time( $started, SyncJob::SECS ) ) {
				break;
			}
			if ( SyncPause::day_spent() ) {
				return 'day_limit';
			}
			$found   = self::look( $client, 'exact', $row, $calls, $last );
			$stopped = self::recovered( $client, $tenant, $found, $row, $calls, $last );
			if ( null !== $stopped ) {
				return $stopped;
			}
		}
		return null;
	}

	/**
	 * What a recovery lookup's answer does to a `sending` record.
	 *
	 * @param Client               $client Client.
	 * @param string               $tenant Organisation id.
	 * @param array<string, mixed> $found  The lookup.
	 * @param array<string, mixed> $row    The record.
	 * @param int                  $calls  Calls made so far (updated).
	 * @param int                  $last   Time of the last call (updated).
	 * @return string|null Why the batch must stop, or null.
	 */
	private static function recovered( Client $client, string $tenant, array $found, array $row, int &$calls, int &$last ): ?string {
		$version = (int) $row['version'];
		switch ( $found['kind'] ) {
			case 'match':
				SyncAnswer::store_entry( $row, $version, $found['entry'], 'created' );
				return null;
			case 'none':
				return self::send_again( $client, $tenant, $row, $calls, $last );
			case 'unauthorized':
			case 'forbidden':
			case 'rate_limited':
				return SyncAnswer::halt( $found );
			default:
				SyncAnswer::needs_check( $row, $version, $found );
				return null;
		}
	}

	/**
	 * Recovery found nothing: if the record is still waiting, send it again with the same attempt and key.
	 *
	 * @param Client               $client Client.
	 * @param string               $tenant Organisation id.
	 * @param array<string, mixed> $row    The `sending` record.
	 * @param int                  $calls  Calls made so far (updated).
	 * @param int                  $last   Time of the last call (updated).
	 * @return string|null Why the batch must stop, or null.
	 */
	private static function send_again( Client $client, string $tenant, array $row, int &$calls, int &$last ): ?string {
		$id      = (int) $row['id'];
		$version = (int) $row['version'];
		$order   = wc_get_order( (int) $row['order_id'] );
		$answer  = Eligibility::order( (int) $row['order_id'] );
		if ( 'waiting' !== $answer['status'] || ! $order instanceof \WC_Order ) {
			Ledger::write( $id, $version, SyncAnswer::eligibility_changes( $answer ) );
			return null;
		}
		if ( ! Ledger::write( $id, $version, array( 'sent_at' => Clock::mysql() ) ) ) {
			return null;
		}
		return SyncJob::post( $client, $tenant, $order, $row, $version + 1, (string) $row['xero_contact_id'], $calls, $last );
	}

	/**
	 * Step 2: a record to look up first is looked up by reference, then by label, before its contact step.
	 *
	 * @param Client               $client Client.
	 * @param array<string, mixed> $row    The waiting record.
	 * @param \WC_Order            $order  The order.
	 * @param int                  $calls  Calls made so far (updated).
	 * @param int                  $last   Time of the last call (updated).
	 * @return array{go:bool,stop:?string,row:array<string,mixed>}
	 */
	public static function lookup_first( Client $client, array $row, \WC_Order $order, int &$calls, int &$last ): array {
		$go = array(
			'go'   => true,
			'stop' => null,
			'row'  => $row,
		);
		if ( ! self::needs_lookup( $row, $order ) ) {
			return $go;
		}
		$found = self::look( $client, 'exact', $row, $calls, $last );
		if ( 'none' === $found['kind'] ) {
			$found = self::look( $client, 'by_label', $row, $calls, $last );
		}
		$version = (int) $row['version'];
		$stop    = null;
		switch ( $found['kind'] ) {
			case 'none':
				$changes = array(
					'lookup_first'  => 0,
					'label_checked' => 1,
					'lookup_fails'  => 0,
				);
				if ( Ledger::write( (int) $row['id'], $version, $changes ) ) {
					$go['row'] = array_merge( $row, $changes, array( 'version' => $version + 1 ) );
					return $go;
				}
				break;
			case 'match':
				SyncAnswer::store_entry( $row, $version, $found['entry'], 'found_existing' );
				break;
			case 'unauthorized':
			case 'forbidden':
			case 'rate_limited':
				$stop = SyncAnswer::halt( $found );
				break;
			case 'no_answer':
				SyncAnswer::lookup_unanswered( $row, $version );
				break;
			default:
				SyncAnswer::needs_check( $row, $version, $found );
		}
		$go['go']   = false;
		$go['stop'] = $stop;
		return $go;
	}

	/**
	 * Does the record have to be looked up before its first send?
	 *
	 * @param array<string, mixed> $row   The record.
	 * @param \WC_Order            $order The order.
	 */
	private static function needs_lookup( array $row, \WC_Order $order ): bool {
		if ( 1 === (int) $row['lookup_first'] ) {
			return true;
		}
		$installed = (string) get_option( 'perfacct_installed_at', '' );
		$created   = $order->get_date_created();
		return 1 === (int) $row['attempt'] && 0 === (int) $row['label_checked'] && '' !== $installed && null !== $created
			&& $created->getTimestamp() < SyncJob::time_of( $installed );
	}

	/**
	 * One counted, paced lookup.
	 *
	 * @param Client               $client Client.
	 * @param string               $how    exact or by_label.
	 * @param array<string, mixed> $row    The record.
	 * @param int                  $calls  Calls made so far (updated).
	 * @param int                  $last   Time of the last call (updated).
	 * @return array<string, mixed>
	 */
	private static function look( Client $client, string $how, array $row, int &$calls, int &$last ): array {
		SyncJob::pace( $last );
		++$calls;
		return 'exact' === $how ? Lookup::exact( $client, $row ) : Lookup::by_label( $client, $row );
	}
}
