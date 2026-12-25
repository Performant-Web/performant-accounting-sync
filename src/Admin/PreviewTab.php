<?php
/**
 * The preview half of the Mapping and preview tab (SPEC F3).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Admin;

use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Xero\Lists;

/**
 * Draws the preview table, the fields that leave the site and the three buttons. It makes no outside call.
 */
final class PreviewTab {

	/**
	 * The preview section, under the mapping.
	 */
	public static function render(): void {
		$typed = self::typed_order();
		echo '<hr><h2>' . esc_html__( 'Preview', 'performant-accounting-sync-for-woocommerce' ) . '</h2>';
		self::order_form( $typed );
		$data = Preview::resolve( $typed );
		if ( null === $data ) {
			$text = $typed > 0 ? __( 'No order with that ID.', 'performant-accounting-sync-for-woocommerce' ) : Preview::empty_text();
			echo '<p data-perfacct-preview-empty>' . esc_html( $text ) . '</p>';
			self::buttons( null );
			self::fields( Preview::fields() );
			return;
		}
		self::table( $data );
		self::buttons( $data );
		self::fields( $data['fields'] );
	}

	/**
	 * The order id the owner typed, 0 for none.
	 */
	private static function typed_order(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which order to show.
		return isset( $_GET['perfacct_order'] ) ? absint( wp_unslash( $_GET['perfacct_order'] ) ) : 0;
	}

