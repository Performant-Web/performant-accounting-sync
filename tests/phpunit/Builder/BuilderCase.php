<?php
/**
 * Shared set-up for the builder tests: the mapping and order factories.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Builder;

use Performant\AccountingSync\Settings;
use WP_UnitTestCase;

/**
 * Maps the lab's codes and builds orders with exact stored amounts.
 */
abstract class BuilderCase extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		update_option( 'perfacct_site_key', '9f8e7d6c' );
		$rates = array();
		foreach ( array( 'OUTPUT', 'NONE' ) as $type ) {
			$rates[] = array(
				'tax_type' => $type,
				'name'     => $type,
				'rate'     => '0',
			);
		}
		$accounts = array();
		foreach ( array( '200', '260', '270' ) as $code ) {
			$accounts[] = array(
				'code' => $code,
				'name' => 'Account ' . $code,
				'type' => 'REVENUE',
			);
		}
		Settings::update_cache(
			array(
				'lists' => array(
					'tenant_id' => 't1',
					'accounts'  => $accounts,
					'tax_rates' => $rates,
					'read_at'   => '2026-01-01 00:00:00',
				),
			)
		);
		Settings::update(
			array(
				'account_sales'    => '200',
				'account_shipping' => '260',
				'account_fees'     => '270',
				'tax_none'         => 'NONE',
				'tax_map'          => array( '4' => 'OUTPUT' ),
			)
		);
	}

	/**
	 * A product line with stored totals.
	 *
	 * @param string                    $name  Stored name.
	 * @param int                       $qty   Quantity.
	 * @param string                    $total Line total.
	 * @param array<int|string, string> $taxes Rate id => tax.
	 * @param int                       $product_id Product id.
	 */
	protected function product_item( string $name, int $qty, string $total, array $taxes, int $product_id = 0 ): \WC_Order_Item_Product {
		$item = new \WC_Order_Item_Product();
		$item->set_name( $name );
		$item->set_quantity( $qty );
		$item->set_product_id( $product_id );
		$item->set_subtotal( $total );
		$item->set_total( $total );
		$item->set_taxes(
			array(
				'total'    => $taxes,
				'subtotal' => $taxes,
			)
		);
		$item->set_total_tax( (string) array_sum( $taxes ) );
		return $item;
	}

	/**
	 * An order with the items, the order tax and the total, saved.
	 *
	 * @param \WC_Order_Item[] $items Items.
	 * @param string           $tax   Order total tax.
	 * @param string           $total Order total.
	 */
	protected function order( array $items, string $tax, string $total ): \WC_Order {
		$order = new \WC_Order();
		$order->set_currency( 'CAD' );
		foreach ( $items as $item ) {
			$order->add_item( $item );
		}
		$order->set_cart_tax( $tax );
		$order->set_shipping_tax( '0' );
		$order->set_total( $total );
		$order->save();
		return $order;
	}

	/**
	 * A fee line.
	 *
	 * @param string $name  Name.
	 * @param string $total Total.
	 */
	protected function fee( string $name, string $total ): \WC_Order_Item_Fee {
		$fee = new \WC_Order_Item_Fee();
		$fee->set_name( $name );
		$fee->set_total( $total );
		$fee->set_taxes( array( 'total' => array() ) );
		return $fee;
	}
}
