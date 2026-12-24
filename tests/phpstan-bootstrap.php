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

		/**
		 * The stored name.
		 *
		 * @return string
		 */
		public function get_name() {
			return '';
		}

		/**
		 * The line total (product, shipping and fee items).
		 *
		 * @return string
		 */
		public function get_total() {
			return '';
		}

		/**
		 * The line's total tax (product, shipping and fee items).
		 *
		 * @return string
		 */
		public function get_total_tax() {
			return '';
		}

		/**
		 * One meta value.
		 *
		 * @param string $key Key.
		 * @return mixed
		 */
		public function get_meta( $key ) {
			return '';
		}
	}

	class WC_Order_Item_Product extends WC_Order_Item {
		/**
		 * The product, or false once deleted.
		 *
		 * @return WC_Product|false
		 */
		public function get_product() {
			return false;
		}

		/**
		 * The variation id.
		 *
		 * @return int
		 */
		public function get_variation_id() {
			return 0;
		}

		/**
		 * The quantity.
		 *
		 * @return int|float
		 */
		public function get_quantity() {
			return 0;
		}
	}

	class WC_Order_Item_Shipping extends WC_Order_Item {
		/**
		 * The method title.
		 *
		 * @return string
		 */
		public function get_method_title() {
			return '';
		}
	}

	class WC_Product {
		/**
		 * The SKU.
		 *
		 * @return string
		 */
		public function get_sku() {
			return '';
		}

		/**
		 * Is it of this type?
		 *
		 * @param string|string[] $type Type.
		 * @return bool
		 */
		public function is_type( $type ) {
			return false;
		}

		/**
		 * The parent product id.
		 *
		 * @return int
		 */
		public function get_parent_id() {
			return 0;
		}
	}

	class WC_DateTime extends DateTime {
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

		/**
		 * The id.
		 *
		 * @return int
		 */
		public function get_id() {
			return 0;
		}

		/**
		 * The post type.
		 *
		 * @return string
		 */
		public function get_type() {
			return '';
		}

		/**
		 * The parent order id (a refund's order).
		 *
		 * @return int
		 */
		public function get_parent_id() {
			return 0;
		}

		/**
		 * The order number shown to the shopper.
		 *
		 * @return string
		 */
		public function get_order_number() {
			return '';
		}

		/**
		 * The order's total tax.
		 *
		 * @return string
		 */
		public function get_total_tax() {
			return '';
		}

		/**
		 * The currency.
		 *
		 * @return string
		 */
		public function get_currency() {
			return '';
		}

		/**
		 * When it was created.
		 *
		 * @return WC_DateTime|null
		 */
		public function get_date_created() {
			return null;
		}
	}

	class WC_Order_Refund extends WC_Abstract_Order {
		/**
		 * The refund amount.
		 *
		 * @return string
		 */
		public function get_amount() {
			return '';
		}
	}

	class WC_Order extends WC_Abstract_Order {
		/**
		 * The order total.
		 *
		 * @return string
		 */
		public function get_total() {
			return '';
		}

		/**
		 * The status, without the wc- prefix.
		 *
		 * @return string
		 */
		public function get_status() {
			return '';
		}

		/**
		 * One address of the order.
		 *
		 * @param string $type billing or shipping.
		 * @return array<string, string>
		 */
		public function get_address( $type = 'billing' ) {
			return array();
		}

	}

	class WC_Tax {
		/**
		 * One tax rate row.
		 *
		 * @param int $rate_id Rate id.
		 * @return array<string, string>|null
		 */
		public static function _get_tax_rate( $rate_id ) {
			return null;
		}
	}
	// phpcs:enable
}

if ( ! function_exists( 'wc_get_orders' ) ) {
	/**
	 * One order or refund.
	 *
	 * @param int $id Id.
	 * @return WC_Abstract_Order|false
	 */
	function wc_get_order( $id ) {
		return false;
	}

	/**
	 * Orders, or a paginated result.
	 *
	 * @param array<string, mixed> $args Query.
	 * @return WC_Abstract_Order[]|object{total:int}
	 */
	function wc_get_orders( $args ) {
		return array();
	}

	/**
	 * Schedule one Action Scheduler action.
	 *
	 * @param int                  $timestamp When.
	 * @param string               $hook      Hook.
	 * @param array<mixed>         $args      Args.
	 * @param string               $group     Group.
	 * @return int
	 */
	function as_schedule_single_action( $timestamp, $hook, $args = array(), $group = '' ) {
		return 0;
	}

	/**
	 * Unschedule every matching action.
	 *
	 * @param string       $hook  Hook.
	 * @param array<mixed> $args  Args.
	 * @param string       $group Group.
	 * @return void
	 */
	function as_unschedule_all_actions( $hook, $args = array(), $group = '' ) {
	}

	/**
	 * Find Action Scheduler actions.
	 *
	 * @param array<string, mixed> $args   Query.
	 * @param string               $format Return format.
	 * @return array<int, mixed>
	 */
	function as_get_scheduled_actions( $args = array(), $format = 'ARRAY_A' ) {
		return array();
	}

	/**
	 * Is an action pending?
	 *
	 * @param string      $hook  Hook.
	 * @param array<mixed>|null $args  Args.
	 * @param string      $group Group.
	 * @return bool
	 */
	function as_has_scheduled_action( $hook, $args = null, $group = '' ) {
		return false;
	}
}

if ( ! function_exists( 'wc_get_product' ) ) {
	/**
	 * One product.
	 *
	 * @param int $id Id.
	 * @return WC_Product|null|false
	 */
	function wc_get_product( $id ) {
		return false;
	}

	/**
	 * A variation's attributes, attribute_<name> => value.
	 *
	 * @param int $variation_id Id.
	 * @return array<string, string>
	 */
	function wc_get_product_variation_attributes( $variation_id ) {
		return array();
	}

	/**
	 * An attribute's label.
	 *
	 * @param string          $name    Name.
	 * @param WC_Product|null $product Product.
	 * @return string
	 */
	function wc_attribute_label( $name, $product = null ) {
		return '';
	}
}

if ( ! class_exists( 'ActionScheduler_Store' ) ) {
	/**
	 * Action Scheduler's status names, for PHPStan only.
	 */
	class ActionScheduler_Store {
		const STATUS_PENDING  = 'pending';
		const STATUS_RUNNING  = 'in-progress';
		const STATUS_COMPLETE = 'complete';
	}
}
