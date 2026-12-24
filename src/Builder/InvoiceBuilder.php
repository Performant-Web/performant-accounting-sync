<?php
/**
 * An order to the exact draft invoice body and its totals (SPEC F3 rules 1 to 5 and 7).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Builder;

use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;

/**
 * Builds; never calls out or writes. Amounts are integer ten-thousandths of the currency unit,
 * so no float ever touches money; the body carries them as decimal strings.
 */
final class InvoiceBuilder {

	/** The query the caller sends with the create (unit amounts at 4 decimals). */
	public const QUERY = array( 'unitdp' => 4 );

	private const MAX_DESCRIPTION = 4000;

	/**
	 * Build the invoice for an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{body:array<string,mixed>,lines:array<int,array<string,mixed>>,total:int,order_total:int,equal:bool,missing:string[]}
	 */
	public static function build( \WC_Order $order ): array {
		$lines = array();
		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			$lines[] = self::line( $item );
		}
		$lines = self::one_cent_rule( $lines, self::round2( Money::parse( $order->get_total_tax() ) ) );

		$total = 0;
		$items = array();
		$out   = array();
		foreach ( $lines as $line ) {
			$total  += self::round2( Money::times( $line['qty'], $line['unit'] ) ) + $line['tax'];
			$body    = self::body_line( $line );
			$items[] = $body;
			$out[]   = $body + array( 'tax_set' => $line['set'] );
		}
		$order_total = self::round2( Money::parse( $order->get_total() ) );
		$date        = self::date( $order );

		return array(
			'body'        => array(
				'Type'            => 'ACCREC',
				'Status'          => 'DRAFT',
				'Date'            => $date,
				'DueDate'         => $date,
				'Reference'       => Ledger::reference( $order ),
				'CurrencyCode'    => $order->get_currency(),
				'LineAmountTypes' => 'Exclusive',
				'LineItems'       => $items,
			),
			'lines'       => $out,
			'total'       => $total,
			'order_total' => $order_total,
			'equal'       => $total === $order_total,
			'missing'     => Mapping::missing( $order ),
		);
	}

	/**
	 * One line of any kind, amounts as integers (rules 1 to 3).
	 *
	 * @internal Shared with CreditNoteBuilder.
	 *
	 * @param \WC_Order_Item $item Product, shipping or fee item.
	 * @return array<string, mixed>
	 */
	public static function line( \WC_Order_Item $item ): array {
		$set      = Mapping::tax_set( $item );
		$settings = Settings::get();
		$line     = array(
			'qty'     => 10000,
			'unit_dp' => 2,
			'set'     => $set,
			'tax'     => self::round2( Money::parse( $item->get_total_tax() ) ),
		);
		if ( $item instanceof \WC_Order_Item_Product ) {
			return self::product_line( $item, $line + array( 'account' => (string) $settings['account_sales'] ) );
		}
		if ( $item instanceof \WC_Order_Item_Shipping ) {
			$line['description'] = 'Shipping: ' . $item->get_method_title();
			$line['account']     = (string) $settings['account_shipping'];
		} else {
			$line['description'] = (string) $item->get_name();
			$line['account']     = (string) $settings['account_fees'];
		}
		$line['description'] = self::filtered( $line['description'], $item );
		$line['unit']        = self::round2( Money::parse( $item->get_total() ) );
		return $line;
	}

	/**
	 * Rule 1: quantity and a 4-decimal unit amount, or quantity 1 when they don't multiply back.
	 *
	 * @param \WC_Order_Item_Product $item Item.
	 * @param array<string, mixed>   $line Line so far.
	 * @return array<string, mixed>
	 */
	private static function product_line( \WC_Order_Item_Product $item, array $line ): array {
		$description = self::filtered( Description::for_item( $item ), $item );
		$qty         = Money::parse( $item->get_quantity() );
		$total       = Money::parse( $item->get_total() );
		$unit        = 0 === $qty ? $total : Money::divide( $total, $qty );
		if ( 0 !== $qty && self::round2( Money::times( $qty, $unit ) ) === self::round2( $total ) ) {
			return array(
				'description' => $description,
				'qty'         => $qty,
				'unit'        => $unit,
				'unit_dp'     => 4,
			) + $line;
		}
		$suffix = ' × ' . Money::format_quantity( $qty );
		return array(
			'description' => mb_substr( $description, 0, self::MAX_DESCRIPTION - mb_strlen( $suffix ) ) . $suffix,
			'qty'         => 10000,
			'unit'        => self::round2( $total ),
		) + $line;
	}

	/**
	 * Rule 4: a difference of at most one cent per taxed line goes to the line with the most tax.
	 *
	 * @internal Shared with CreditNoteBuilder.
	 *
	 * @param array<int, array<string, mixed>> $lines     Lines.
	 * @param int                              $order_tax round2( order total tax ).
	 * @return array<int, array<string, mixed>>
	 */
	public static function one_cent_rule( array $lines, int $order_tax ): array {
		$sum     = 0;
		$taxed   = 0;
		$largest = null;
		foreach ( $lines as $i => $line ) {
			$sum += $line['tax'];
			if ( '' !== $line['set'] ) {
				++$taxed;
			}
			if ( null === $largest || $line['tax'] > $lines[ $largest ]['tax'] ) {
				$largest = $i;
			}
		}
		$diff = $order_tax - $sum;
		if ( 0 !== $diff && null !== $largest && abs( $diff ) <= 100 * $taxed ) {
			$lines[ $largest ]['tax'] += $diff;
		}
		return $lines;
	}

	/**
	 * The §13 fields of one line; nothing else.
	 *
	 * @internal Shared with CreditNoteBuilder.
	 *
	 * @param array<string, mixed> $line Line.
	 * @return array<string, string>
	 */
	public static function body_line( array $line ): array {
		return array(
			'Description' => $line['description'],
			'Quantity'    => Money::format_quantity( $line['qty'] ),
			'UnitAmount'  => Money::format( $line['unit'], $line['unit_dp'] ),
			'AccountCode' => $line['account'],
			'TaxType'     => Mapping::rate_for( $line['set'] ),
			'TaxAmount'   => Money::format( $line['tax'], 2 ),
		);
	}

	/**
	 * The description after the public filter, as a string of at most 4,000 characters.
	 *
	 * @param string         $description Built description.
	 * @param \WC_Order_Item $item        Item.
	 */
	private static function filtered( string $description, \WC_Order_Item $item ): string {
		$filtered = apply_filters( 'perfacct_line_description', $description, $item );
		if ( is_string( $filtered ) || is_numeric( $filtered ) ) {
			$description = (string) $filtered;
		}
		return mb_substr( $description, 0, self::MAX_DESCRIPTION );
	}

	/**
	 * Rule 7: the order's created date in the site's time zone.
	 *
	 * @internal Shared with CreditNoteBuilder.
	 *
	 * @param \WC_Abstract_Order $order Order or refund.
	 */
	public static function date( \WC_Abstract_Order $order ): string {
		$created = $order->get_date_created();
		if ( ! $created ) {
			return current_time( 'Y-m-d' );
		}
		$local = clone $created;
		return $local->setTimezone( wp_timezone() )->format( 'Y-m-d' );
	}

	/**
	 * Round ten-thousandths to whole cents, half away from zero.
	 *
	 * @internal Shared with CreditNoteBuilder.
	 *
	 * @param int $amount Ten-thousandths.
	 */
	public static function round2( int $amount ): int {
		return Money::divide( $amount, 100, 1 ) * 100;
	}
}
