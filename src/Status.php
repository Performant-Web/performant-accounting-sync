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
					'text' => $n . ' ' . self::label( $status ),
					'url'  => self::tab_url( array( 'status' => $status ) ),
				);
			}
		}
		$changes = array_sum( array_column( $summary, 'changes' ) );
		if ( $changes > 0 ) {
			$total  += $changes;
			$parts[] = array(
				/* translators: %d: number of records. */
				'text' => sprintf( _n( '%d changed after sending', '%d changed after sending', $changes, 'performant-accounting-sync-for-woocommerce' ), $changes ),
				'url'  => self::tab_url( array( 'change' => '1' ) ),
			);
		}
		$capped = (int) ( $state['contacts_capped'] ?? 0 );
		if ( $capped > 0 ) {
			$total  += $capped;
			$parts[] = array(
				/* translators: %d: number of documents. */
				'text' => sprintf( __( '%d without a saved contact', 'performant-accounting-sync-for-woocommerce' ), $capped ),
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
	 * The stored statuses with their labels (F4 Record statuses).
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'waiting'          => __( 'Waiting', 'performant-accounting-sync-for-woocommerce' ),
			'waiting_order'    => __( 'Waiting for the order', 'performant-accounting-sync-for-woocommerce' ),
			'needs_mapping'    => __( 'Needs mapping', 'performant-accounting-sync-for-woocommerce' ),
			'sending'          => __( 'Sending', 'performant-accounting-sync-for-woocommerce' ),
			'needs_check'      => __( 'Needs checking', 'performant-accounting-sync-for-woocommerce' ),
			'created'          => __( 'In Xero (draft)', 'performant-accounting-sync-for-woocommerce' ),
			'created_mismatch' => __( 'In Xero, total differs', 'performant-accounting-sync-for-woocommerce' ),
			'found_existing'   => __( 'Already in Xero', 'performant-accounting-sync-for-woocommerce' ),
			'failed'           => __( 'Failed', 'performant-accounting-sync-for-woocommerce' ),
			'needs_manual'     => __( 'Needs a hand entry', 'performant-accounting-sync-for-woocommerce' ),
			'skipped'          => __( 'Not sent', 'performant-accounting-sync-for-woocommerce' ),
			'handled'          => __( 'Handled outside', 'performant-accounting-sync-for-woocommerce' ),
		);
	}

	/**
	 * One status label.
	 *
	 * @param string $status Stored status.
	 */
	public static function label( string $status ): string {
		return self::labels()[ $status ] ?? $status;
	}

	/**
	 * The trigger status's WooCommerce label.
	 */
	public static function trigger_label(): string {
		$trigger  = (string) Settings::get()['trigger_status'];
		$statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
		return (string) ( $statuses[ 'wc-' . $trigger ] ?? $trigger );
	}

	/**
	 * A reason in words (F4 Eligibility).
	 *
	 * @param string $reason Stored reason.
	 */
	public static function reason_text( string $reason ): string {
		$trigger = self::trigger_label();
		$words   = array(
			'before_start'   => __( 'created before the start date', 'performant-accounting-sync-for-woocommerce' ),
			'currency'       => __( "currency differs from the organisation's base currency", 'performant-accounting-sync-for-woocommerce' ),
			'zero_total'     => __( 'the total is 0', 'performant-accounting-sync-for-woocommerce' ),
			/* translators: %s: the trigger status. */
			'status_changed' => sprintf( __( 'its status is no longer %s or Completed', 'performant-accounting-sync-for-woocommerce' ), $trigger ),
			'deleted'        => __( 'deleted or in the trash', 'performant-accounting-sync-for-woocommerce' ),
			'total_differs'  => __( "the entry's total would differ from the order's", 'performant-accounting-sync-for-woocommerce' ),
			'no_lines'       => __( 'the refund has no lines', 'performant-accounting-sync-for-woocommerce' ),
			'order_handled'  => __( 'its order was handled outside', 'performant-accounting-sync-for-woocommerce' ),
			'order_removed'  => __( 'its order was removed', 'performant-accounting-sync-for-woocommerce' ),
		);
		return $words[ $reason ] ?? $reason;
	}

	/**
	 * The label and fix text of a record.
	 *
	 * @param array<string, mixed> $record A ledger row.
	 * @return array{label:string,fix:string,link?:array{text:string,url:string}}
	 */
	public static function record_view( array $record ): array {
		$status = (string) $record['status'];
		$out    = array(
			'label' => self::label( $status ),
			'fix'   => '',
		);
		$reason = (string) ( $record['reason'] ?? '' );
		switch ( $status ) {
			case 'waiting':
				$out['fix'] = ! empty( $record['lookup_first'] ) ? __( 'Check in Xero pending', 'performant-accounting-sync-for-woocommerce' ) : '';
				break;
			case 'waiting_order':
				/* translators: %s: the order's id. */
				$out['fix'] = sprintf( __( 'Sent after order %s is recorded and in Xero.', 'performant-accounting-sync-for-woocommerce' ), (string) $record['order_id'] );
				break;
			case 'needs_mapping':
				$out['fix']  = __( 'Map the missing tax set or account.', 'performant-accounting-sync-for-woocommerce' );
				$out['link'] = array(
					'text' => __( 'Mapping and preview', 'performant-accounting-sync-for-woocommerce' ),
					'url'  => admin_url( 'admin.php?page=performant-accounting&tab=mapping' ),
				);
				break;
			case 'needs_check':
				/* translators: %s: the entry's reference. */
				$out['fix'] = sprintf( __( 'Look in Xero for %s.', 'performant-accounting-sync-for-woocommerce' ), (string) $record['reference'] );
				break;
			case 'created':
			case 'found_existing':
				$url = self::xero_url( $record );
				if ( '' !== $url ) {
					$out['link'] = array(
						'text' => __( 'Open in Xero', 'performant-accounting-sync-for-woocommerce' ),
						'url'  => $url,
					);
				}
				break;
			case 'created_mismatch':
				/* translators: 1: Xero's total, 2: the document's total. */
				$out['fix'] = sprintf( __( 'Xero shows %1$s, the document is %2$s. Correct the draft in Xero, then Mark resolved.', 'performant-accounting-sync-for-woocommerce' ), (string) $record['xero_total'], (string) $record['wc_total'] );
				break;
			case 'failed':
				$out['fix'] = (string) ( $record['message'] ?? '' );
				break;
			case 'needs_manual':
				$out['fix'] = __( 'Create this entry in Xero by hand, then Mark handled.', 'performant-accounting-sync-for-woocommerce' ) . ( '' !== $reason ? ' (' . self::reason_text( $reason ) . ')' : '' );
				break;
			case 'skipped':
				$out['fix'] = self::skipped_text( $record, $reason );
				break;
			case 'handled':
				$user       = ! empty( $record['handled_by'] ) ? get_userdata( (int) $record['handled_by'] ) : false;
				$out['fix'] = trim( ( $user ? (string) $user->display_name . ', ' : '' ) . (string) $record['updated_at'] . ' UTC' );
				break;
		}
		return $out;
	}

	/**
	 * Why a record was not sent, in words.
	 *
	 * @param array<string, mixed> $record A ledger row.
	 * @param string               $reason Stored reason.
	 */
	private static function skipped_text( array $record, string $reason ): string {
		if ( 'order_skipped' !== $reason ) {
			return self::reason_text( $reason );
		}
		$order = Ledger::find( (string) $record['tenant_id'], 'order', (int) $record['order_id'] );
		$why   = null !== $order ? self::reason_text( (string) ( $order['reason'] ?? '' ) ) : '';
		/* translators: %s: the order's reason. */
		return sprintf( __( 'its order was not sent (%s)', 'performant-accounting-sync-for-woocommerce' ), $why );
	}

	/**
	 * The link to the entry in Xero. Xero's deep-link form for an invoice or credit note; the organisation's short code
	 * (kept by Lists) is used when known, otherwise Xero opens the entry in the organisation last used.
	 *
	 * @see https://developer.xero.com/documentation/guides/how-to-guides/deep-link-to-xero/
	 * @param array<string, mixed> $record A ledger row.
	 */
	public static function xero_url( array $record ): string {
		$id = (string) ( $record['xero_id'] ?? '' );
		if ( '' === $id || 1 !== preg_match( '/^[0-9a-f-]{36}$/i', $id ) ) {
			return '';
		}
		$path = 'refund' === $record['doc_type'] ? '/AccountsReceivable/ViewCreditNote.aspx?creditNoteID=' : '/AccountsReceivable/View.aspx?InvoiceID=';
		$code = (string) ( Lists::organisation()['short_code'] ?? '' );
		if ( '' === $code ) {
			return 'https://go.xero.com' . $path . $id;
		}
		return 'https://go.xero.com/organisationlogin/default.aspx?shortcode=' . rawurlencode( $code ) . '&redirecturl=' . rawurlencode( $path . $id );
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
