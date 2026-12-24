<?php
/**
 * The records table: reference, insert with the unique rule and the cap, reads, the compare-and-set write (SPEC §9, F4).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

use InvalidArgumentException;
use Performant\AccountingSync\Builder\Money;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Jobs\SyncAnswer;
use Performant\AccountingSync\Jobs\SyncJob;
use Performant\AccountingSync\Xero\Lookup;
use Performant\AccountingSync\Xero\OAuth;
use WC_Abstract_Order;
use WP_Error;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Our own table, whose name comes from $wpdb->prefix.

/**
 * Every read and write of the records table goes through here.
 */
final class Ledger {

	public const DEFAULT_CAP = 100000;

	public const PAGE_SIZE = 50;

	/**
	 * Columns a status write may change, with whether the value is an integer.
	 */
	private const WRITABLE = array(
		'status'          => false,
		'reason'          => false,
		'message'         => false,
		'attempt'         => true,
		'lookup_first'    => true,
		'label_checked'   => true,
		'lookup_fails'    => true,
		'contact_fails'   => true,
		'xero_id'         => false,
		'xero_number'     => false,
		'xero_total'      => false,
		'xero_status'     => false,
		'xero_contact_id' => false,
		'wc_change'       => false,
		'resolved_at'     => false,
		'resolved_by'     => true,
		'handled_by'      => true,
		'sent_at'         => false,
		'wc_total'        => false,
		'doc_number'      => false,
		'currency'        => false,
		'doc_date'        => false,
	);

	/**
	 * The refund records the order hook looks at: waiting, or waiting on or cut off by the order (SQL, alias r).
	 */
	private const HOOK_REFUNDS = "r.doc_type = 'refund' AND ( r.status IN ( 'waiting', 'waiting_order' ) OR ( r.status = 'skipped' AND r.reason = 'order_skipped' ) OR ( r.status = 'needs_manual' AND r.reason = 'order_handled' ) )";

	/**
	 * The Xero reference for an order or a refund (SPEC §8 Words). Never changes once stored.
	 *
	 * @param WC_Abstract_Order $doc The order or refund.
	 */
	public static function reference( WC_Abstract_Order $doc ): string {
		$is_refund = 'shop_order_refund' === $doc->get_type();
		$order     = $is_refund ? wc_get_order( $doc->get_parent_id() ) : $doc;
		$number    = $order ? $order->get_order_number() : (string) $doc->get_parent_id();
		$label     = (string) apply_filters( 'perfacct_reference_label', 'WC-' . $number, $doc );
		$label     = mb_substr( $label, 0, 30 );
		$key       = (string) get_option( 'perfacct_site_key', '' );
		return $is_refund
			? sprintf( '%s R [%s-r%d]', $label, $key, $doc->get_id() )
			: sprintf( '%s [%s-o%d]', $label, $key, $doc->get_id() );
	}

	/**
	 * The cap on rows (SPEC §9).
	 */
	public static function cap(): int {
		return (int) apply_filters( 'perfacct_max_records', self::DEFAULT_CAP );
	}

	/**
	 * The hard ceiling: above it nothing is inserted.
	 */
	public static function ceiling(): int {
		return self::cap() + intdiv( self::cap(), 10 );
	}

	/**
	 * Whether the table holds at least the cap.
	 */
	public static function at_cap(): bool {
		return self::count() >= self::cap();
	}

