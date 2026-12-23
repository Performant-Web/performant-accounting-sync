<?php
/**
 * The whitelist: every body holds only the §13 fields, and every create is a draft (Must never 4, 7).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Builder;

use Performant\AccountingSync\Builder\InvoiceBuilder;

require_once __DIR__ . '/BuilderCase.php';

/**
 * Covers the shape of what the builders return.
 */
class BuilderTest extends BuilderCase {

	private const INVOICE_KEYS = array(
		'Type',
		'Status',
		'Date',
		'DueDate',
		'Reference',
		'CurrencyCode',
		'LineAmountTypes',
		'LineItems',
		'LineItems.Description',
		'LineItems.Quantity',
		'LineItems.UnitAmount',
		'LineItems.AccountCode',
		'LineItems.TaxType',
		'LineItems.TaxAmount',
	);

	/**
	 * Every key path in a body, list indexes left out.
	 *
	 * @param array<mixed> $data   Body.
	 * @param string       $prefix Path so far.
	 * @return string[]
	 */
	private function paths( array $data, string $prefix = '' ): array {
		$out = array();
		foreach ( $data as $key => $value ) {
			$path = is_int( $key ) ? rtrim( $prefix, '.' ) : $prefix . $key;
			if ( ! is_int( $key ) ) {
				$out[] = $path;
			}
			if ( is_array( $value ) ) {
				$out = array_merge( $out, $this->paths( $value, '' === $path ? '' : $path . '.' ) );
			}
		}
		return array_values( array_unique( $out ) );
	}

	private function mixed_order(): \WC_Order {
		$ship = new \WC_Order_Item_Shipping();
		$ship->set_method_title( 'Flat rate' );
		$ship->set_total( '5' );
		$ship->set_taxes( array( 'total' => array( 4 => '0.65' ) ) );
		return $this->order(
			array(
				$this->product_item( 'Thing', 2, '10', array( 4 => '1.30' ) ),
				$ship,
				$this->fee( 'Wrap', '1' ),
			),
			'1.95',
			'17.95'
		);
	}

	public function test_invoice_body_is_only_the_whitelist_and_a_draft(): void {
		$body = InvoiceBuilder::build( $this->mixed_order() )['body'];
		$this->assertSame( array(), array_diff( $this->paths( $body ), self::INVOICE_KEYS ) );
		$this->assertSame( 'DRAFT', $body['Status'] );
	}

	public function test_description_filter_changes_only_the_description(): void {
		$order  = $this->mixed_order();
		$before = InvoiceBuilder::build( $order )['body'];
		$filter = static function ( $description ) {
			return array( 'injected' => $description );
		};
		add_filter(
			'perfacct_line_description',
			static function ( $description ) {
				return 'Changed ' . $description;
			}
		);
		$after = InvoiceBuilder::build( $order )['body'];
		remove_all_filters( 'perfacct_line_description' );

		$this->assertSame( 'Changed Thing', $after['LineItems'][0]['Description'] );
		foreach ( $before['LineItems'] as $i => $line ) {
			unset( $line['Description'], $after['LineItems'][ $i ]['Description'] );
			$this->assertSame( $line, $after['LineItems'][ $i ] );
		}
		unset( $before['LineItems'], $after['LineItems'] );
		$this->assertSame( $before, $after );

		add_filter( 'perfacct_line_description', $filter );
		$odd = InvoiceBuilder::build( $order )['body'];
		remove_all_filters( 'perfacct_line_description' );
		$this->assertSame( array(), array_diff( $this->paths( $odd ), self::INVOICE_KEYS ) );
	}
}
