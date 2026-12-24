<?php
/**
 * The F4 order eligibility table as a pure decision (SPEC F4 *Eligibility*).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

use Performant\AccountingSync\Builder\CreditNoteBuilder;
use Performant\AccountingSync\Builder\InvoiceBuilder;
use Performant\AccountingSync\Builder\Money;
use Performant\AccountingSync\Xero\Lists;

/**
 * Decides; never writes and never calls out. The caller stores the answer through Ledger.
 */
final class Eligibility {

	/**
	 * The status and reason for an order, with its refreshed document fields. First matching row wins.
	 *
	 * @param int $order_id Order id.
	 * @return array{status:string,reason:?string,missing:string[],wc_total:string,doc_number:string,currency:string,doc_date:?string}
	 */
	public static function order( int $order_id ): array {
		$order = wc_get_order( $order_id );
		// A refund id gives a WC_Order_Refund, which is not an order of ours.
		if ( ! $order instanceof \WC_Order || 'trash' === $order->get_status() ) {
			return self::answer( null, 'skipped', 'deleted' );
		}
		$settings = Settings::get();
		if ( self::before_start( $order, (string) $settings['start_date'] ) ) {
			return self::answer( $order, 'skipped', 'before_start' );
		}
		if ( ! in_array( $order->get_status(), array( (string) $settings['trigger_status'], 'completed' ), true ) ) {
			return self::answer( $order, 'skipped', 'status_changed' );
		}
		$org = Lists::organisation();
		// No cached organisation: nothing can be sent without the lists, and Refresh from Xero re-evaluates.
		if ( null === $org || $order->get_currency() !== $org['base_currency'] ) {
			return self::answer( $order, 'skipped', 'currency' );
		}
		if ( 0 === Money::parse( $order->get_total() ) ) {
			return self::answer( $order, 'skipped', 'zero_total' );
		}
		$built = InvoiceBuilder::build( $order );
		if ( $built['missing'] ) {
			return self::answer( $order, 'needs_mapping', null, $built['missing'] );
		}
		if ( ! $built['equal'] ) {
			return self::answer( $order, 'needs_manual', 'total_differs' );
		}
		return self::answer( $order, 'waiting', null );
	}

	/**
	 * The status and reason for a refund (the F4 refund table), with its refreshed document fields. First matching row wins.
	 *
	 * @param int    $refund_id Refund id.
	 * @param string $tenant_id Xero tenant id of the order's record to look at.
	 * @return array{status:string,reason:?string,missing:string[],wc_total:string,doc_number:string,currency:string,doc_date:?string}
	 */
	public static function refund( int $refund_id, string $tenant_id ): array {
		$refund = wc_get_order( $refund_id );
		$order  = $refund instanceof \WC_Order_Refund ? wc_get_order( $refund->get_parent_id() ) : null;
		if ( ! $refund instanceof \WC_Order_Refund || ! $order instanceof \WC_Order || 'trash' === $order->get_status() ) {
			return self::answer( null, 'skipped', 'deleted' );
		}
		$start = (string) Settings::get()['start_date'];
		if ( self::before_start( $refund, $start ) ) {
			return self::answer( $refund, 'skipped', 'before_start' );
		}
		$record = Ledger::find( $tenant_id, 'order', $order->get_id() );
		$early  = self::order_gate( $order, $record, $start );
		if ( $early ) {
			return self::answer( $refund, $early[0], $early[1] );
		}
		if ( ! $refund->get_items( array( 'line_item', 'shipping', 'fee' ) ) ) {
			return self::answer( $refund, 'needs_manual', 'no_lines' );
		}
		$built = CreditNoteBuilder::build( $refund );
		if ( $built['missing'] ) {
			return self::answer( $refund, 'needs_mapping', null, $built['missing'] );
		}
		if ( ! $built['equal'] ) {
			return self::answer( $refund, 'needs_manual', 'total_differs' );
		}
		return self::answer( $refund, 'waiting', null );
	}

	/**
	 * Rows 3a to 5: what the order's record says about its refund. Null when the order is in Xero.
	 *
	 * @param \WC_Order                 $order  The refund's order.
	 * @param array<string, mixed>|null $record The order's record for the tenant.
	 * @param string                    $start  Start date, or ''.
	 * @return array{0:string,1:?string}|null
	 */
	private static function order_gate( \WC_Order $order, ?array $record, string $start ): ?array {
		if ( null === $record ) {
			$removed = (string) Settings::get()['removed_before'];
			if ( '' !== $removed && self::before_start( $order, $removed ) ) {
				return array( 'needs_manual', 'order_removed' );
			}
			if ( self::before_start( $order, $start ) ) {
				return array( 'skipped', 'order_skipped' );
			}
			return array( 'waiting_order', null );
		}
		if ( 'skipped' === $record['status'] ) {
			return array( 'skipped', 'order_skipped' );
		}
		if ( 'handled' === $record['status'] ) {
			return array( 'needs_manual', 'order_handled' );
		}
		if ( ! in_array( $record['status'], array( 'created', 'created_mismatch', 'found_existing' ), true ) ) {
			return array( 'waiting_order', null );
		}
		return null;
	}

	/**
	 * Row 2: created before 00:00 of the start date in the site's time zone. An empty start date never matches.
	 *
	 * @param \WC_Abstract_Order $order      Order or refund.
	 * @param string             $start_date Y-m-d, or ''.
	 */
	private static function before_start( \WC_Abstract_Order $order, string $start_date ): bool {
		$created = $order->get_date_created();
		if ( '' === $start_date || ! $created ) {
			return false;
		}
		$start = \DateTimeImmutable::createFromFormat( '!Y-m-d', $start_date, wp_timezone() );
		return $start && $created->getTimestamp() < $start->getTimestamp();
	}

	/**
	 * The answer with the document fields read from the order (empty for a deleted one).
	 *
	 * @param \WC_Abstract_Order|null $order   Order or refund, or null when it no longer exists.
	 * @param string                  $status  Status.
	 * @param string|null             $reason  Reason.
	 * @param string[]                $missing Mapping entries that are missing.
	 * @return array{status:string,reason:?string,missing:string[],wc_total:string,doc_number:string,currency:string,doc_date:?string}
	 */
	private static function answer( ?\WC_Abstract_Order $order, string $status, ?string $reason, array $missing = array() ): array {
		$created = $order ? $order->get_date_created() : null;
		$refund  = $order instanceof \WC_Order_Refund;
		$total   = 0;
		if ( $order instanceof \WC_Order_Refund ) {
			$total = $order->get_amount();
		} elseif ( $order instanceof \WC_Order ) {
			$total = $order->get_total();
		}
		return array(
			'status'     => $status,
			'reason'     => $reason,
			'missing'    => $missing,
			'wc_total'   => Money::format( $order ? Money::parse( $total ) : 0, 4 ),
			'doc_number' => $order ? ( $refund ? (string) $order->get_id() : (string) $order->get_order_number() ) : '',
			'currency'   => $order ? (string) $order->get_currency() : '',
			'doc_date'   => $created ? gmdate( 'Y-m-d H:i:s', $created->getTimestamp() ) : null,
		);
	}
}
