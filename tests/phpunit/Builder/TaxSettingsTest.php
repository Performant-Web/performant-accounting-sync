<?php
/**
 * The tax settings matrix (SPEC §11): round at subtotal and prices with tax, each on and off.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Builder;

use Performant\AccountingSync\Builder\CreditNoteBuilder;
use Performant\AccountingSync\Builder\InvoiceBuilder;
use Performant\AccountingSync\Eligibility;
use Performant\AccountingSync\Settings;

require_once __DIR__ . '/BuilderCase.php';

/**
 * Orders are made by WooCommerce's own calculate_totals(), as a checkout would.
 */
class TaxSettingsTest extends BuilderCase {

	/**
	 * The 13 % rate.
	 *
	 * @var int
	 */
	private $rate_13 = 0;

	/**
	 * The 5 % rate, reduced-rate class.
	 *
	 * @var int
	 */
	private $rate_5 = 0;

	/**
	 * The 6 % rate, reduced-rate class, next priority so both apply.
	 *
	 * @var int
	 */
	private $rate_6 = 0;

	public function set_up(): void {
		parent::set_up();
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'billing' );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );
		update_option( 'woocommerce_currency', 'CAD' );
		$this->rate_13 = $this->insert_rate( '13.0000', 'GST+', '', 1 );
		$this->rate_5  = $this->insert_rate( '5.0000', 'Five', 'reduced-rate', 1 );
		$this->rate_6  = $this->insert_rate( '6.0000', 'Six', 'reduced-rate', 2 );
		$lists         = (array) Settings::cache()['lists'];

		$lists['organisation'] = array(
			'name'          => 'Lab Co',
			'base_currency' => 'CAD',
		);
		Settings::update_cache( array( 'lists' => $lists ) );
		Settings::update(
			array(
				'tax_map' => array(
					(string) $this->rate_13             => 'OUTPUT',
					$this->rate_5 . '+' . $this->rate_6 => 'OUTPUT',
				),
			)
		);
	}

	private function insert_rate( string $percent, string $name, string $tax_class, int $priority ): int {
		return (int) \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'CA',
				'tax_rate'          => $percent,
				'tax_rate_name'     => $name,
				'tax_rate_priority' => $priority,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_class'    => $tax_class,
			)
		);
	}

	/**
	 * The four combinations: round at subtotal, prices include tax.
	 *
	 * @return array<string, array{0:string,1:string}>
	 */
	public static function settings(): array {
		return array(
			'subtotal off, prices without tax' => array( 'no', 'no' ),
			'subtotal on, prices without tax'  => array( 'yes', 'no' ),
			'subtotal off, prices with tax'    => array( 'no', 'yes' ),
			'subtotal on, prices with tax'     => array( 'yes', 'yes' ),
		);
	}

	private function apply( string $round, string $inclusive ): void {
		update_option( 'woocommerce_tax_round_at_subtotal', $round );
		update_option( 'woocommerce_prices_include_tax', $inclusive );
	}

	/**
	 * A saved, completed order whose taxes WooCommerce computed.
	 *
	 * @param string $tax_class Tax class of the product.
	 * @param string $price    Unit price without tax.
	 * @param int    $qty      Quantity.
	 * @param bool   $shipping Whether to add 10.00 of shipping.
	 * @param string $inclusive 'yes' or 'no': the order's prices-include-tax.
	 */
	private function wc_order( string $tax_class, string $price, int $qty, bool $shipping, string $inclusive ): \WC_Order {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Blue Mug' );
		$product->set_sku( 'MUG-1' );
		$product->set_regular_price( $price );
		$product->set_tax_class( $tax_class );
		$product->save();

		$order = new \WC_Order();
		$order->set_currency( 'CAD' );
		$order->set_prices_include_tax( 'yes' === $inclusive );
		$order->set_billing_country( 'CA' );
		$order->set_shipping_country( 'CA' );
		$amount = (string) ( (float) $price * $qty );
		$order->add_product(
			$product,
			$qty,
			array(
				'subtotal' => $amount,
				'total'    => $amount,
			)
		);
		if ( $shipping ) {
			$ship = new \WC_Order_Item_Shipping();
			$ship->set_method_title( 'Flat rate' );
			$ship->set_total( '10.00' );
			$order->add_item( $ship );
		}
		$order->calculate_totals( true );
		$order->set_status( 'completed' );
		$order->save();
		return $order;
	}

	/**
	 * Entry total equals the order total (waiting), or it differs (needs_manual, total_differs).
	 *
	 * @param array<string, mixed> $built Builder result.
	 * @param \WC_Order            $order Order.
	 */
	private function assert_totals_rule( array $built, \WC_Order $order ): void {
		$this->assertSame( InvoiceBuilder::round2( (int) round( (float) $order->get_total() * 10000 ) ), $built['order_total'] );
		$answer = Eligibility::order( $order->get_id() );
		if ( $built['equal'] ) {
			$this->assertSame( array( 'waiting', null ), array( $answer['status'], $answer['reason'] ) );
			return;
		}
		$this->assertSame( array( 'needs_manual', 'total_differs' ), array( $answer['status'], $answer['reason'] ) );
	}

	/**
	 * One run per combination.
	 *
	 * @dataProvider settings
	 * @param string $round     Round at subtotal.
	 * @param string $inclusive Prices include tax.
	 */
	public function test_order_a_is_51_98( string $round, string $inclusive ): void {
		$this->apply( $round, $inclusive );
		$order = $this->wc_order( '', '12', 3, true, $inclusive );
		$out   = InvoiceBuilder::build( $order );

		$this->assertSame( '51.98', (string) $order->get_total(), 'WooCommerce total for ' . $round . '/' . $inclusive );
		$this->assertSame( 'Exclusive', $out['body']['LineAmountTypes'] );
		$this->assertCount( 2, $out['body']['LineItems'] );
		foreach ( $out['body']['LineItems'] as $i => $line ) {
			$this->assertSame( 'OUTPUT', $line['TaxType'] );
			$this->assertSame( (string) $this->rate_13, $out['lines'][ $i ]['tax_set'] );
		}
		$this->assertSame( 519800, $out['total'] );
		$this->assertSame( 519800, $out['order_total'] );
		$this->assertTrue( $out['equal'] );
		$this->assertSame( array( 'waiting', null ), array( Eligibility::order( $order->get_id() )['status'], Eligibility::order( $order->get_id() )['reason'] ) );
	}

	/**
	 * One run per combination.
	 *
	 * @dataProvider settings
	 * @param string $round     Round at subtotal.
	 * @param string $inclusive Prices include tax.
	 */
	public function test_order_b_two_rates_on_one_line( string $round, string $inclusive ): void {
		$this->apply( $round, $inclusive );
		$order = $this->wc_order( 'reduced-rate', '20', 1, false, $inclusive );
		$out   = InvoiceBuilder::build( $order );

		$this->assertCount( 1, $out['body']['LineItems'] );
		$this->assertSame( $this->rate_5 . '+' . $this->rate_6, $out['lines'][0]['tax_set'] );
		$this->assertSame( 'OUTPUT', $out['body']['LineItems'][0]['TaxType'] );
		$item = array_values( $order->get_items() )[0];
		$sum  = 0.0;
		foreach ( $item->get_taxes()['total'] as $tax ) {
			$sum += (float) $tax;
		}
		$this->assertSame( number_format( round( $sum, 2 ), 2, '.', '' ), $out['body']['LineItems'][0]['TaxAmount'] );
		$this->assert_totals_rule( $out, $order );
	}

	/**
	 * One run per combination.
	 *
	 * @dataProvider settings
	 * @param string $round     Round at subtotal.
	 * @param string $inclusive Prices include tax.
	 */
	public function test_order_c_untaxed( string $round, string $inclusive ): void {
		$this->apply( $round, $inclusive );
		$order = $this->wc_order( 'zero-rate', '12', 3, true, $inclusive );
		$out   = InvoiceBuilder::build( $order );

		$this->assertCount( 2, $out['body']['LineItems'] );
		foreach ( $out['body']['LineItems'] as $line ) {
			$this->assertSame( 'NONE', $line['TaxType'] );
			$this->assertSame( '0.00', $line['TaxAmount'] );
		}
		$this->assertTrue( $out['equal'] );
		$this->assertSame( InvoiceBuilder::round2( (int) round( (float) $order->get_total() * 10000 ) ), $out['total'] );
	}

	/**
	 * One run per combination.
	 *
	 * @dataProvider settings
	 * @param string $round     Round at subtotal.
	 * @param string $inclusive Prices include tax.
	 */
	public function test_refund_d_of_one_unit( string $round, string $inclusive ): void {
		$this->apply( $round, $inclusive );
		$order = $this->wc_order( '', '12', 3, true, $inclusive );
		$id    = array_key_first( $order->get_items() );
		$tax   = 0.0;
		foreach ( $order->get_items() as $item ) {
			$tax = (float) $item->get_total_tax() / 3;
			break;
		}
		$tax_id = array( $this->rate_13 => round( $tax, 2 ) );
		$amount = (string) ( 12 + round( $tax, 2 ) );
		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $amount,
				'line_items' => array(
					$id => array(
						'qty'          => 1,
						'refund_total' => 12,
						'refund_tax'   => $tax_id,
					),
				),
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$out = CreditNoteBuilder::build( $refund );

		$this->assertSame( 'Exclusive', $out['body']['LineAmountTypes'] );
		$this->assertCount( 1, $out['body']['LineItems'] );
		$line = $out['body']['LineItems'][0];
		$this->assertSame( '1', $line['Quantity'] );
		$this->assertSame( '12.0000', $line['UnitAmount'] );
		$this->assertGreaterThan( 0, (float) $line['TaxAmount'] );
		$this->assertSame( InvoiceBuilder::round2( (int) round( (float) $refund->get_amount() * 10000 ) ), $out['refund_total'] );
		$this->assertSame( $out['refund_total'], $out['total'] );
	}
}
