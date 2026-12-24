<?php
/**
 * WooCommerce hooks to records and wc_change (SPEC §9, F4 Recording and Changes after the entry exists).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Xero\Lists;

/**
 * Records orders and re-evaluates their own record; sets wc_change on orders already in Xero.
 * Reads and writes only through Ledger and Eligibility. Makes no outside call and sends nothing.
 */
final class Watcher {

	private const IN_XERO = array( 'created', 'created_mismatch', 'found_existing' );

	/**
	 * Ids of orders created in this request: they cannot have a record yet.
	 *
	 * @var array<int, true>
	 */
	private static array $new = array();

	/**
	 * Hook up the order events.
	 */
	public static function register_hooks(): void {
		add_action( 'woocommerce_new_order', array( self::class, 'on_new_order' ), 1 );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status_changed' ), 10, 3 );
		add_action( 'woocommerce_update_order', array( self::class, 'on_update_order' ) );
		add_action( 'woocommerce_trash_order', array( self::class, 'on_trash' ) );
		add_action( 'woocommerce_before_delete_order', array( self::class, 'on_trash' ) );
		// Posts storage: trashing from the classic order list calls wp_trash_post without woocommerce_trash_order.
		add_action( 'wp_trash_post', array( self::class, 'on_trashed_post' ) );
		add_action( 'woocommerce_untrash_order', array( self::class, 'on_untrash' ) );
		add_action( 'woocommerce_refund_created', array( self::class, 'on_refund_created' ) );
		add_action( 'woocommerce_refund_deleted', array( self::class, 'on_refund_deleted' ), 10, 2 );
		add_action( 'untrashed_post', array( self::class, 'on_untrashed_post' ) );
	}

	/**
	 * Note an order created in this request.
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_new_order( $order_id ): void {
		self::$new[ (int) $order_id ] = true;
	}

	/**
	 * Forget the orders noted as new (a new request starts with none; tests call this between steps).
	 */
	public static function forget_new(): void {
		self::$new = array();
	}

	/**
	 * The status changed: wc_change, then recording or re-evaluation.
	 *
	 * @param int    $order_id Order id.
	 * @param string $from     Old status.
	 * @param string $to       New status.
	 */
	public static function on_status_changed( $order_id, $from, $to ): void {
		unset( $from );
		$order_id = (int) $order_id;
		$to       = (string) $to;
		$trigger  = self::trigger();
		if ( ! isset( self::$new[ $order_id ] ) ) {
			$reached = in_array( $to, array( $trigger, 'completed' ), true );
			if ( 'cancelled' === $to ) {
				$change = 'cancelled';
			} elseif ( 'refunded' === $to ) {
				$change = 'refunded';
			} else {
				$change = $reached ? null : 'status';
			}
			self::set_change( $order_id, $change );
		}
		if ( $to === $trigger || ( 'processing' === $trigger && 'completed' === $to ) || 'completed' === $to ) {
			self::record( $order_id, $to === $trigger || ( 'processing' === $trigger && 'completed' === $to ) );
		}
	}

