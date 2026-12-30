<?php
/**
 * Test-only: `wp eval-file` this for tests/e2e/checkout.spec.ts (SPEC §11, F4). tests/ never ships (.distignore).
 *
 * - `make`: a virtual product at 12.00, Cash on delivery, CAD (the lab's base currency), no taxes, the store open, a "Checkout block"
 *   page and a "Checkout classic" page; prints their ids as JSON. The settings it changes are kept to restore.
 * - `use <page id>`: point WooCommerce's checkout page at that page.
 * - `on`: after connecting, map the sales account and "no tax", trigger on `processing`, switch syncing on (unconfirmed).
 * - `reference <order id>`: print the order's record reference for the current tenant.
 * - `clean`: remove the orders, product, pages and records, and restore the settings.
 *
 * @package Performant\AccountingSync
 */

// phpcs:disable WordPress.DB, WordPress.Security.EscapeOutput, WordPress.WP.GlobalVariablesOverride

use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Xero\OAuth;

global $wpdb;
$perfacct_mode    = $args[0] ?? 'make';
$perfacct_key     = 'perfacct_e2e_checkout';
$perfacct_options = array( 'woocommerce_checkout_page_id', 'woocommerce_currency', 'woocommerce_default_country', 'woocommerce_calc_taxes', 'woocommerce_default_customer_address', 'woocommerce_cod_settings', 'woocommerce_coming_soon' );

/** Remove what an earlier `make` left, and restore the settings it changed. */
$perfacct_clean = static function () use ( $perfacct_options, $perfacct_key ): void {
	global $wpdb;
	$made = (array) get_option( $perfacct_key, array() );
	foreach ( wc_get_orders( array( 'billing_email' => 'checkout-e2e@example.com', 'limit' => -1, 'status' => 'any' ) ) as $order ) {
		$wpdb->query( $wpdb->prepare( 'DELETE FROM `' . Lifecycle::records_table() . '` WHERE order_id = %d', $order->get_id() ) );
		$order->delete( true );
	}
	if ( ! empty( $made['product'] ) ) {
		wp_delete_post( (int) $made['product'], true );
	}
	foreach ( array( 'block', 'classic' ) as $page ) {
		if ( ! empty( $made[ $page ] ) ) {
			wp_delete_post( (int) $made[ $page ], true );
		}
	}
	foreach ( $perfacct_options as $name ) {
		$kept = (array) ( $made['options'] ?? array() );
		if ( ! array_key_exists( $name, $kept ) ) {
			continue;
		}
		if ( false === $kept[ $name ] ) {
			delete_option( $name );
		} else {
			update_option( $name, $kept[ $name ] );
		}
	}
	delete_option( $perfacct_key );
};

switch ( $perfacct_mode ) {
	case 'make':
		$perfacct_clean();
		Lifecycle::ensure();
		$perfacct_kept = array();
		foreach ( $perfacct_options as $perfacct_name ) {
			$perfacct_kept[ $perfacct_name ] = get_option( $perfacct_name );
		}
		$perfacct_product = new WC_Product_Simple();
		$perfacct_product->set_name( 'Checkout E2E product' );
		$perfacct_product->set_regular_price( '12.00' );
		$perfacct_product->set_virtual( true );
		$perfacct_product->set_status( 'publish' );
		$perfacct_block   = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Checkout block',
				'post_content' => (string) get_post_field( 'post_content', (int) $perfacct_kept['woocommerce_checkout_page_id'] ),
			)
		);
		$perfacct_classic = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Checkout classic',
				'post_content' => '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->',
			)
		);
		$perfacct_made    = array(
			'product' => $perfacct_product->save(),
			'block'   => $perfacct_block,
			'classic' => $perfacct_classic,
		);
		update_option( $perfacct_key, $perfacct_made + array( 'options' => $perfacct_kept ), false );
		update_option( 'woocommerce_currency', 'CAD' );
		update_option( 'woocommerce_default_country', 'CA:ON' );
		update_option( 'woocommerce_calc_taxes', 'no' );
		// A fresh store is "coming soon" to logged-out visitors: open it to the shopper.
		update_option( 'woocommerce_coming_soon', 'no' );
		update_option( 'woocommerce_default_customer_address', 'base' );
		update_option( 'woocommerce_cod_settings', array_merge( (array) $perfacct_kept['woocommerce_cod_settings'], array( 'enabled' => 'yes', 'enable_for_methods' => array(), 'enable_for_virtual' => 'yes' ) ) );
		echo wp_json_encode( $perfacct_made );
		break;

	case 'use':
		update_option( 'woocommerce_checkout_page_id', (int) ( $args[1] ?? 0 ) );
		break;

	case 'on':
		Settings::update(
			array(
				'trigger_status' => 'processing',
				'account_sales'  => '200',
				'tax_none'       => 'NONE',
				'start_date'     => wp_date( 'Y-m-d' ),
			)
		);
		Settings::set_sync_on( true );
		// Records an earlier spec left for the lab's organisation: the spec counts this organisation's records.
		$perfacct_tenant = OAuth::tenant();
		if ( $perfacct_tenant ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM `' . Lifecycle::records_table() . '` WHERE tenant_id = %s', $perfacct_tenant['id'] ) );
		}
		break;

	case 'reference':
		$perfacct_tenant = OAuth::tenant();
		$perfacct_row    = $perfacct_tenant ? Ledger::find( $perfacct_tenant['id'], 'order', (int) ( $args[1] ?? 0 ) ) : null;
		echo $perfacct_row ? $perfacct_row['reference'] : '';
		break;

	case 'clean':
		$perfacct_clean();
		break;
}
