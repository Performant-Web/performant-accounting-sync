<?php
/**
 * The data of F3's preview: the entry the plugin would send for one order. Reads only; no outside call.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Admin;

use Performant\AccountingSync\Builder\InvoiceBuilder;
use Performant\AccountingSync\Builder\Money;
use Performant\AccountingSync\Contacts;
use Performant\AccountingSync\Eligibility;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Xero\OAuth;

/**
 * Picks the order, builds its entry and the words around it.
 */
final class Preview {

	/**
	 * Which order to preview when the owner has not typed one (F3).
	 *
	 * @param string $tenant_id Organisation id.
	 */
	public static function default_order( string $tenant_id ): int {
		$id = Ledger::oldest_to_preview( $tenant_id );
		if ( null !== $id ) {
			return $id;
		}
		$settings = Settings::get();
		$statuses = array_values( array_unique( array( (string) $settings['trigger_status'], 'completed' ) ) );
		$window   = Settings::backfill_window();
		$ids      = (array) wc_get_orders(
			array(
				'status'       => $statuses,
				'type'         => 'shop_order',
				'limit'        => 1,
				'orderby'      => 'date',
				'order'        => 'DESC',
				'return'       => 'ids',
				'date_created' => strtotime( $window['from'] . ' UTC' ) . '...' . strtotime( $window['to'] . ' UTC' ),
			)
		);
		$first    = reset( $ids );
		return false === $first ? 0 : absint( $first );
	}

	/**
	 * The text when there is no order to preview.
	 */
	public static function empty_text(): string {
		$statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
		$trigger  = (string) Settings::get()['trigger_status'];
		$label    = (string) ( $statuses[ 'wc-' . $trigger ] ?? $trigger );
		$since    = (string) wp_date( get_option( 'date_format' ), (int) strtotime( Settings::backfill_window()['from'] . ' UTC' ) );
		/* translators: 1: an order status label, 2: a date. */
		return sprintf( __( 'No order in %1$s since %2$s yet. Switch syncing on: the first order will wait here for you to preview and confirm.', 'performant-accounting-sync-for-woocommerce' ), $label, $since );
	}

	/**
	 * Everything the preview shows for an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string, mixed>
	 */
	public static function for_order( \WC_Order $order ): array {
		$built = InvoiceBuilder::build( $order );
		$rates = self::rate_names();
		$lines = array();
		foreach ( $built['lines'] as $line ) {
			$lines[] = array(
				'description'   => $line['Description'],
				'quantity'      => $line['Quantity'],
				'unit_amount'   => $line['UnitAmount'],
				'account'       => $line['AccountCode'],
				'tax_type'      => $line['TaxType'],
				'tax_rate_name' => $rates[ $line['TaxType'] ] ?? $line['TaxType'],
				'tax_amount'    => $line['TaxAmount'],
				'tax_set'       => $line['tax_set'],
			);
		}
		$body = $built['body'];
		return array(
			'order_id'     => $order->get_id(),
			'order_number' => (string) $order->get_order_number(),
			'entry'        => array(
				'type'      => $body['Type'],
				'status'    => $body['Status'],
				'contact'   => Contacts::preview_name( $order ),
				'date'      => $body['Date'],
				'due_date'  => $body['DueDate'],
				'reference' => $body['Reference'],
				'currency'  => $body['CurrencyCode'],
				'lines'     => $lines,
				'total'     => Money::format( $built['total'], 2 ),
			),
			'order_total'  => Money::format( $built['order_total'], 2 ),
			'equal'        => $built['equal'],
			'missing'      => $built['missing'],
			'eligibility'  => self::eligibility( $order->get_id() ),
			'fields'       => self::fields(),
			'can_confirm'  => array() === $built['missing'] && $built['equal'],
		);
	}

	/**
	 * Xero tax type => the rate's name, from the cached list.
	 *
	 * @return array<string, string>
	 */
	private static function rate_names(): array {
		$names = array();
		foreach ( \Performant\AccountingSync\Xero\Lists::tax_rates() as $rate ) {
			$names[ $rate['tax_type'] ] = $rate['name'];
		}
		return $names;
	}