	/**
	 * The order was saved: the total, and a needs_manual record's re-evaluation.
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_update_order( $order_id ): void {
		$order_id = (int) $order_id;
		if ( isset( self::$new[ $order_id ] ) ) {
			return;
		}
		$rows  = self::order_rows( $order_id );
		$order = $rows ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$total = self::cents( $order->get_total() );
		foreach ( $rows as $row ) {
			if ( in_array( $row['status'], self::IN_XERO, true ) ) {
				self::apply( $row, fn( array $r ) => self::total_changes( $r, $total ) );
			} elseif ( 'needs_manual' === $row['status'] ) {
				self::reevaluate( $row );
			}
		}
	}

	/**
	 * Trashed or about to be deleted.
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_trash( $order_id ): void {
		self::set_change( (int) $order_id, 'trashed' );
	}

	/**
	 * Trashed (posts storage, any trash path).
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_trashed_post( $post_id ): void {
		if ( 'shop_order' === get_post_type( (int) $post_id ) ) {
			self::on_trash( $post_id );
		}
	}

	/**
	 * Restored from the trash (HPOS).
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_untrash( $order_id ): void {
		$order_id = (int) $order_id;
		self::set_change( $order_id, null );
		foreach ( self::order_rows( $order_id ) as $row ) {
			if ( 'skipped' === $row['status'] ) {
				self::reevaluate( $row );
			}
		}
	}

	/**
	 * Restored from the trash (posts storage).
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_untrashed_post( $post_id ): void {
		if ( 'shop_order' === get_post_type( (int) $post_id ) ) {
			self::on_untrash( $post_id );
		}
	}

	/**
	 * A refund was made: record the order first when F4 says so, then the refund.
	 *
	 * @param int $refund_id Refund id.
	 */
	public static function on_refund_created( $refund_id ): void {
		$refund_id = (int) $refund_id;
		$tenant    = self::active_tenant();
		$refund    = null === $tenant ? null : wc_get_order( $refund_id );
		if ( null === $tenant || ! $refund instanceof \WC_Order_Refund ) {
			return;
		}
		$order = wc_get_order( $refund->get_parent_id() );
		if ( $order instanceof \WC_Order && ! Ledger::find( $tenant, 'order', $order->get_id() ) && self::recordable( $order ) ) {
			self::insert( $tenant, $order );
		}
		self::record_refund( $tenant, $refund );
	}

	/**
	 * Insert the refund's record unless it has one.
	 *
	 * @param string           $tenant Tenant id.
	 * @param \WC_Order_Refund $refund Refund.
	 * @return bool Whether a record was inserted.
	 */
	private static function record_refund( string $tenant, \WC_Order_Refund $refund ): bool {
		$refund_id = $refund->get_id();
		if ( Ledger::find( $tenant, 'refund', $refund_id ) ) {
			return false;
		}
		$answer = Eligibility::refund( $refund_id, $tenant );
		$result = Ledger::insert(
			array(
				'tenant_id'  => $tenant,
				'doc_type'   => 'refund',
				'doc_id'     => $refund_id,
				'order_id'   => $refund->get_parent_id(),
				'doc_number' => $answer['doc_number'],
				'doc_date'   => $answer['doc_date'] ?? Clock::mysql(),
				'wc_total'   => $answer['wc_total'],
				'currency'   => $answer['currency'],
				'reference'  => Ledger::reference( $refund ),
				'status'     => $answer['status'],
				'reason'     => $answer['reason'],
			)
		);
		$added  = is_array( $result ) && $result['inserted'];
		if ( $added && 'waiting' === $answer['status'] ) {
			Runner::schedule( Runner::SYNC_HOOK, 60 );
		}
		return $added;
	}

	/**
	 * The tenant while recording is active, for the backfill job; null otherwise.
	 */
	public static function recording_tenant(): ?string {
		return self::active_tenant();
	}

	/**
	 * Past orders (F4): record an order that has no record, re-evaluate a skipped one, and set wc_change on one in Xero.
	 *
	 * @param string    $tenant Tenant id.
	 * @param \WC_Order $order  Order.
	 * @return bool Whether a record was inserted.
	 */
	public static function catch_up_order( string $tenant, \WC_Order $order ): bool {
		$row = Ledger::find( $tenant, 'order', $order->get_id() );
		if ( ! $row ) {
			return self::insert( $tenant, $order );
		}
		if ( 'skipped' === $row['status'] ) {
			self::reevaluate( $row );
		} elseif ( in_array( $row['status'], self::IN_XERO, true ) ) {
			$change = Ledger::change_for( $order, (string) $row['xero_total'] );
			self::apply( $row, fn( array $r ) => self::change_columns( $r, $change ) );
		}
		return false;
	}

	/**
	 * Past refunds (F4): the order's record first when it has none and qualifies, then the refund's.
	 *
	 * @param string           $tenant Tenant id.
	 * @param \WC_Order_Refund $refund Refund.
	 * @return int Records inserted (0 to 2).
	 */
	public static function catch_up_refund( string $tenant, \WC_Order_Refund $refund ): int {
		$count = 0;
		$order = wc_get_order( $refund->get_parent_id() );
		if ( $order instanceof \WC_Order && ! Ledger::find( $tenant, 'order', $order->get_id() ) && self::recordable( $order ) ) {
			$count += self::insert( $tenant, $order ) ? 1 : 0;
		}
		return $count + ( self::record_refund( $tenant, $refund ) ? 1 : 0 );
	}

