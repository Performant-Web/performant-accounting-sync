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
 * Builds the header line, and the label and fix of each record (F4 Record statuses).
 */
final class Status {

	/**
	 * Counts read during this header, so lines 8 and 11 share one query.
	 *
	 * @var array<string, array<string, array{n:int,changes:int}>>
	 */
	private static array $summary = array();

	private const ATTENTION = array( 'failed', 'needs_mapping', 'needs_check', 'needs_manual' );

	/**
	 * The first matching line.
	 *
	 * @param string $table_error What Lifecycle::ensure() returned on this visit ('' when the table is there).
	 * @return array{line:int,colour:string,text:string,links?:array<int, array{text:string,url:string}>}
	 */
	public static function header( string $table_error = '' ): array {
		self::$summary = array();
		$state         = Settings::state();
		$lines         = array(
			static fn() => self::table_missing( $table_error ),
			static fn() => self::connection_refused( $state ),
			static fn() => self::address_changed( $state ),
			static fn() => self::secrets_unreadable( $state ),
			static fn() => self::daily_limit( $state ),
			static fn() => self::ledger_full( $state ),
			static fn() => self::not_confirmed(),
			static fn() => self::needs_attention( $state ),
			static fn() => self::not_ready(),
			static fn() => self::sync_off(),
		);
		foreach ( $lines as $line ) {
			$found = $line();
			if ( null !== $found ) {
				return $found;
			}
		}
		return self::sending( $state );
	}

