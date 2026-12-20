<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\AccountingSync
 */

define( 'WP_UNINSTALL_PLUGIN', 'performant-accounting-sync-for-woocommerce/performant-accounting-sync-for-woocommerce.php' );

// The few WooCommerce classes the plugin type-hints, for PHPStan only (never loaded at runtime).
if ( ! class_exists( 'WC_Order_Item' ) ) {
	// phpcs:disable Generic.Files.OneObjectStructurePerFile
	abstract class WC_Order_Item {
		/**
		 * Tax amounts by rate id.
		 *
		 * @return array<string, array<int|string, string>>
		 */
		public function get_taxes() {
			return array();
		}
	}

	abstract class WC_Abstract_Order {
		/**
		 * Items of the given types.
		 *
		 * @param string|string[] $types Item types.
		 * @return WC_Order_Item[]
		 */
		public function get_items( $types = 'line_item' ) {
			return array();
		}
	}
	// phpcs:enable
}
