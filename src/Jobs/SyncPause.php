<?php
/**
 * Stops and pauses of the sync: the day's allowance, a rate limit, a changed site address.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Jobs;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Settings;

/**
 * Part of the Jobs component (SPEC §9).
 *
 * @internal
 */
final class SyncPause {

	private const DAY_MARGIN = 50;

	/**
	 * Is the day's allowance down to its margin? Then pause until the reset.
	 */
	public static function day_spent(): bool {
		$remaining = Settings::state()['day_remaining'] ?? null;
		if ( is_numeric( $remaining ) && (int) $remaining <= self::DAY_MARGIN ) {
			self::pause_until( self::next_reset(), 'day' );
			return true;
		}
		return false;
	}

	/**
	 * When the pause has ended, forget it and the day count (F4 Scheduling).
	 *
	 * @param array<string, mixed> $state Run state.
	 */
	public static function clear_pause( array $state ): void {
		if ( ! empty( $state['pause_until'] ) ) {
			Settings::update_state(
				array(
					'pause_until'   => null,
					'pause_reason'  => null,
					'day_remaining' => null,
				)
			);
		}
	}

	/**
	 * The site address changed: syncing off, once noted.
	 *
	 * @param array<string, mixed> $state Run state.
	 */
	public static function address_changed( array $state ): void {
		Settings::set_sync_on( false );
		if ( empty( $state['address_changed_at'] ) ) {
			Settings::update_state( array( 'address_changed_at' => Clock::mysql() ) );
			Events::failure( 'site_address', 'The site address changed; syncing is off until the owner confirms it.' );
		}
	}

	/**
	 * Stop sending until the time.
	 *
	 * @param int    $time   Unix time.
	 * @param string $reason 'day' for Xero's daily limit.
	 */
	public static function pause_until( int $time, string $reason = '' ): void {
		Settings::update_state(
			array(
				'pause_until'  => Clock::mysql( $time ),
				'pause_reason' => $reason,
			)
		);
	}

	/**
	 * The next 00:05 UTC.
	 */
	public static function next_reset(): int {
		$today = (int) strtotime( gmdate( 'Y-m-d', Clock::now() ) . ' 00:05:00 UTC' );
		return $today > Clock::now() ? $today : $today + DAY_IN_SECONDS;
	}
}
