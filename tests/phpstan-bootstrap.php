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