	/**
	 * "Preview order ID" and the Preview button: a plain GET form.
	 *
	 * @param int $typed Typed order id.
	 */
	private static function order_form( int $typed ): void {
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Screen::SLUG ) . '"><input type="hidden" name="tab" value="mapping">';
		echo '<label for="perfacct-order">' . esc_html__( 'Preview order ID', 'performant-accounting-sync-for-woocommerce' ) . '</label> ';
		echo '<input type="number" min="1" id="perfacct-order" name="perfacct_order" value="' . ( $typed > 0 ? esc_attr( (string) $typed ) : '' ) . '"> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Preview', 'performant-accounting-sync-for-woocommerce' ) . '</button></form>';
	}

	/**
	 * The entry as a table, the totals, what it would be, and what is missing.
	 *
	 * @param array<string, mixed> $data Preview::for_order().
	 */
	private static function table( array $data ): void {
		$entry = $data['entry'];
		echo '<div class="perfacct-table-scroll"><table class="widefat striped perfacct-preview" data-perfacct-preview>';
		$head = array(
			__( 'Type', 'performant-accounting-sync-for-woocommerce' )      => __( 'Invoice (draft)', 'performant-accounting-sync-for-woocommerce' ),
			__( 'Contact', 'performant-accounting-sync-for-woocommerce' )   => $entry['contact'],
			__( 'Date', 'performant-accounting-sync-for-woocommerce' )      => $entry['date'],
			__( 'Reference', 'performant-accounting-sync-for-woocommerce' ) => $entry['reference'],
			__( 'Currency', 'performant-accounting-sync-for-woocommerce' )  => $entry['currency'],
		);
		foreach ( $head as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td colspan="6">' . esc_html( (string) $value ) . '</td></tr>';
		}
		echo '<tr>';
		foreach ( array( __( 'Description', 'performant-accounting-sync-for-woocommerce' ), __( 'Quantity', 'performant-accounting-sync-for-woocommerce' ), __( 'Unit amount', 'performant-accounting-sync-for-woocommerce' ), __( 'Account', 'performant-accounting-sync-for-woocommerce' ), __( 'Tax rate', 'performant-accounting-sync-for-woocommerce' ), __( 'Tax amount', 'performant-accounting-sync-for-woocommerce' ) ) as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		echo '</tr>';
		foreach ( $entry['lines'] as $line ) {
			echo '<tr><td>' . esc_html( $line['description'] ) . '</td><td>' . esc_html( $line['quantity'] ) . '</td><td>' . esc_html( $line['unit_amount'] ) . '</td><td>' . esc_html( $line['account'] ) . '</td><td>' . esc_html( $line['tax_rate_name'] ) . '</td><td>' . esc_html( $line['tax_amount'] ) . '</td></tr>';
		}
		echo '<tr><th scope="row">' . esc_html__( 'Entry total', 'performant-accounting-sync-for-woocommerce' ) . '</th><td colspan="6" data-perfacct-entry-total>' . esc_html( $entry['total'] ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Order total', 'performant-accounting-sync-for-woocommerce' ) . '</th><td colspan="6">' . esc_html( $data['order_total'] ) . '</td></tr>';
		echo '</table></div>';
		if ( ! $data['equal'] ) {
			echo '<p data-perfacct-differs>' . esc_html__( "The entry's total differs from the order's, so this order can't be confirmed and would need a hand entry.", 'performant-accounting-sync-for-woocommerce' ) . '</p>';
		}
		echo '<p data-perfacct-eligibility>' . esc_html( $data['eligibility']['text'] ) . '</p>';
		self::missing( $data['missing'] );
	}

	/**
	 * What keeps the order from being confirmed, each linking to its select.
	 *
	 * @param string[] $missing Entries from Mapping::missing().
	 */
	private static function missing( array $missing ): void {
		$accounts = array(
			'account_sales'    => __( 'sales', 'performant-accounting-sync-for-woocommerce' ),
			'account_shipping' => __( 'shipping', 'performant-accounting-sync-for-woocommerce' ),
			'account_fees'     => __( 'fee', 'performant-accounting-sync-for-woocommerce' ),
		);
		$tax_seen = false;
		foreach ( $missing as $entry ) {
			if ( isset( $accounts[ $entry ] ) ) {
				/* translators: %s: sales, shipping or fee. */
				$text   = sprintf( __( 'Choose the %s account first.', 'performant-accounting-sync-for-woocommerce' ), $accounts[ $entry ] );
				$target = $entry;
			} elseif ( $tax_seen ) {
				continue;
			} else {
				$tax_seen = true;
				$text     = __( 'Map the tax rates used by this order first', 'performant-accounting-sync-for-woocommerce' );
				$target   = 'tax_none' === $entry ? 'tax_none' : 'tax_map-' . str_replace( '+', '_', substr( $entry, 4 ) );
			}
			echo '<p data-perfacct-missing><a href="#perfacct-' . esc_attr( sanitize_html_class( $target ) ) . '">' . esc_html( $text ) . '</a></p>';
		}
	}

	/**
	 * The buttons F3 offers.
	 *
	 * @param array<string, mixed>|null $data The preview, or null when there is no order.
	 */
	private static function buttons( ?array $data ): void {
		$settings = Settings::get();
		echo '<p>';
		if ( Settings::sync_on() ) {
			echo '<button type="button" class="button" data-perfacct-action="POST /sync-off">' . esc_html__( 'Switch syncing off', 'performant-accounting-sync-for-woocommerce' ) . '</button> ';
		} elseif ( '' !== (string) $settings['account_sales'] && '' !== (string) $settings['tax_none'] && Lists::ready( \Performant\AccountingSync\Xero\OAuth::tenant()['id'] ?? '' ) ) {
			echo '<button type="button" class="button button-primary" data-perfacct-action="POST /sync-on">' . esc_html__( 'Switch syncing on', 'performant-accounting-sync-for-woocommerce' ) . '</button> ';
		}
		if ( null !== $data && $data['can_confirm'] ) {
			printf(
				'<button type="button" class="button button-primary" data-perfacct-action="POST /confirm" data-perfacct-order="%d">%s</button>',
				(int) $data['order_id'],
				esc_html__( 'Looks right, confirm', 'performant-accounting-sync-for-woocommerce' )
			);
		}
		echo '</p>';
		if ( Mapping::confirmed() ) {
			echo '<p data-perfacct-confirmed>' . esc_html__( 'Confirmed. Sending is allowed while syncing is on.', 'performant-accounting-sync-for-woocommerce' ) . '</p>';
		}
	}

	/**
	 * The fields that would leave the site (§13).
	 *
	 * @param array{sent:string[],never:string[]} $fields Preview::fields().
	 */
	private static function fields( array $fields ): void {
		echo '<h3>' . esc_html__( 'Sent to Xero', 'performant-accounting-sync-for-woocommerce' ) . '</h3><ul class="ul-disc">';
		foreach ( $fields['sent'] as $text ) {
			echo '<li>' . esc_html( $text ) . '</li>';
		}
		echo '</ul><h3>' . esc_html__( 'Never sent', 'performant-accounting-sync-for-woocommerce' ) . '</h3><ul class="ul-disc">';
		foreach ( $fields['never'] as $text ) {
			echo '<li>' . esc_html( $text ) . '</li>';
		}
		echo '</ul>';
	}
}