	/**
	 * F4's answer for the order, with the words the screen shows.
	 *
	 * @param int $order_id Order id.
	 * @return array{status:string,reason:?string,label:string,text:string}
	 */
	private static function eligibility( int $order_id ): array {
		$answer = Eligibility::order( $order_id );
		$labels = array(
			'waiting'       => __( 'Waiting', 'performant-accounting-sync-for-woocommerce' ),
			'needs_mapping' => __( 'Needs mapping', 'performant-accounting-sync-for-woocommerce' ),
			'needs_manual'  => __( 'Needs a hand entry', 'performant-accounting-sync-for-woocommerce' ),
			'skipped'       => __( 'Not sent', 'performant-accounting-sync-for-woocommerce' ),
		);
		$label  = $labels[ $answer['status'] ] ?? $answer['status'];
		$text   = $label;
		if ( 'skipped' === $answer['status'] || 'needs_manual' === $answer['status'] ) {
			$text .= ': ' . self::reason( (string) $answer['reason'] );
		}
		return array(
			'status' => $answer['status'],
			'reason' => $answer['reason'],
			'label'  => $label,
			/* translators: %s: a status label, with the reason when there is one. */
			'text'   => sprintf( __( 'Would be: %s', 'performant-accounting-sync-for-woocommerce' ), $text ),
		);
	}

	/**
	 * A reason in words.
	 *
	 * @param string $reason Stored reason.
	 */
	private static function reason( string $reason ): string {
		$words = array(
			'currency'       => __( "currency differs from the organisation's base currency", 'performant-accounting-sync-for-woocommerce' ),
			'before_start'   => __( 'created before the start date', 'performant-accounting-sync-for-woocommerce' ),
			'status_changed' => __( 'its status is not the trigger status', 'performant-accounting-sync-for-woocommerce' ),
			'zero_total'     => __( 'the total is 0', 'performant-accounting-sync-for-woocommerce' ),
			'deleted'        => __( 'the order was deleted', 'performant-accounting-sync-for-woocommerce' ),
			'total_differs'  => __( "the entry's total differs from the order's", 'performant-accounting-sync-for-woocommerce' ),
		);
		return $words[ $reason ] ?? $reason;
	}

	/**
	 * SPEC §13's table, for the chosen contact mode.
	 *
	 * @return array{sent:string[],never:string[]}
	 */
	public static function fields(): array {
		$contact = Contacts::per_customer()
			? __( "Contact, on the customer's first order: billing name or company, first and last name, email, billing address", 'performant-accounting-sync-for-woocommerce' )
			: __( "Contact: the shared contact's name, once", 'performant-accounting-sync-for-woocommerce' );
		return array(
			'sent'  => array(
				$contact,
				__( 'Each invoice: reference (order number), date, currency, line descriptions (product names, SKUs, variation attributes, shipping method, fee names), quantities, amounts, account codes, tax rates and tax amounts', 'performant-accounting-sync-for-woocommerce' ),
			),
			'never' => array(
				__( 'Shipping address', 'performant-accounting-sync-for-woocommerce' ),
				__( 'Phone', 'performant-accounting-sync-for-woocommerce' ),
				__( 'Customer note', 'performant-accounting-sync-for-woocommerce' ),
				__( 'Order notes', 'performant-accounting-sync-for-woocommerce' ),
				__( 'IP address', 'performant-accounting-sync-for-woocommerce' ),
				__( 'User agent', 'performant-accounting-sync-for-woocommerce' ),
				__( 'Payment method or details', 'performant-accounting-sync-for-woocommerce' ),
				__( 'Coupon codes', 'performant-accounting-sync-for-woocommerce' ),
				__( 'Customer account data', 'performant-accounting-sync-for-woocommerce' ),
			),
		);
	}

	/**
	 * The preview for the typed order, or the default one; null when there is no order at all.
	 *
	 * @param int $order_id Typed order id, 0 for none.
	 * @return array<string, mixed>|null
	 */
	public static function resolve( int $order_id ): ?array {
		$tenant = OAuth::tenant();
		if ( 0 === $order_id && null !== $tenant ) {
			$order_id = self::default_order( $tenant['id'] );
		}
		$order = $order_id > 0 ? wc_get_order( $order_id ) : false;
		return $order instanceof \WC_Order ? self::for_order( $order ) : null;
	}
}