	/**
	 * A refund was deleted: wc_change on what is in Xero; re-evaluate one that waits for its order.
	 *
	 * @param int $refund_id Refund id.
	 * @param int $order_id  Order id.
	 */
	public static function on_refund_deleted( $refund_id, $order_id ): void {
		foreach ( Ledger::for_order( (int) $order_id ) as $row ) {
			if ( 'refund' !== $row['doc_type'] || (int) $row['doc_id'] !== (int) $refund_id ) {
				continue;
			}
			if ( in_array( $row['status'], self::IN_XERO, true ) ) {
				self::apply( $row, fn( array $r ) => self::change_columns( $r, 'trashed' ) );
			} elseif ( 'waiting_order' === $row['status'] ) {
				self::reevaluate( $row );
			}
		}
	}

	/**
	 * Whether an order with no record gets one now: in the trigger status or completed, and not before the start date.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function recordable( \WC_Order $order ): bool {
		$start = (string) Settings::get()['start_date'];
		return in_array( $order->get_status(), array( self::trigger(), 'completed' ), true ) && ! Eligibility::before_start( $order, $start );
	}

	/**
	 * Record the order, or re-evaluate its skipped record.
	 *
	 * @param int  $order_id Order id.
	 * @param bool $insert   Whether the new status may create the record.
	 */
	private static function record( int $order_id, bool $insert ): void {
		$tenant = self::active_tenant();
		if ( null === $tenant ) {
			return;
		}
		$row = Ledger::find( $tenant, 'order', $order_id );
		if ( $row ) {
			if ( 'skipped' === $row['status'] ) {
				self::reevaluate( $row );
			}
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $insert && $order instanceof \WC_Order ) {
			self::insert( $tenant, $order );
		}
	}

	/**
	 * Insert the record with Eligibility's answer.
	 *
	 * @param string    $tenant Tenant id.
	 * @param \WC_Order $order  Order.
	 * @return bool Whether a record was inserted.
	 */
	private static function insert( string $tenant, \WC_Order $order ): bool {
		$answer = Eligibility::order( $order->get_id() );
		$result = Ledger::insert(
			array(
				'tenant_id'  => $tenant,
				'doc_type'   => 'order',
				'doc_id'     => $order->get_id(),
				'order_id'   => $order->get_id(),
				'doc_number' => $answer['doc_number'],
				'doc_date'   => $answer['doc_date'] ?? Clock::mysql(),
				'wc_total'   => $answer['wc_total'],
				'currency'   => $answer['currency'],
				'reference'  => Ledger::reference( $order ),
				'status'     => $answer['status'],
				'reason'     => $answer['reason'],
			)
		);
		$added  = is_array( $result ) && $result['inserted'];
		if ( $added && 'waiting' === $answer['status'] ) {
			Runner::schedule( Runner::SYNC_HOOK, 60 );
		}
		return $added;
	}

	/**
	 * Re-evaluate a current-tenant record, while recording is active.
	 *
	 * @param array<string, mixed> $row The record.
	 */
	private static function reevaluate( array $row ): void {
		$tenant = self::active_tenant();
		if ( null === $tenant || $row['tenant_id'] !== $tenant ) {
			return;
		}
		$answer = 'refund' === $row['doc_type'] ? Eligibility::refund( (int) $row['doc_id'], $tenant ) : Eligibility::order( (int) $row['doc_id'] );
		$won    = Ledger::write(
			(int) $row['id'],
			(int) $row['version'],
			array(
				'status'     => $answer['status'],
				'reason'     => $answer['reason'],
				'wc_total'   => $answer['wc_total'],
				'doc_number' => $answer['doc_number'],
				'currency'   => $answer['currency'],
			)
		);
		if ( $won && 'waiting' === $answer['status'] ) {
			Runner::schedule( Runner::SYNC_HOOK, 60 );
		}
	}

