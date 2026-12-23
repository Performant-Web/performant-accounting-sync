<?php
/**
 * Test-only: `wp eval-file` this to make two completed orders that use one tax rate ("make"), or to remove them ("clean").
 * tests/ never ships (.distignore).
 *
 * @package Performant\AccountingSync
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride, WordPress.Security.EscapeOutput

$perfacct_mode = $args[0] ?? 'make';
$perfacct_ids  = (array) get_option( 'perfacct_e2e_orders', array( 'orders' => array() ) );

foreach ( (array) ( $perfacct_ids['orders'] ?? array() ) as $perfacct_order_id ) {
	wp_delete_post( (int) $perfacct_order_id, true );
}
if ( ! empty( $perfacct_ids['rate'] ) ) {
	WC_Tax::_delete_tax_rate( (int) $perfacct_ids['rate'] );
}
delete_option( 'perfacct_e2e_orders' );

if ( 'make' === $perfacct_mode ) {
	$perfacct_rate   = WC_Tax::_insert_tax_rate(
		array(
			'tax_rate'      => '13.0000',
			'tax_rate_name' => 'E2E HST',
		)
	);
	$perfacct_orders = array();
	for ( $perfacct_i = 0; $perfacct_i < 2; $perfacct_i++ ) {
		$perfacct_order = new WC_Order();
		$perfacct_item  = new WC_Order_Item_Product();
		$perfacct_item->set_name( 'E2E product' );
		$perfacct_item->set_quantity( 1 );
		$perfacct_item->set_subtotal( '10.00' );
		$perfacct_item->set_total( '10.00' );
		$perfacct_item->set_taxes(
			array(
				'total'    => array( $perfacct_rate => '1.30' ),
				'subtotal' => array( $perfacct_rate => '1.30' ),
			)
		);
		$perfacct_order->add_item( $perfacct_item );
		$perfacct_order->set_cart_tax( '1.30' );
		$perfacct_order->set_total( '11.30' );
		$perfacct_order->set_status( 'completed' );
		$perfacct_order->set_date_created( time() - DAY_IN_SECONDS );
		$perfacct_orders[] = $perfacct_order->save();
	}
	update_option(
		'perfacct_e2e_orders',
		array(
			'orders' => $perfacct_orders,
			'rate'   => $perfacct_rate,
		),
		false
	);
}
