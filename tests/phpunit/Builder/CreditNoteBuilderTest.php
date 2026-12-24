<?php
/**
 * CreditNoteBuilder tests: SPEC F6.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Builder;

use Performant\AccountingSync\Builder\CreditNoteBuilder;

require_once __DIR__ . '/BuilderCase.php';

/**
 * Covers CreditNoteBuilder::build().
 */
class CreditNoteBuilderTest extends BuilderCase {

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

	/**
	 * A saved refund with the given items.
	 *
	 * @param \WC_Order        $order  Parent.
	 * @param \WC_Order_Item[] $items  Items.
	 * @param string           $amount Refund amount.
	 * @param string           $tax    Refund total tax (positive).
	 */
	private function refund( \WC_Order $order, array $items, string $amount, string $tax ): \WC_Order_Refund {
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $order->get_id() );
		$refund->set_currency( 'CAD' );
		foreach ( $items as $item ) {
			$refund->add_item( $item );
		}
		$refund->set_amount( $amount );
		$refund->set_cart_tax( '-' . $tax );
		$refund->set_shipping_tax( '0' );
		$refund->save();
		return $refund;
	}

	private function mug_refund_item( string $qty, string $total, array $taxes, int $product_id = 0 ): \WC_Order_Item_Product {
		$item = $this->product_item( 'Blue Mug', 0, $total, $taxes, $product_id );
		$item->set_quantity( $qty );
		return $item;
	}

	private function product_id( \WC_Order $order ): int {
		foreach ( $order->get_items() as $item ) {
			return $item->get_product_id();
		}
		return 0;
	}

	public function test_refund_of_one_mug(): void {
		$order  = $this->mug_order();
		$refund = $this->refund( $order, array( $this->mug_refund_item( '-1', '-12', array( 4 => '-1.56' ), $this->product_id( $order ) ) ), '13.56', '1.56' );
		$out    = CreditNoteBuilder::build( $refund );
		$body   = $out['body'];

		$this->assertSame( 'ACCRECCREDIT', $body['Type'] );
		$this->assertSame( 'DRAFT', $body['Status'] );
		$this->assertSame( 'WC-' . $order->get_order_number() . ' R [9f8e7d6c-r' . $refund->get_id() . ']', $body['Reference'] );
		$this->assertSame( $refund->get_date_created()->setTimezone( wp_timezone() )->format( 'Y-m-d' ), $body['Date'] );
		$this->assertSame(
			array(
				array(
					'Description' => 'Blue Mug (MUG-1)',
					'Quantity'    => '1',
					'UnitAmount'  => '12.0000',
					'AccountCode' => '200',
					'TaxType'     => 'OUTPUT',
					'TaxAmount'   => '1.56',
				),
			),
			$body['LineItems']
		);
		$this->assertSame( 135600, $out['total'] );
		$this->assertSame( 135600, $out['refund_total'] );
		$this->assertTrue( $out['equal'] );
		foreach ( array( 'Contact', 'DueDate', 'Payments', 'Allocations' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $body );
		}
		$this->assertSame( array( 'unitdp' => 4 ), CreditNoteBuilder::QUERY );
	}

	public function test_shipping_only(): void {
		$order = $this->mug_order();
		$ship  = new \WC_Order_Item_Shipping();
		$ship->set_method_title( 'Flat rate' );
		$ship->set_total( '-10.00' );
		$ship->set_taxes( array( 'total' => array( 4 => '-1.30' ) ) );
		$out = CreditNoteBuilder::build( $this->refund( $order, array( $ship ), '11.30', '1.30' ) );

		$this->assertSame(
			array(
				array(
					'Description' => 'Shipping: Flat rate',
					'Quantity'    => '1',
					'UnitAmount'  => '10.00',
					'AccountCode' => '260',
					'TaxType'     => 'OUTPUT',
					'TaxAmount'   => '1.30',
				),
			),
			$out['body']['LineItems']
		);
		$this->assertTrue( $out['equal'] );
	}

	public function test_amount_only_line(): void {
		$order = $this->mug_order();
		$item  = $this->mug_refund_item( '0', '-6.00', array(), $this->product_id( $order ) );
		$out   = CreditNoteBuilder::build( $this->refund( $order, array( $item ), '6.00', '0' ) );

		$this->assertCount( 1, $out['body']['LineItems'] );
		$line = $out['body']['LineItems'][0];
		$this->assertSame( '1', $line['Quantity'] );
		$this->assertSame( '6.00', $line['UnitAmount'] );
		$this->assertStringNotContainsString( ' × ', $line['Description'] );
		$this->assertTrue( $out['equal'] );
	}

	public function test_no_lines(): void {
		$out = CreditNoteBuilder::build( $this->refund( $this->mug_order(), array(), '5.00', '0' ) );
		$this->assertSame( array(), $out['lines'] );
		$this->assertSame( array(), $out['body']['LineItems'] );
		$this->assertFalse( $out['equal'] );
	}

	public function test_refund_amount_differs(): void {
		$order = $this->mug_order();
		$item  = $this->mug_refund_item( '-1', '-12', array( 4 => '-1.56' ), $this->product_id( $order ) );
		$out   = CreditNoteBuilder::build( $this->refund( $order, array( $item ), '20.00', '1.56' ) );
		$this->assertSame( 135600, $out['total'] );
		$this->assertSame( 200000, $out['refund_total'] );
		$this->assertFalse( $out['equal'] );
	}

	public function test_one_cent_rule(): void {
		$order = $this->mug_order();
		$pid   = $this->product_id( $order );
		$a     = $this->mug_refund_item( '-1', '-10', array( 4 => '-1.555' ), $pid );
		$b     = $this->mug_refund_item( '-1', '-20', array( 4 => '-2.445' ), $pid );
		$out   = CreditNoteBuilder::build( $this->refund( $order, array( $a, $b ), '34.00', '4.00' ) );
		$this->assertSame( '1.56', $out['body']['LineItems'][0]['TaxAmount'] );
		$this->assertSame( '2.44', $out['body']['LineItems'][1]['TaxAmount'] );
	}

	public function test_unmapped_tax_set_is_missing(): void {
		$order = $this->mug_order();
		$item  = $this->mug_refund_item( '-1', '-12', array( 9 => '-1.56' ), $this->product_id( $order ) );
		$out   = CreditNoteBuilder::build( $this->refund( $order, array( $item ), '13.56', '1.56' ) );
		$this->assertNotSame( array(), $out['missing'] );
	}
}