	/**
	 * The current tenant when recording is active; null otherwise. Stops syncing when the site address changed.
	 */
	private static function active_tenant(): ?string {
		$state  = Settings::state();
		$tenant = (string) ( $state['tenant_id'] ?? '' );
		if ( '' === $tenant || ! Settings::sync_on() ) {
			return null;
		}
		$stored = (string) ( $state['siteurl'] ?? '' );
		if ( '' !== $stored && get_option( 'siteurl' ) !== $stored ) {
			self::stop_for_address( $state );
			return null;
		}
		return Lists::ready( $tenant ) ? $tenant : null;
	}

	/**
	 * The site was copied or restored: switch syncing off and say so once.
	 *
	 * @param array<string, mixed> $state Plugin state.
	 */
	private static function stop_for_address( array $state ): void {
		Settings::set_sync_on( false );
		if ( empty( $state['address_changed_at'] ) ) {
			Settings::update_state( array( 'address_changed_at' => Clock::mysql() ) );
			Events::failure( 'site_address', 'The site address changed; syncing was switched off.' );
		}
	}

	/**
	 * Set wc_change on every order record in Xero (null: keep the value, clear the resolution).
	 *
	 * @param int         $order_id Order id.
	 * @param string|null $change   Value.
	 */
	private static function set_change( int $order_id, ?string $change ): void {
		foreach ( self::order_rows( $order_id ) as $row ) {
			if ( in_array( $row['status'], self::IN_XERO, true ) ) {
				self::apply( $row, fn( array $r ) => self::change_columns( $r, $change ) );
			}
		}
	}

	/**
	 * The order records of an order.
	 *
	 * @param int $order_id Order id.
	 * @return array<int, array<string, mixed>>
	 */
	private static function order_rows( int $order_id ): array {
		return array_values( array_filter( Ledger::for_order( $order_id ), fn( $r ) => 'order' === $r['doc_type'] ) );
	}

	/**
	 * Columns for a wc_change value; empty when nothing changes.
	 *
	 * @param array<string, mixed> $row    Record.
	 * @param string|null          $change Value, or null to keep it.
	 * @return array<string, mixed>
	 */
	private static function change_columns( array $row, ?string $change ): array {
		if ( null === $change ) {
			return null === $row['resolved_at'] ? array() : self::unresolved();
		}
		if ( $row['wc_change'] === $change && null === $row['resolved_at'] ) {
			return array();
		}
		return array( 'wc_change' => $change ) + self::unresolved();
	}

	/**
	 * Columns for a total edit.
	 *
	 * @param array<string, mixed> $row   Record.
	 * @param string               $total The order's total, 2 decimals.
	 * @return array<string, mixed>
	 */
	private static function total_changes( array $row, string $total ): array {
		$changes = array();
		if ( self::cents( $row['wc_total'] ) !== $total ) {
			$changes['wc_total'] = $total;
		}
		$change = self::cents( $row['xero_total'] ) !== $total ? 'total' : 'none';
		if ( $row['wc_change'] !== $change || null !== $row['resolved_at'] ) {
			$changes = array_merge( $changes, array( 'wc_change' => $change ), self::unresolved() );
		}
		return $changes;
	}

	/**
	 * The columns that mark a change as not yet handled.
	 *
	 * @return array<string, null>
	 */
	private static function unresolved(): array {
		return array(
			'resolved_at' => null,
			'resolved_by' => null,
		);
	}

	/**
	 * Write the computed columns once; if the version moved, read again and retry once.
	 *
	 * @param array<string, mixed> $row     Record.
	 * @param callable             $compute Record to columns.
	 */
	private static function apply( array $row, callable $compute ): void {
		$changes = $compute( $row );
		if ( ! $changes || Ledger::write( (int) $row['id'], (int) $row['version'], $changes ) ) {
			return;
		}
		$fresh = Ledger::get( (int) $row['id'] );
		$again = $fresh ? $compute( $fresh ) : array();
		if ( $fresh && $again ) {
			Ledger::write( (int) $row['id'], (int) $fresh['version'], $again );
		}
	}

	/**
	 * An amount rounded to 2 decimals, as text.
	 *
	 * @param mixed $value Amount.
	 */
	private static function cents( $value ): string {
		return number_format( round( (float) $value, 2 ), 2, '.', '' );
	}

	/**
	 * The trigger status.
	 */
	private static function trigger(): string {
		return (string) Settings::get()['trigger_status'];
	}
}
