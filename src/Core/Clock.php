<?php
/**
 * The plugin's clock (CORE): every stored or compared time comes from here, so tests can move it.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Core;

/**
 * Time plus an offset. Plugin code never calls set_offset() or reset(): they are for tests and the dev-only Xero lab.
 */
final class Clock {

	/**
	 * When true, sleep() moves the offset instead of waiting (tests).
	 *
	 * @var bool
	 */
	public static bool $fake_sleep = false;

	/**
	 * Called after each fake sleep (tests: another process acting while this one waits).
	 *
	 * @var callable|null
	 */
	public static $on_sleep = null;

	/**
	 * Seconds added to the real time.
	 *
	 * @var int
	 */
	private static int $offset = 0;

	/**
	 * Current Unix time.
	 */
	public static function now(): int {
		return time() + self::$offset;
	}

	/**
	 * A UTC MySQL date-time.
	 *
	 * @param int|null $ts Unix time; now when null.
	 */
	public static function mysql( ?int $ts = null ): string {
		return gmdate( 'Y-m-d H:i:s', $ts ?? self::now() );
	}

	/**
	 * Pause. With $fake_sleep on, only the clock moves.
	 *
	 * @param int $microseconds How long.
	 */
	public static function sleep( int $microseconds ): void {
		if ( self::$fake_sleep ) {
			self::$offset += intdiv( $microseconds, 1000000 );
			if ( null !== self::$on_sleep ) {
				( self::$on_sleep )();
			}
			return;
		}
		usleep( $microseconds );
	}

	/**
	 * Set the offset (tests, dev lab).
	 *
	 * @param int $seconds Seconds to add to the real time.
	 */
	public static function set_offset( int $seconds ): void {
		self::$offset = $seconds;
	}

	/**
	 * Back to real time (tests, dev lab).
	 */
	public static function reset(): void {
		self::$offset     = 0;
		self::$fake_sleep = false;
		self::$on_sleep   = null;
	}
}
