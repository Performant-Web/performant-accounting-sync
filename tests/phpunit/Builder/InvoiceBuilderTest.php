<?php
/**
 * InvoiceBuilder tests: SPEC F3 rules 1 to 5 and 7, and the §12 edge cases.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Builder;

use Performant\AccountingSync\Builder\InvoiceBuilder;

require_once __DIR__ . '/BuilderCase.php';

/**
 * Covers InvoiceBuilder::build().
 */
class InvoiceBuilderTest extends BuilderCase {

	private function mug_order(): \WC_Order {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Blue Mug' );
		$product->set_sku( 'MUG-1' );
		$product->set_regular_price( '12' );
		$product->save();
		$ship = new \WC_Order_Item_Shipping();
		$ship->set_method_title( 'Flat rate' );
		$ship->set_total( '10.00' );
		$ship->set_taxes( array( 'total' => array( 4 => '1.30' ) ) );
		$order = $this->order(
			array(
				$this->product_item( 'Blue Mug', 3, '36', array( 4 => '4.68' ), $product->get_id() ),
				$ship,
			),
			'4.68',
			'51.98'
		);
		$order->set_shipping_tax( '1.30' );
		$order->save();
		return $order;
	}

	public function test_order_1001(): void {
		$order = $this->mug_order();
		$out   = InvoiceBuilder::build( $order );
		$body  = $out['body'];

		$this->assertSame( 'ACCREC', $body['Type'] );
		$this->assertSame( 'DRAFT', $body['Status'] );
		$this->assertSame( 'Exclusive', $body['LineAmountTypes'] );
		$this->assertSame( 'CAD', $body['CurrencyCode'] );
		$this->assertSame( 'WC-' . $order->get_order_number() . ' [9f8e7d6c-o' . $order->get_id() . ']', $body['Reference'] );
		$date = $order->get_date_created()->setTimezone( wp_timezone() )->format( 'Y-m-d' );
		$this->assertSame( $date, $body['Date'] );
		$this->assertSame( $date, $body['DueDate'] );
		$this->assertSame(
			array(
				array(
					'Description' => 'Blue Mug (MUG-1)',
					'Quantity'    => '3',
					'UnitAmount'  => '12.0000',
					'AccountCode' => '200',
					'TaxType'     => 'OUTPUT',
					'TaxAmount'   => '4.68',
				),
				array(
					'Description' => 'Shipping: Flat rate',
					'Quantity'    => '1',
					'UnitAmount'  => '10.00',
					'AccountCode' => '260',
					'TaxType'     => 'OUTPUT',
					'TaxAmount'   => '1.30',
				),
			),
			$body['LineItems']
		);
		$this->assertSame( '4', $out['lines'][0]['tax_set'] );
		$this->assertSame( 519800, $out['total'] );
		$this->assertSame( 519800, $out['order_total'] );
		$this->assertTrue( $out['equal'] );
		$this->assertSame( array(), $out['missing'] );
		$this->assertSame( array( 'unitdp' => 4 ), InvoiceBuilder::QUERY );
	}

	public function test_quantity_that_does_not_divide(): void {
		$order = $this->order( array( $this->product_item( 'Sticker', 300, '1.00', array() ) ), '0', '1.00' );
		$line  = InvoiceBuilder::build( $order )['body']['LineItems'][0];
		$this->assertSame( '1', $line['Quantity'] );
		$this->assertSame( '1.00', $line['UnitAmount'] );
		$this->assertSame( 'Sticker × 300', $line['Description'] );
		$this->assertSame( 'NONE', $line['TaxType'] );
	}

	public function test_one_cent_rule_adjusts(): void {
		$order = $this->order(
			array(
				$this->product_item( 'A', 1, '10', array( 4 => '1.555' ) ),
				$this->product_item( 'B', 1, '20', array( 4 => '2.445' ) ),
			),
			'4.00',
			'34.00'
		);
		$out   = InvoiceBuilder::build( $order );
		$lines = $out['body']['LineItems'];
		$this->assertSame( '1.56', $lines[0]['TaxAmount'] );
		$this->assertSame( '2.44', $lines[1]['TaxAmount'] );
		$this->assertTrue( $out['equal'] );
	}

