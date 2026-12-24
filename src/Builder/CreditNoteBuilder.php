<?php
/**
 * A refund to the exact draft credit note body and its totals (SPEC F6).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Builder;

use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Mapping;

/**
 * Builds; never calls out or writes. Lines are built as in F3 rules 1 to 4, then made positive.
 */
final class CreditNoteBuilder {

	/** The query the caller sends with the create (unit amounts at 4 decimals). */
	public const QUERY = InvoiceBuilder::QUERY;

	/**
	 * Build the credit note for a refund. The caller adds the contact.
	 *
	 * @param \WC_Order_Refund $refund Refund.
	 * @return array{body:array<string,mixed>,lines:array<int,array<string,mixed>>,total:int,refund_total:int,equal:bool,missing:string[]}
	 */
	public static function build( \WC_Order_Refund $refund ): array {
		$lines = array();
		foreach ( $refund->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			if ( 0 === Money::parse( $item->get_total() ) && 0 === Money::parse( $item->get_total_tax() ) ) {
				continue;
			}
			$lines[] = self::positive( InvoiceBuilder::line( $item ), $item );
		}
		$lines = InvoiceBuilder::one_cent_rule( $lines, InvoiceBuilder::round2( abs( Money::parse( $refund->get_total_tax() ) ) ) );

		$total = 0;
		$items = array();
		$out   = array();
		foreach ( $lines as $line ) {
			$total  += InvoiceBuilder::round2( Money::times( $line['qty'], $line['unit'] ) ) + $line['tax'];
			$body    = InvoiceBuilder::body_line( $line );
			$items[] = $body;
			$out[]   = $body + array( 'tax_set' => $line['set'] );
		}
		$refund_total = InvoiceBuilder::round2( Money::parse( $refund->get_amount() ) );

		return array(
			'body'         => array(
				'Type'            => 'ACCRECCREDIT',
				'Status'          => 'DRAFT',
				'Date'            => InvoiceBuilder::date( $refund ),
				'Reference'       => Ledger::reference( $refund ),
				'CurrencyCode'    => $refund->get_currency(),
				'LineAmountTypes' => 'Exclusive',
				'LineItems'       => $items,
			),
			'lines'        => $out,
			'total'        => $total,
			'refund_total' => $refund_total,
			'equal'        => array() !== $items && $total === $refund_total,
			'missing'      => Mapping::missing( $refund ),
		);
	}

	/**
	 * Quantity, unit amount and tax as absolute values; an amount-only product refund is quantity 1.
	 *
	 * @param array<string, mixed> $line Line from InvoiceBuilder::line().
	 * @param \WC_Order_Item       $item The refund item.
	 * @return array<string, mixed>
	 */
	private static function positive( array $line, \WC_Order_Item $item ): array {
		if ( $item instanceof \WC_Order_Item_Product && 0 === Money::parse( $item->get_quantity() ) ) {
			$suffix = ' × ' . Money::format_quantity( 0 );
			if ( substr( $line['description'], -strlen( $suffix ) ) === $suffix ) {
				$line['description'] = substr( $line['description'], 0, -strlen( $suffix ) );
			}
			$line['qty']     = 10000;
			$line['unit']    = InvoiceBuilder::round2( abs( Money::parse( $item->get_total() ) ) );
			$line['unit_dp'] = 2;
		}
		$line['qty']  = abs( $line['qty'] );
		$line['unit'] = abs( $line['unit'] );
		$line['tax']  = abs( $line['tax'] );
		return $line;
	}
}