	/**
	 * Line 5: Xero's daily limit is used up.
	 *
	 * @param array<string, mixed> $state Run state.
	 * @return array{line:int,colour:string,text:string}|null
	 */
	private static function daily_limit( array $state ): ?array {
		$until = empty( $state['pause_until'] ) ? 0 : (int) strtotime( (string) $state['pause_until'] . ' UTC' );
		if ( 'day' !== ( $state['pause_reason'] ?? '' ) || $until <= Clock::now() ) {
			return null;
		}
		$time = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $until );
		/* translators: %s: when sending resumes. */
		return self::line( 5, 'amber', sprintf( __( "Xero's daily limit for this connection is used up. Sending resumes at %s.", 'performant-accounting-sync-for-woocommerce' ), (string) $time ) );
	}

	/**
	 * Line 6: the ledger is full.
	 *
	 * @param array<string, mixed> $state Run state.
	 * @return array{line:int,colour:string,text:string}|null
	 */
	private static function ledger_full( array $state ): ?array {
		if ( ! Ledger::at_cap() ) {
			return null;
		}
		/* translators: %d: the cap. */
		$text = sprintf( __( 'The ledger is full (%d records). Sending has stopped. Remove old records on the Settings tab.', 'performant-accounting-sync-for-woocommerce' ), Ledger::cap() );
		if ( ! empty( $state['unrecorded_since'] ) ) {
			$time = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( (string) $state['unrecorded_since'] . ' UTC' ) );
			/* translators: %s: when documents stopped being recorded. */
			$text .= ' ' . sprintf( __( 'Documents from %s on are not being recorded; after Remove old records, press Find past orders and refunds.', 'performant-accounting-sync-for-woocommerce' ), (string) $time );
		}
		return self::line( 6, 'amber', $text );
	}

	/**
	 * The tenant's counts (one query).
	 *
	 * @param string $tenant_id Xero tenant id.
	 * @return array<string, array{n:int,changes:int}>
	 */
	private static function summary( string $tenant_id ): array {
		if ( ! isset( self::$summary[ $tenant_id ] ) ) {
			self::$summary[ $tenant_id ] = Ledger::summary( $tenant_id );
		}
		return self::$summary[ $tenant_id ];
	}

	/**
	 * The links of one filter on the Reconciliation tab.
	 *
	 * @param array<string, string> $args Query arguments.
	 */
	public static function tab_url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=performant-accounting&tab=reconciliation' ) );
	}

	/**
	 * Line 8: records that need the owner.
	 *
	 * @param array<string, mixed> $state Run state.
	 * @return array{line:int,colour:string,text:string,links?:array<int, array{text:string,url:string}>}|null
	 */
	private static function needs_attention( array $state ): ?array {
		$tenant = OAuth::tenant();
		if ( null === $tenant ) {
			return null;
		}
		$summary = self::summary( $tenant['id'] );
		$parts   = array();
		$total   = 0;
		foreach ( self::ATTENTION as $status ) {
			$n = $summary[ $status ]['n'] ?? 0;
			if ( $n > 0 ) {
				$total  += $n;
				$parts[] = array(
					'text' => $n . ' ' . Admin\RecordView::label( $status ),
					'url'  => self::tab_url( array( 'status' => $status ) ),
				);
			}
		}
		$changes = array_sum( array_column( $summary, 'changes' ) );
		if ( $changes > 0 ) {
			// A record already counted above (failed, ...) is not counted again in the total.
			$total  += array_sum( array_column( array_diff_key( $summary, array_flip( self::ATTENTION ) ), 'changes' ) );
			$parts[] = array(
				/* translators: %d: number of records. */
				'text' => sprintf( _n( '%d changed after sending', '%d changed after sending', $changes, 'performant-accounting-sync-for-woocommerce' ), $changes ),
				'url'  => self::tab_url( array( 'change' => '1' ) ),
			);
		}
		$capped = (int) ( $state['contacts_capped'] ?? 0 );
		if ( $capped > 0 ) {
			// Documents, not records: shown as its own kind, not added to the total.
			$parts[] = array(
				/* translators: %d: number of orders. */
				'text' => sprintf( _n( '%d order used the shared contact (contacts list full, or no billing email)', '%d orders used the shared contact (contacts list full, or no billing email)', $capped, 'performant-accounting-sync-for-woocommerce' ), $capped ),
				'url'  => '',
			);
		}
		if ( ! $parts ) {
			return null;
		}
		/* translators: %d: number of records. */
		$line          = self::line( 8, 'amber', sprintf( __( '%d need attention:', 'performant-accounting-sync-for-woocommerce' ), $total ) . ' ' . implode( ', ', array_column( $parts, 'text' ) ) );
		$line['links'] = $parts;
		return $line;
	}

	/**
	 * Line 11: sending.
	 *
	 * @param array<string, mixed> $state Run state.
	 * @return array{line:int,colour:string,text:string}
	 */
	private static function sending( array $state ): array {
		$tenant  = OAuth::tenant();
		$summary = null !== $tenant ? self::summary( $tenant['id'] ) : array();
		$in      = 0;
		foreach ( array( 'created', 'created_mismatch', 'found_existing' ) as $status ) {
			$in += $summary[ $status ]['n'] ?? 0;
		}
		$last = ! empty( $state['last_run'] ) ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( (string) $state['last_run'] . ' UTC' ) ) : __( 'not yet', 'performant-accounting-sync-for-woocommerce' );
		/* translators: 1: organisation, 2: entries in Xero, 3: documents waiting, 4: when the last run was. */
		$text = __( 'Sending to %1$s as drafts. %2$d in Xero, %3$d waiting. Last run %4$s.', 'performant-accounting-sync-for-woocommerce' );
		return self::line( 11, 'green', sprintf( $text, null !== $tenant ? $tenant['name'] : '', $in, $summary['waiting']['n'] ?? 0, $last ) );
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
	 * The Copy diagnostics text (SPEC F7, CORE C8): one `Label: value` line each, from an allow-list of fields.
	 * No secret, token, tenant id, client id, reference, contact data, organisation name or Xero text.
	 */
	public static function diagnostics(): string {
		$out = array();
		foreach ( self::diagnostic_fields() as $label => $value ) {
			$out[] = $label . ': ' . $value;
		}
		$lines = self::log_lines();
		$out[] = 'Last 20 log lines: ' . ( $lines ? '' : 'none' );
		return implode( "\n", array_merge( $out, $lines ) );
	}

	/**
	 * Adds the plugin's section to Site Health → Info (filter debug_information).
	 *
	 * @param array<string, mixed> $info Core's sections.
	 * @return array<string, mixed>
	 */
	public static function site_health( array $info ): array {
		$fields = array();
		foreach ( self::diagnostic_fields() as $label => $value ) {
			$fields[ str_replace( ' ', '_', strtolower( $label ) ) ] = array(
				'label' => $label,
				'value' => $value,
			);
		}
		$lines                       = self::log_lines();
		$fields['last_20_log_lines'] = array(
			'label' => 'Last 20 log lines',
			'value' => $lines ? implode( "\n", $lines ) : 'none',
		);

		$info['performant-accounting-sync'] = array(
			'label'  => __( 'Accounting Sync', 'performant-accounting-sync-for-woocommerce' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * The label and value of each diagnostics line, in order.
	 *
	 * @return array<string, string>
	 */
	private static function diagnostic_fields(): array {
		global $wp_version, $wpdb;
		$yes    = static fn( bool $b ): string => $b ? 'yes' : 'no';
		$tenant = OAuth::tenant();
		$hpos   = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$org    = null === $tenant ? null : Lists::organisation();
		$home   = wp_parse_url( home_url() );
		return array(
			'Plugin version'      => PERFACCT_VERSION,
			'WooCommerce version' => defined( 'WC_VERSION' ) ? WC_VERSION : 'not active',
			'HPOS'                => $hpos ? 'on' : 'off',
			'WordPress'           => (string) $wp_version,
			'PHP'                 => PHP_VERSION,
			'Database'            => (string) $wpdb->db_version(),
			'Web server'          => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown',
			'Home URL'            => ( $home['scheme'] ?? '' ) . '://' . ( $home['host'] ?? '' ),
			'Connected'           => $yes( null !== $tenant ),
			'Base currency'       => ! empty( $org['base_currency'] ) ? $org['base_currency'] : 'unknown',
			'Mapping complete'    => $yes( null !== $tenant && self::mapping_complete() ),
			'Switched on'         => $yes( Settings::sync_on() ),
			'Confirmed'           => $yes( Mapping::confirmed() ),
			'Records'             => self::record_counts( $tenant ),
			'Active plugins'      => self::active_plugins(),
			'Theme'               => wp_get_theme()->get( 'Name' ) . ' ' . wp_get_theme()->get( 'Version' ),
		);
	}

	/**
	 * Are the accounts and the rate of every scanned tax set mapped and still in Xero's lists?
	 */
	private static function mapping_complete(): bool {
		$settings = Settings::get();
		$sets     = Settings::cache()['tax_sets'] ?? array();
		if ( ! Lists::has_account( (string) $settings['account_sales'] ) || ! Lists::has_tax_rate( Mapping::rate_for( '' ) ) ) {
			return false;
		}
		foreach ( array( 'account_shipping', 'account_fees' ) as $key ) {
			if ( '' !== (string) $settings[ $key ] && ! Lists::has_account( (string) $settings[ $key ] ) ) {
				return false;
			}
		}
		foreach ( is_array( $sets ) ? array_keys( $sets ) : array() as $set ) {
			if ( '' !== (string) $set && ! Lists::has_tax_rate( Mapping::rate_for( (string) $set ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * One `status: count` per status, in F4's order, for the current tenant.
	 *
	 * @param array{id:string,name:string}|null $tenant The connected organisation.
	 */
	private static function record_counts( ?array $tenant ): string {
		global $wpdb;
		$table = Lifecycle::records_table();
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return 'table missing';
		}
		$summary = null === $tenant ? array() : Ledger::summary( $tenant['id'] );
		$parts   = array();
		foreach ( array_keys( Admin\RecordView::labels() ) as $status ) {
			$parts[] = $status . ': ' . ( $summary[ $status ]['n'] ?? 0 );
		}
		return implode( ', ', $parts );
	}

	/**
	 * Names and versions only.
	 */
	private static function active_plugins(): string {
		$names = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			$data    = get_file_data(
				WP_PLUGIN_DIR . '/' . $file,
				array(
					'n' => 'Plugin Name',
					'v' => 'Version',
				)
			);
			$names[] = trim( $data['n'] . ' ' . $data['v'] );
		}
		return implode( ', ', $names );
	}

	/**
	 * The newest 20 event-log lines, reduced to host, path without query, status and time.
	 *
	 * @return string[]
	 */
	private static function log_lines(): array {
		$out = array();
		foreach ( Core\Events::lines( 20 ) as $line ) {
			$ctx   = is_array( $line['context'] ?? null ) ? $line['context'] : array();
			$path  = (string) wp_parse_url( (string) ( $ctx['path'] ?? '' ), PHP_URL_PATH );
			$out[] = sprintf( '%s %s %s %s', (string) ( $line['time'] ?? '' ), (string) ( $ctx['host'] ?? '-' ), '' === $path ? '-' : $path, (string) ( $ctx['status'] ?? '-' ) );
		}
		return $out;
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