	public function test_one_cent_rule_leaves_larger_differences(): void {
		$order = $this->order(
			array(
				$this->product_item( 'A', 1, '10', array( 4 => '1.00' ) ),
				$this->product_item( 'B', 1, '20', array( 4 => '1.00' ) ),
			),
			'2.05',
			'32.05'
		);
		$out   = InvoiceBuilder::build( $order );
		$lines = $out['body']['LineItems'];
		$this->assertSame( '1.00', $lines[0]['TaxAmount'] );
		$this->assertSame( '1.00', $lines[1]['TaxAmount'] );
		$this->assertSame( 320000, $out['total'] );
		$this->assertSame( 320500, $out['order_total'] );
		$this->assertFalse( $out['equal'] );
	}

	public function test_variation_description(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'T-shirt' );
		$attr = new \WC_Product_Attribute();
		$attr->set_name( 'Size' );
		$attr->set_options( array( 'L', 'M' ) );
		$attr->set_variation( true );
		$parent->set_attributes( array( $attr ) );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_attributes( array( 'size' => 'L' ) );
		$variation->set_regular_price( '20' );
		$variation->save();

		$item = $this->product_item( 'T-shirt - L', 1, '20', array(), $parent->get_id() );
		$item->set_variation_id( $variation->get_id() );
		$item->add_meta_data( 'size', 'L' );
		$order = $this->order( array( $item ), '0', '20' );

		$this->assertSame( 'T-shirt, Size: L', InvoiceBuilder::build( $order )['body']['LineItems'][0]['Description'] );
	}

	public function test_fee_only(): void {
		$order = $this->order( array( $this->fee( 'Gift wrap', '5.00' ) ), '0', '5.00' );
		$out   = InvoiceBuilder::build( $order );
		$this->assertCount( 1, $out['body']['LineItems'] );
		$line = $out['body']['LineItems'][0];
		$this->assertSame( 'Gift wrap', $line['Description'] );
		$this->assertSame( '270', $line['AccountCode'] );
		$this->assertSame( '5.00', $line['UnitAmount'] );
		$this->assertTrue( $out['equal'] );
	}

	public function test_negative_fee(): void {
		$order = $this->order(
			array(
				$this->product_item( 'Thing', 1, '10', array() ),
				$this->fee( 'Discount', '-2.50' ),
			),
			'0',
			'7.50'
		);
		$out   = InvoiceBuilder::build( $order );
		$this->assertSame( '-2.50', $out['body']['LineItems'][1]['UnitAmount'] );
		$this->assertSame( 75000, $out['total'] );
		$this->assertTrue( $out['equal'] );
	}

	public function test_renamed_and_deleted_products(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Old name' );
		$product->set_sku( 'OLD-1' );
		$product->save();
		$order = $this->order( array( $this->product_item( 'Old name', 1, '10', array(), $product->get_id() ) ), '0', '10' );

		$product->set_name( 'New name' );
		$product->save();
		$this->assertSame( 'Old name (OLD-1)', InvoiceBuilder::build( $order )['body']['LineItems'][0]['Description'] );

		$product->delete( true );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'Old name', InvoiceBuilder::build( $order )['body']['LineItems'][0]['Description'] );
	}

	public function test_unmapped_tax_set_is_missing(): void {
		$order = $this->order( array( $this->product_item( 'A', 1, '10', array( 9 => '1.00' ) ) ), '1.00', '11.00' );
		$out   = InvoiceBuilder::build( $order );
		$this->assertContains( 'tax:9', $out['missing'] );
		$this->assertSame( '', $out['body']['LineItems'][0]['TaxType'] );
	}
}
