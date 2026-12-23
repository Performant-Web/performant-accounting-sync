<?php
/**
 * The status header (SPEC F5): the first matching line of F5's table.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Xero\Lists;
use Performant\AccountingSync\Xero\OAuth;

/**
 * Builds the header line. Lines 5, 6, 8 and 11 come with milestone 3; their methods answer null until then.
 */
final class Status {

	/**
	 * The first matching line.
	 *
	 * @param string $table_error What Lifecycle::ensure() returned on this visit ('' when the table is there).
	 * @return array{line:int,colour:string,text:string}
	 */
	public static function header( string $table_error = '' ): array {
		$state = Settings::state();
		$lines = array(
			static fn() => self::table_missing( $table_error ),
			static fn() => self::connection_refused( $state ),
			static fn() => self::address_changed( $state ),
			static fn() => self::secrets_unreadable( $state ),
			static fn() => null, // Line 5: daily limit (milestone 3).
			static fn() => null, // Line 6: ledger cap (milestone 3).
			static fn() => self::not_confirmed(),
			static fn() => null, // Line 8: needs attention (milestone 3).
			static fn() => self::not_ready(),
			static fn() => self::sync_off(),
		);
		foreach ( $lines as $line ) {
			$found = $line();
			if ( null !== $found ) {
				return $found;
			}
		}
		// Line 11's counts and last run come with milestone 3.
		$tenant = OAuth::tenant();
		/* translators: %s: the organisation's name. */
		$text = __( 'Sending to %s as drafts.', 'performant-accounting-sync-for-woocommerce' );
		return self::line( 11, 'green', sprintf( $text, null !== $tenant ? $tenant['name'] : '' ) );
	}

	/**
	 * Line 1.
	 *
	 * @param string $error The database error.
	 * @return array{line:int,colour:string,text:string}|null
	 */
	private static function table_missing( string $error ): ?array {
		if ( '' === $error ) {
			return null;
		}
		/* translators: %s: the database error. */
		return self::line( 1, 'red', sprintf( __( "The plugin's table could not be created: %s", 'performant-accounting-sync-for-woocommerce' ), $error ) );
	}

	/**
	 * Line 2.
	 *
	 * @param array<string, mixed> $state Run state.
	 * @return array{line:int,colour:string,text:string}|null
	 */
	private static function connection_refused( array $state ): ?array {
		$reason = (string) ( $state['connection_error'] ?? '' );
		if ( '' === $reason ) {
			return null;
		}
		/* translators: %s: Xero's reason. */
		$text = __( "Xero no longer accepts this site's connection (%s). Disconnect, then connect again.", 'performant-accounting-sync-for-woocommerce' );
		return self::line( 2, 'red', sprintf( $text, $reason ) );
	}

	/**
	 * Line 3. Notes the time the first time the difference is seen.
	 *
	 * @param array<string, mixed> $state Run state.
	 * @return array{line:int,colour:string,text:string}|null
	 */
	private static function address_changed( array $state ): ?array {
		$stored = (string) ( $state['siteurl'] ?? '' );
		if ( ! OAuth::is_connected() || '' === $stored || get_option( 'siteurl' ) === $stored ) {
			return null;
		}
		$time = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), self::noticed_at( $state ) );
		/* translators: %s: when the change was noticed. */
		$text = __( "This site's address changed since it connected to Xero. If this is a copy of the store, disconnect it here. If the store moved, switch syncing on again: documents not yet in Xero will be checked there before they are sent, and documents from %s, when this was noticed, are looked for again.", 'performant-accounting-sync-for-woocommerce' );
		return self::line( 3, 'red', sprintf( $text, (string) $time ) );
	}

	/**
	 * When the change was first noticed, as Unix time. SyncJob writes a UTC MySQL string; a value of all
	 * digits is a Unix time written before that. A value that cannot be read counts as empty, and an empty
	 * value is stored now, once, as the MySQL string SyncJob uses.
	 *
	 * @param array<string, mixed> $state Run state.
	 * @return int
	 */
	private static function noticed_at( array $state ): int {
		$value = (string) ( $state['address_changed_at'] ?? '' );
		if ( '' !== $value ) {
			$time = ctype_digit( $value ) ? (int) $value : (int) strtotime( $value . ' UTC' );
			if ( $time > 0 ) {
				return $time;
			}
		}
		$now = Clock::now();
		Settings::update_state( array( 'address_changed_at' => Clock::mysql( $now ) ) );
		return $now;
	}

	/**
	 * Line 4.
	 *
	 * @param array<string, mixed> $state Run state.
	 * @return array{line:int,colour:string,text:string}|null
	 */
	private static function secrets_unreadable( array $state ): ?array {
		if ( empty( $state['secrets_unreadable'] ) ) {
			return null;
		}
		return self::line( 4, 'red', __( 'The saved Xero details can no longer be read on this site. Enter the client id and secret again, then Connect.', 'performant-accounting-sync-for-woocommerce' ) );
	}

	/**
	 * Line 7: switched on, connected with the lists read, and no confirmed preview.
	 *
	 * @return array{line:int,colour:string,text:string}|null
	 */
	private static function not_confirmed(): ?array {
		$tenant = OAuth::tenant();
		if ( null === $tenant || ! Settings::sync_on() || ! Lists::ready( $tenant['id'] ) || Mapping::confirmed() ) {
			return null;
		}
		$n = Ledger::count_waiting( $tenant['id'] );
		/* translators: %d: number of documents. */
		$text = _n( '%d document is waiting. Preview and confirm to start sending.', '%d documents are waiting. Preview and confirm to start sending.', $n, 'performant-accounting-sync-for-woocommerce' );
		return self::line( 7, 'amber', sprintf( $text, $n ) );
	}

	/**
	 * Line 9: not connected, a choice pending, or the lists unread.
	 *
	 * @return array{line:int,colour:string,text:string}|null
	 */
	private static function not_ready(): ?array {
		$tenant = OAuth::tenant();
		if ( null !== $tenant ) {
			return Lists::ready( $tenant['id'] ) ? null : self::line( 9, 'grey', Lists::ERROR_TEXT );
		}
		if ( null !== OAuth::pending_choice( get_current_user_id() ) ) {
			return self::line( 9, 'grey', __( 'Choose an organisation on the Connection tab.', 'performant-accounting-sync-for-woocommerce' ) );
		}
		return self::line( 9, 'grey', __( 'Not connected. Connect your Xero app to start.', 'performant-accounting-sync-for-woocommerce' ) );
	}

	/**
	 * Line 10.
	 *
	 * @return array{line:int,colour:string,text:string}|null
	 */
	private static function sync_off(): ?array {
		$tenant = OAuth::tenant();
		if ( null === $tenant || Settings::sync_on() ) {
			return null;
		}
		/* translators: %s: the organisation's name. */
		$text = __( 'Connected to %s. Syncing is off: map, preview and switch it on.', 'performant-accounting-sync-for-woocommerce' );
		return self::line( 10, 'grey', sprintf( $text, $tenant['name'] ) );
	}

	/**
	 * One line.
	 *
	 * @param int    $line   F5's number.
	 * @param string $colour red, amber, grey or green.
	 * @param string $text   For the owner.
	 * @return array{line:int,colour:string,text:string}
	 */
	private static function line( int $line, string $colour, string $text ): array {
		return array(
			'line'   => $line,
			'colour' => $colour,
			'text'   => $text,
		);
	}
}
