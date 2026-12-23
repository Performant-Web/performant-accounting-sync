<?php
/**
 * The F4 order eligibility table as a pure decision (SPEC F4 *Eligibility*).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

use Performant\AccountingSync\Builder\InvoiceBuilder;
use Performant\AccountingSync\Builder\Money;
use Performant\AccountingSync\Xero\Lists;

/**
 * Decides; never writes and never calls out. The caller stores the answer through Ledger.
 * The refund table comes with refunds (F6).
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
	 * Row 2: created before 00:00 of the start date in the site's time zone. An empty start date never matches.
	 *
	 * @param \WC_Order $order      Order.
	 * @param string    $start_date Y-m-d, or ''.
	 */
	private static function before_start( \WC_Order $order, string $start_date ): bool {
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
	 * @param \WC_Order|null $order   Order, or null when it no longer exists.
	 * @param string         $status  Status.
	 * @param string|null    $reason  Reason.
	 * @param string[]       $missing Mapping entries that are missing.
	 * @return array{status:string,reason:?string,missing:string[],wc_total:string,doc_number:string,currency:string,doc_date:?string}
	 */
	private static function answer( ?\WC_Order $order, string $status, ?string $reason, array $missing = array() ): array {
		$created = $order ? $order->get_date_created() : null;
		return array(
			'status'     => $status,
			'reason'     => $reason,
			'missing'    => $missing,
			'wc_total'   => Money::format( $order ? Money::parse( $order->get_total() ) : 0, 4 ),
			'doc_number' => $order ? (string) $order->get_order_number() : '',
			'currency'   => $order ? (string) $order->get_currency() : '',
			'doc_date'   => $created ? gmdate( 'Y-m-d H:i:s', $created->getTimestamp() ) : null,
		);
	}
}