	/**
	 * Insert a row, or return the existing one for the same document.
	 *
	 * @param array<string, mixed> $row Columns: tenant_id, doc_type, doc_id, order_id, doc_number, doc_date, wc_total, currency, reference, status, reason.
	 * @return array{id:int,inserted:bool,row:array<string,mixed>}|WP_Error
	 */
	public static function insert( array $row ) {
		global $wpdb;
		if ( self::count() >= self::ceiling() ) {
			return self::full();
		}
		$now  = Clock::mysql();
		$data = array_merge(
			$row,
			array(
				'created_at' => $now,
				'updated_at' => $now,
				'version'    => 0,
				'attempt'    => 1,
			)
		);
		$old  = $wpdb->suppress_errors( true );
		$ok   = $wpdb->insert( Lifecycle::records_table(), $data );
		$err  = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $old );
		if ( $ok ) {
			$id = (int) $wpdb->insert_id;
			if ( 'order' === ( $row['doc_type'] ?? '' ) ) {
				self::order_hook( (string) ( $row['tenant_id'] ?? '' ), (int) ( $row['order_id'] ?? 0 ) );
			}
			return self::result( $id, true, (array) self::get( $id ) );
		}
		$existing = self::find( (string) ( $row['tenant_id'] ?? '' ), (string) ( $row['doc_type'] ?? '' ), (int) ( $row['doc_id'] ?? 0 ) );
		if ( $existing ) {
			return self::result( (int) $existing['id'], false, $existing );
		}
		return new WP_Error( 'perfacct_db', $err );
	}

	/**
	 * The insert result.
	 *
	 * @param int                  $id       Row id.
	 * @param bool                 $inserted Whether this call inserted it.
	 * @param array<string, mixed> $row      The row.
	 * @return array{id:int,inserted:bool,row:array<string,mixed>}
	 */
	private static function result( int $id, bool $inserted, array $row ): array {
		return array(
			'id'       => $id,
			'inserted' => $inserted,
			'row'      => $row,
		);
	}

	/**
	 * One row by id.
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		return self::one( $wpdb->prepare( 'SELECT * FROM `' . Lifecycle::records_table() . '` WHERE id = %d', $id ) );
	}

	/**
	 * One row by the unique index.
	 *
	 * @param string $tenant_id Xero tenant id.
	 * @param string $doc_type  order|refund.
	 * @param int    $doc_id    Document id.
	 * @return array<string, mixed>|null
	 */
	public static function find( string $tenant_id, string $doc_type, int $doc_id ): ?array {
		global $wpdb;
		return self::one( $wpdb->prepare( 'SELECT * FROM `' . Lifecycle::records_table() . '` WHERE tenant_id = %s AND doc_type = %s AND doc_id = %d', $tenant_id, $doc_type, $doc_id ) );
	}

	/**
	 * An order's rows: the order, then its refunds.
	 *
	 * @param int $order_id Order id.
	 * @return array<int, array<string, mixed>>
	 */
	public static function for_order( int $order_id ): array {
		global $wpdb;
		$old  = $wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM `' . Lifecycle::records_table() . '` WHERE order_id = %d ORDER BY doc_type, id', $order_id ), ARRAY_A );
		$wpdb->suppress_errors( $old );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Change a row if nobody else has since the version was read (F4).
	 *
	 * @param int                  $id      Row id.
	 * @param int                  $version The version read.
	 * @param array<string, mixed> $changes Column => value (null writes NULL).
	 * @return bool True when this call won.
	 * @throws InvalidArgumentException For a column that may not change.
	 */
	public static function write( int $id, int $version, array $changes ): bool {
		$won = self::write_row( $id, $version, $changes );
		if ( $won && array_key_exists( 'status', $changes ) ) {
			self::reevaluate_refunds( self::hook_rows( 'o.id = %d', array( $id ), 'JOIN `' . Lifecycle::records_table() . '` o ON o.tenant_id = r.tenant_id AND o.order_id = r.order_id AND o.doc_type = \'order\'' ) );
		}
		return $won;
	}

	/**
	 * The statuses each owner action may start from (SPEC F5 row actions).
	 */
	private const ACTION_STATUSES = array(
		'retry'       => array( 'failed' ),
		'look-again'  => array( 'needs_check' ),
		'send-anyway' => array( 'needs_check' ),
		'handled'     => array( 'failed', 'needs_manual', 'needs_check', 'needs_mapping', 'waiting_order' ),
		'resolve'     => array( 'created_mismatch', 'created', 'found_existing' ),
	);

	/**
	 * An owner action on one record: the status checks, then a compare-and-set from the version the page showed.
	 *
	 * @param int    $id      Record id.
	 * @param int    $version The version the page showed.
	 * @param string $action  retry|look-again|send-anyway|handled|resolve.
	 * @param int    $user_id The user.
	 * @return true|WP_Error Codes: perfacct_not_found, perfacct_wrong_status, perfacct_read_only, perfacct_changed, perfacct_not_connected, perfacct_unanswered.
	 */
	public static function act( int $id, int $version, string $action, int $user_id ) {
		$row = self::get( $id );
		if ( ! $row || ! isset( self::ACTION_STATUSES[ $action ] ) ) {
			return self::refusal( 'perfacct_not_found', 'No record with that ID.', 404 );
		}
		$allowed = in_array( $row['status'], self::ACTION_STATUSES[ $action ], true )
			&& ( 'resolve' !== $action || ( empty( $row['resolved_at'] ) && ( 'created_mismatch' === $row['status'] || 'none' !== $row['wc_change'] ) ) );
		if ( ! $allowed ) {
			return self::refusal( 'perfacct_wrong_status', "This action isn't available for this record.", 409 );
		}
		$tenant = OAuth::tenant();
		$own    = null !== $tenant && $tenant['id'] === $row['tenant_id'];
		if ( ! $own && ! ( 'handled' === $action && 'needs_check' === $row['status'] ) ) {
			return self::refusal( 'perfacct_read_only', 'This record belongs to another Xero organisation.', 409 );
		}
		if ( (int) $row['version'] !== $version ) {
			return self::refusal( 'perfacct_changed', 'This record changed; reload the page.', 409 );
		}
		if ( 'look-again' === $action ) {
			return self::look_again( $row );
		}
		$won = self::write( $id, $version, self::action_changes( $action, $user_id, (int) $row['attempt'] ) );
		if ( ! $won ) {
			return self::refusal( 'perfacct_changed', 'This record changed; reload the page.', 409 );
		}
		if ( 'retry' === $action || 'send-anyway' === $action ) {
			SyncJob::kick();
		}
		return true;
	}

	/**
	 * The columns an action writes (not Look again).
	 *
	 * @param string $action  Action.
	 * @param int    $user_id The user.
	 * @param int    $attempt The record's attempt now.
	 * @return array<string, mixed>
	 */
	private static function action_changes( string $action, int $user_id, int $attempt ): array {
		switch ( $action ) {
			case 'retry':
				return array(
					'status'        => 'waiting',
					'attempt'       => $attempt + 1,
					'message'       => null,
					'contact_fails' => 0,
				);
			case 'send-anyway':
				return array(
					'status'        => 'waiting',
					'attempt'       => $attempt + 1,
					'lookup_first'  => 0,
					'label_checked' => 1,
					'lookup_fails'  => 0,
					'message'       => null,
				);
			case 'handled':
				return array(
					'status'     => 'handled',
					'handled_by' => $user_id,
				);
			default:
				return array(
					'resolved_at' => Clock::mysql(),
					'resolved_by' => $user_id,
				);
		}
	}

	/**
	 * Look again on a `needs_check` record: one lookup by the exact reference, then by label when F4 step 2 would.
	 *
	 * @param array<string, mixed> $row The record.
	 * @return true|WP_Error
	 */
	private static function look_again( array $row ) {
		$client = OAuth::client();
		if ( ! $client ) {
			return self::refusal( 'perfacct_not_connected', 'Connect to Xero first.', 409 );
		}
		$version = (int) $row['version'];
		$found   = Lookup::exact( $client, $row );
		$by      = 'exact';
		if ( 'none' === $found['kind'] && self::label_lookup_due( $row ) ) {
			$found = Lookup::by_label( $client, $row );
			$by    = 'label';
		}
		switch ( $found['kind'] ) {
			case 'match':
				SyncAnswer::store_entry( $row, $version, $found['entry'], 'exact' === $by ? 'created' : 'found_existing' );
				break;
			case 'several':
			case 'untrusted':
				SyncAnswer::needs_check( $row, $version, $found );
				break;
			case 'none':
				$changes = array(
					'status'       => 'waiting',
					'lookup_first' => 0,
					'lookup_fails' => 0,
					'message'      => null,
				);
				if ( 'label' === $by ) {
					$changes['label_checked'] = 1;
				}
				self::write( (int) $row['id'], $version, $changes );
				SyncJob::kick();
				break;
			default:
				return self::refusal( 'perfacct_unanswered', "Couldn't read from Xero; try again.", 200 );
		}
		$after = self::get( (int) $row['id'] );
		return $after && (int) $after['version'] > $version ? true : self::refusal( 'perfacct_changed', 'This record changed; reload the page.', 409 );
	}

	/**
	 * Would the batch look this record up by its label too (F4 step 2)?
	 *
	 * @param array<string, mixed> $row The record.
	 */
	private static function label_lookup_due( array $row ): bool {
		if ( 1 === (int) $row['lookup_first'] ) {
			return true;
		}
		$order     = wc_get_order( (int) $row['order_id'] );
		$installed = (string) get_option( 'perfacct_installed_at', '' );
		$created   = $order instanceof \WC_Order ? $order->get_date_created() : null;
		return 1 === (int) $row['attempt'] && '' !== $installed && null !== $created && $created->getTimestamp() < SyncJob::time_of( $installed );
	}

	/**
	 * A refusal in CORE C4's shape.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function refusal( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * The order hook (F4 Record lifecycle): re-evaluate the order's refund records that wait on it or were cut off by it.
	 *
	 * @param string $tenant_id Xero tenant id.
	 * @param int    $order_id  Order id.
	 */
	public static function order_hook( string $tenant_id, int $order_id ): void {
		self::reevaluate_refunds( self::hook_rows( 'r.tenant_id = %s AND r.order_id = %d', array( $tenant_id, $order_id ), '' ) );
	}

	/**
	 * The refund records the hook handles.
	 *
	 * @param string            $where  Extra condition with placeholders.
	 * @param array<int, mixed> $args   Its values.
	 * @param string            $join   Optional JOIN clause.
	 * @return array<int, array<string, mixed>>
	 */
	private static function hook_rows( string $where, array $args, string $join ): array {
		global $wpdb;
		$old  = $wpdb->suppress_errors( true );
		$sql  = 'SELECT r.* FROM `' . Lifecycle::records_table() . '` r ' . $join . ' WHERE ' . $where . ' AND ' . self::HOOK_REFUNDS . ' LIMIT 200';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		$wpdb->suppress_errors( $old );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Evaluate each refund again and store the answer; one re-read if the compare-and-set was lost.
	 *
	 * @param array<int, array<string, mixed>> $rows Refund records.
	 */
	private static function reevaluate_refunds( array $rows ): void {
		$schedule = false;
		foreach ( $rows as $row ) {
			for ( $try = 0; $try < 2 && $row; $try++ ) {
				$answer  = Eligibility::refund( (int) $row['doc_id'], (string) $row['tenant_id'] );
				$changes = self::answer_changes( $row, $answer );
				if ( ! $changes ) {
					break;
				}
				if ( self::write_row( (int) $row['id'], (int) $row['version'], $changes ) ) {
					$schedule = $schedule || 'waiting' === $answer['status'];
					break;
				}
				$row = self::get( (int) $row['id'] );
				$row = $row && self::hook_handles( $row ) ? $row : null;
			}
		}
		if ( $schedule ) {
			Runner::schedule( Runner::SYNC_HOOK, 60 );
		}
	}

	/**
	 * Whether the hook handles a record in its current state.
	 *
	 * @param array<string, mixed> $row Record.
	 */
	private static function hook_handles( array $row ): bool {
		return in_array( $row['status'], array( 'waiting', 'waiting_order' ), true )
			|| ( 'skipped' === $row['status'] && 'order_skipped' === $row['reason'] )
			|| ( 'needs_manual' === $row['status'] && 'order_handled' === $row['reason'] );
	}

	/**
	 * The columns an answer changes on a record; empty when nothing differs.
	 *
	 * @param array<string, mixed> $row    Record.
	 * @param array<string, mixed> $answer Eligibility's answer.
	 * @return array<string, mixed>
	 */
	private static function answer_changes( array $row, array $answer ): array {
		$new = array(
			'status'     => $answer['status'],
			'reason'     => $answer['reason'],
			'wc_total'   => $answer['wc_total'],
			'doc_number' => $answer['doc_number'],
			'currency'   => $answer['currency'],
		);
		if ( null !== $answer['doc_date'] ) {
			$new['doc_date'] = $answer['doc_date'];
		}
		$changes = array();
		foreach ( $new as $column => $value ) {
			$same = 'wc_total' === $column ? (float) $row[ $column ] === (float) $value : $row[ $column ] === $value;
			if ( ! $same ) {
				$changes[ $column ] = $value;
			}
		}
		return $changes;
	}

	/**
	 * The compare-and-set update itself, without the order hook.
	 *
	 * @param int                  $id      Row id.
	 * @param int                  $version The version read.
	 * @param array<string, mixed> $changes Column => value.
	 * @return bool True when this call won.
	 * @throws InvalidArgumentException For a column that may not change.
	 */
	private static function write_row( int $id, int $version, array $changes ): bool {
		global $wpdb;
		$sets = array();
		foreach ( $changes as $column => $value ) {
			if ( ! array_key_exists( $column, self::WRITABLE ) ) {
				throw new InvalidArgumentException( 'Ledger::write cannot change ' . esc_html( (string) $column ) );
			}
			if ( null === $value ) {
				$sets[] = "`{$column}` = NULL";
			} else {
				$sets[] = self::WRITABLE[ $column ] ? $wpdb->prepare( "`{$column}` = %d", $value ) : $wpdb->prepare( "`{$column}` = %s", $value );
			}
		}
		$sets[] = $wpdb->prepare( 'updated_at = %s', Clock::mysql() );
		$sets[] = 'version = version + 1';
		$where  = $wpdb->prepare( ' WHERE id = %d AND version = %d', $id, $version );
		$sql    = 'UPDATE `' . Lifecycle::records_table() . '` SET ' . implode( ', ', $sets ) . $where;
		$old    = $wpdb->suppress_errors( true );
		$rows   = $wpdb->query( $sql );
		$wpdb->suppress_errors( $old );
		return 1 === $rows;
	}

	/**
	 * A tenant's waiting orders, oldest first.
	 *
	 * @param string $tenant_id Xero tenant id.
	 * @param int    $limit     At most this many rows.
	 * @return array<int, array<string, mixed>>
	 */
	public static function waiting( string $tenant_id, int $limit ): array {
		global $wpdb;
		$old  = $wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM `' . Lifecycle::records_table() . "` WHERE tenant_id = %s AND status = 'waiting' AND doc_type = 'order' ORDER BY doc_date ASC, id ASC LIMIT %d", $tenant_id, $limit ), ARRAY_A );
		$wpdb->suppress_errors( $old );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * A tenant's `sending` records sent before the time, oldest first.
	 *
	 * @param string $tenant_id Xero tenant id.
	 * @param int    $before    Unix time: only `sent_at` before it.
	 * @param int    $limit     At most this many rows.
	 * @return array<int, array<string, mixed>>
	 */
	public static function stale_sending( string $tenant_id, int $before, int $limit = 20 ): array {
		global $wpdb;
		$old  = $wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM `' . Lifecycle::records_table() . "` WHERE tenant_id = %s AND status = 'sending' AND sent_at < %s ORDER BY sent_at ASC, id ASC LIMIT %d", $tenant_id, Clock::mysql( $before ), $limit ), ARRAY_A );
		$wpdb->suppress_errors( $old );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Look every record not yet in Xero up before its send (F4 A copied or restored site). `sending` is left
	 * out: recovery always looks it up first, and bumping its version would make the batch's answer write lose.
	 *
	 * @param string $tenant_id Xero tenant id.
	 * @return int Rows changed.
	 */
	public static function flag_lookup_first( string $tenant_id ): int {
		global $wpdb;
		$old = $wpdb->suppress_errors( true );
		$n   = $wpdb->query( $wpdb->prepare( 'UPDATE `' . Lifecycle::records_table() . "` SET lookup_first = 1, label_checked = 0, version = version + 1, updated_at = %s WHERE tenant_id = %s AND status NOT IN ('created','created_mismatch','found_existing','handled','sending')", Clock::mysql(), $tenant_id ) );
		$wpdb->suppress_errors( $old );
		return (int) $n;
	}

	/**
	 * A tenant's order records in the statuses, by id after the given one.
	 *
	 * @param string   $tenant_id Xero tenant id.
	 * @param string[] $statuses  Statuses.
	 * @param int      $after     Only ids above this.
	 * @param int      $limit     At most this many rows.
	 * @return array<int, array<string, mixed>>
	 */
	public static function orders_in( string $tenant_id, array $statuses, int $after, int $limit ): array {
		global $wpdb;
		if ( ! $statuses ) {
			return array();
		}
		$in   = implode( ',', array_map( static fn( $status ) => $wpdb->prepare( '%s', $status ), $statuses ) );
		$old  = $wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM `' . Lifecycle::records_table() . "` WHERE tenant_id = %s AND doc_type = 'order' AND status IN ($in) AND id > %d ORDER BY id ASC LIMIT %d", $tenant_id, $after, $limit ), ARRAY_A );
		$wpdb->suppress_errors( $old );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * How many of a tenant's records have the status.
	 *
	 * @param string $tenant_id Xero tenant id.
	 * @param string $status    Status.
	 */
	public static function count_status( string $tenant_id, string $status ): int {
		global $wpdb;
		$old = $wpdb->suppress_errors( true );
		$n   = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . Lifecycle::records_table() . '` WHERE tenant_id = %s AND status = %s', $tenant_id, $status ) );
		$wpdb->suppress_errors( $old );
		return (int) $n;
	}

	/**
	 * The order of the tenant's oldest `waiting` or `needs_mapping` order record, for the preview (F3).
	 *
	 * @param string $tenant_id Xero tenant id.
	 */
	public static function oldest_to_preview( string $tenant_id ): ?int {
		global $wpdb;
		$old = $wpdb->suppress_errors( true );
		$id  = $wpdb->get_var( $wpdb->prepare( 'SELECT doc_id FROM `' . Lifecycle::records_table() . "` WHERE tenant_id = %s AND doc_type = 'order' AND status IN ('waiting','needs_mapping') ORDER BY doc_date ASC, id ASC LIMIT 1", $tenant_id ) );
		$wpdb->suppress_errors( $old );
		return null === $id ? null : (int) $id;
	}

	/**
	 * How many order and refund records of the tenant wait to be sent or mapped (header line 7).
	 *
	 * @param string $tenant_id Xero tenant id.
	 */
	public static function count_waiting( string $tenant_id ): int {
		global $wpdb;
		$old = $wpdb->suppress_errors( true );
		$n   = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . Lifecycle::records_table() . "` WHERE tenant_id = %s AND status IN ('waiting','needs_mapping')", $tenant_id ) );
		$wpdb->suppress_errors( $old );
		return (int) $n;
	}

	/**
	 * One query for the header: per status, the records and the unresolved changes, over every date of the tenant.
	 *
	 * @param string $tenant_id Xero tenant id.
	 * @return array<string, array{n:int,changes:int}>
	 */
	public static function summary( string $tenant_id ): array {
		global $wpdb;
		$old  = $wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n, SUM( CASE WHEN ( status = 'created_mismatch' OR wc_change <> 'none' ) AND resolved_at IS NULL THEN 1 ELSE 0 END ) AS c FROM `" . Lifecycle::records_table() . '` WHERE tenant_id = %s GROUP BY status', $tenant_id ), ARRAY_A );
		$wpdb->suppress_errors( $old );
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['status'] ] = array(
				'n'       => (int) $row['n'],
				'changes' => (int) $row['c'],
			);
		}
		return $out;
	}

	/**
	 * Counts per status for a period of document dates (UTC MySQL strings).
	 *
	 * @param string $tenant_id Xero tenant id.
	 * @param string $from      Start, inclusive.
	 * @param string $to        End, inclusive.
	 * @return array<string, int>
	 */
	public static function counts( string $tenant_id, string $from, string $to ): array {
		global $wpdb;
		$old  = $wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM `' . Lifecycle::records_table() . '` WHERE tenant_id = %s AND doc_date BETWEEN %s AND %s GROUP BY status', $tenant_id, $from, $to ), ARRAY_A );
		$wpdb->suppress_errors( $old );
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * A page of records, newest document first.
	 *
	 * @param array{tenant:string,from:string,to:string,status?:string,change?:bool} $filters from and to are UTC MySQL strings.
	 * @param int                                                                    $page    From 1.
	 * @return array{rows: array<int, array<string, mixed>>, total:int}
	 */
	public static function page( array $filters, int $page ): array {
		global $wpdb;
		$where = array( 'tenant_id = %s', 'doc_date BETWEEN %s AND %s' );
		$args  = array( $filters['tenant'], $filters['from'], $filters['to'] );
		if ( ! empty( $filters['status'] ) ) {
			$where[] = 'status = %s';
			$args[]  = $filters['status'];
		}
		if ( ! empty( $filters['change'] ) ) {
			$where[] = "( status = 'created_mismatch' OR wc_change <> 'none' ) AND resolved_at IS NULL";
		}
		$clause  = implode( ' AND ', $where );
		$table   = '`' . Lifecycle::records_table() . '`';
		$old     = $wpdb->suppress_errors( true );
		$counted = $args;
		$args[]  = self::PAGE_SIZE;
		$args[]  = ( max( 1, $page ) - 1 ) * self::PAGE_SIZE;
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$clause} ORDER BY doc_date DESC, id DESC LIMIT %d OFFSET %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders
		$rows    = is_array( $rows ) ? $rows : array();
		// A first page that is not full is everything: no count needed.
		$total = ( 1 === max( 1, $page ) && count( $rows ) < self::PAGE_SIZE )
			? count( $rows )
			: (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$clause}", $counted ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders
		$wpdb->suppress_errors( $old );
		return array(
			'rows'  => $rows,
			'total' => $total,
		);
	}

	/**
	 * The tenant of the newest record, for when no organisation is connected.
	 */
	public static function newest_tenant(): string {
		global $wpdb;
		$old = $wpdb->suppress_errors( true );
		$id  = $wpdb->get_var( 'SELECT tenant_id FROM `' . Lifecycle::records_table() . '` ORDER BY id DESC LIMIT 1' );
		$wpdb->suppress_errors( $old );
		return (string) $id;
	}

	/**
	 * The oldest `sent_at` among a tenant's sending records.
	 *
	 * @param string $tenant_id Xero tenant id.
	 */
	public static function oldest_sending( string $tenant_id ): ?string {
		global $wpdb;
		$old = $wpdb->suppress_errors( true );
		$at  = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(sent_at) FROM `' . Lifecycle::records_table() . "` WHERE tenant_id = %s AND status = 'sending'", $tenant_id ) );
		$wpdb->suppress_errors( $old );
		return is_string( $at ) && '' !== $at ? $at : null;
	}

	/**
	 * What changed in WooCommerce since the entry was made (F4 Changes after the entry exists).
	 *
	 * @param \WC_Order|false $order      The order now, or false when it is gone.
	 * @param string          $xero_total Xero's total for the entry.
	 * @return string trashed|cancelled|refunded|status|total|none
	 */
	public static function change_for( $order, string $xero_total ): string {
		if ( ! $order instanceof \WC_Order || 'trash' === $order->get_status() ) {
			return 'trashed';
		}
		$status = $order->get_status();
		if ( in_array( $status, array( 'cancelled', 'refunded' ), true ) ) {
			return $status;
		}
		if ( ! in_array( $status, array( (string) Settings::get()['trigger_status'], 'completed' ), true ) ) {
			return 'status';
		}
		$was = Money::parse( $xero_total );
		$now = Money::divide( Money::parse( $order->get_total() ), 100, 1 ) * 100;
		return $was === $now ? 'none' : 'total';
	}

	/**
	 * Take email addresses and the contact name out of Xero's text, and cut it to 500 characters.
	 *
	 * @param string $message      Xero's text.
	 * @param string $contact_name The contact name we sent.
	 */
	public static function redact( string $message, string $contact_name ): string {
		$message = (string) preg_replace( '/[^\s@]+@[^\s@]+\.[^\s@]+/u', '[email]', $message );
		if ( '' !== $contact_name ) {
			$message = str_replace( $contact_name, '[name]', $message );
		}
		return mb_substr( $message, 0, 500 );
	}

	/**
	 * Rows in the table, over all tenants; 0 when the table is missing.
	 */
	private static function count(): int {
		global $wpdb;
		$old = $wpdb->suppress_errors( true );
		$n   = $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::records_table() . '`' );
		$wpdb->suppress_errors( $old );
		return (int) $n;
	}

	/**
	 * Run a prepared single-row query with errors suppressed.
	 *
	 * @param string $sql Prepared SQL.
	 * @return array<string, mixed>|null
	 */
	private static function one( string $sql ): ?array {
		global $wpdb;
		$old = $wpdb->suppress_errors( true );
		$row = $wpdb->get_row( $sql, ARRAY_A );
		$wpdb->suppress_errors( $old );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The ledger is above its ceiling: remember since when, tell the log.
	 */
	private static function full(): WP_Error {
		$state = Settings::state();
		if ( empty( $state['unrecorded_since'] ) ) {
			Settings::update_state( array( 'unrecorded_since' => Clock::mysql() ) );
		}
		Events::failure( 'ledger_full', 'The ledger is full; a document was not recorded.', array( 'ceiling' => self::ceiling() ) );
		return new WP_Error( 'perfacct_ledger_full', 'The ledger is full.' );
	}
}
