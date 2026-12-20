<?php
/**
 * The event log (CORE C6).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Core;

/**
 * Lines in one option: 30 days, newest 2,000. Never throws.
 */
final class Events {

	public const OPTION     = 'perfacct_log';
	public const MAX_LINES  = 2000;
	public const MAX_AGE    = 2592000; // 30 days.
	private const VALUE_MAX = 200;

	/**
	 * Context keys that must never be stored (a second guard for SPEC §6.8).
	 */
	private const DROPPED = array( 'token', 'secret', 'authorization', 'access_token', 'refresh_token', 'client_secret', 'email', 'body' );

	/**
	 * Record an info line.
	 *
	 * @param string               $type    Short type, e.g. http.
	 * @param array<string, mixed> $context Scalars only; others are dropped.
	 */
	public static function record( string $type, array $context = array() ): void {
		self::write( 'info', $type, '', $context );
	}

	/**
	 * Record an error line.
	 *
	 * @param string               $type    Short type.
	 * @param string               $message What went wrong (no secret, no contact data).
	 * @param array<string, mixed> $context Scalars only.
	 */
	public static function failure( string $type, string $message, array $context = array() ): void {
		self::write( 'error', $type, $message, $context );
	}

	/**
	 * The newest lines first.
	 *
	 * @param int $limit How many.
	 * @return array<int, array<string, mixed>>
	 */
	public static function lines( int $limit = 20 ): array {
		return array_slice( array_reverse( self::stored() ), 0, max( 0, $limit ) );
	}

	/**
	 * Empty the log.
	 */
	public static function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Append a line, then prune by age and count.
	 *
	 * @param string               $level   info or error.
	 * @param string               $type    Type.
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	private static function write( string $level, string $type, string $message, array $context ): void {
		$now     = Clock::now();
		$lines   = self::stored();
		$lines[] = array(
			'ts'      => $now,
			'time'    => Clock::mysql( $now ),
			'type'    => $type,
			'level'   => $level,
			'message' => mb_substr( $message, 0, self::VALUE_MAX ),
			'context' => self::clean( $context ),
		);
		$cutoff  = $now - self::MAX_AGE;
		$lines   = array_values(
			array_filter(
				$lines,
				static fn( $line ) => (int) $line['ts'] >= $cutoff
			)
		);
		if ( count( $lines ) > self::MAX_LINES ) {
			$lines = array_slice( $lines, -self::MAX_LINES );
		}
		update_option( self::OPTION, $lines, false );
	}

	/**
	 * Scalars only, cut short, secrets dropped.
	 *
	 * @param array<string, mixed> $context Raw context.
	 * @return array<string, scalar>
	 */
	private static function clean( array $context ): array {
		$clean = array();
		foreach ( $context as $key => $value ) {
			if ( in_array( strtolower( (string) $key ), self::DROPPED, true ) || ! is_scalar( $value ) ) {
				continue;
			}
			$clean[ $key ] = is_string( $value ) ? mb_substr( $value, 0, self::VALUE_MAX ) : $value;
		}
		return $clean;
	}

	/**
	 * The stored lines, oldest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function stored(): array {
		$lines = get_option( self::OPTION, array() );
		return is_array( $lines ) ? $lines : array();
	}
}
