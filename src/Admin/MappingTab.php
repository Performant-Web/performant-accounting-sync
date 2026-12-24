<?php
/**
 * The mapping half of the Mapping and preview tab (SPEC F2).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Admin;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Lock;
use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Jobs\ScanJob;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Xero\Lists;
use Performant\AccountingSync\Xero\OAuth;

/**
 * Draws the account and tax-rate choices from the cached lists and the stored scan. It reads options only.
 */
final class MappingTab {

	private const RESCAN_AFTER = 3600;

	/**
	 * The tab's HTML.
	 */
	public static function render(): void {
		$tenant = OAuth::tenant();
		if ( null === $tenant || ! Lists::ready( $tenant['id'] ) ) {
			$link = '<a href="' . esc_url( admin_url( 'admin.php?page=' . Screen::SLUG . '&tab=connection' ) ) . '">' . esc_html__( 'Connection tab', 'performant-accounting-sync-for-woocommerce' ) . '</a>';
			echo '<p data-perfacct-not-ready>' . wp_kses_post( $link ) . ': ' . esc_html__( 'Connect your Xero app on the Connection tab first.', 'performant-accounting-sync-for-woocommerce' ) . '</p>';
			return;
		}
		self::saved_notice();
		self::start_scan_if_stale();
		echo '<form id="perfacct-mapping" data-perfacct-action="POST /mapping">';
		self::accounts();
		self::tax_sets();
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save', 'performant-accounting-sync-for-woocommerce' ) . '</button></p></form>';
		PreviewTab::render();
	}

	/**
	 * Start a scan when the last one is over an hour old (or none), unless one is running or has just failed.
	 */
	private static function start_scan_if_stale(): void {
		$status = (string) ( Runner::progress( 'scan' )['status'] ?? '' );
		if ( 'failed' === $status ) {
			return;
		}
		if ( 'running' === $status ) {
			// A scan whose action was lost (never scheduled, or cleared) would show "Scanned 0 of n" forever: start it again.
			if ( ! Lock::held( 'scan' ) && ! Runner::pending( ScanJob::HOOK ) ) {
				ScanJob::start();
			}
			return;
		}
		$at = (string) ( Settings::cache()['scanned_at'] ?? '' );
		if ( '' === $at || (int) strtotime( $at . ' UTC' ) < Clock::now() - self::RESCAN_AFTER ) {
			ScanJob::start();
		}
	}

	/**
	 * "Mapping saved." after Save, from the address the script sends the browser to.
	 */
	private static function saved_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a message to show.
		$saved = isset( $_GET['perfacct_saved'] ) && is_string( $_GET['perfacct_saved'] ) ? sanitize_key( wp_unslash( $_GET['perfacct_saved'] ) ) : '';
		if ( '' === $saved ) {
			return;
		}
		$text = __( 'Mapping saved.', 'performant-accounting-sync-for-woocommerce' );
		if ( 'cleared' === $saved ) {
			$text .= ' ' . __( 'The mapping changed, so sending is paused until you preview and confirm again.', 'performant-accounting-sync-for-woocommerce' );
		}
		echo '<div class="notice notice-success inline" data-perfacct-notice><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * The three account selects.
	 */
	private static function accounts(): void {
		$settings = Settings::get();
		$fields   = array(
			'account_sales'    => __( 'Product lines', 'performant-accounting-sync-for-woocommerce' ),
			'account_shipping' => __( 'Shipping lines', 'performant-accounting-sync-for-woocommerce' ),
			'account_fees'     => __( 'Fee lines', 'performant-accounting-sync-for-woocommerce' ),
		);
		$options  = array();
		foreach ( Lists::accounts() as $account ) {
			$options[ $account['code'] ] = $account['code'] . ' – ' . $account['name'];
		}
		echo '<h2>' . esc_html__( 'Accounts', 'performant-accounting-sync-for-woocommerce' ) . '</h2><table class="form-table" role="presentation">';
		foreach ( $fields as $key => $label ) {
			self::row( $key, $label, $options, (string) $settings[ $key ] );
		}
		echo '</table>';
	}

	/**
	 * The scan's state, one select per tax set, and "Lines with no tax".
	 */
	private static function tax_sets(): void {
		$settings = Settings::get();
		$cache    = Settings::cache();
		$sets     = is_array( $cache['tax_sets'] ?? null ) ? $cache['tax_sets'] : array();
		$options  = array();
		foreach ( Lists::tax_rates() as $rate ) {
			$options[ $rate['tax_type'] ] = sprintf( '%1$s (%2$s%%)', $rate['name'], $rate['rate'] );
		}
		echo '<h2>' . esc_html__( 'Tax rates', 'performant-accounting-sync-for-woocommerce' ) . '</h2>';
		self::scan_state( $sets, (string) ( $cache['scanned_at'] ?? '' ) );
		echo '<table class="form-table" role="presentation">';
		foreach ( $sets as $set => $entry ) {
			if ( '' !== (string) $set ) {
				self::row( 'tax_map[' . $set . ']', self::set_label( (string) $set, (array) $entry ), $options, (string) ( $settings['tax_map'][ $set ] ?? '' ) );
			}
		}
		$none = __( 'Lines with no tax', 'performant-accounting-sync-for-woocommerce' );
		if ( isset( $sets[''] ) ) {
			/* translators: 1: label, 2: number of orders. */
			$none = sprintf( __( '%1$s: %2$d orders', 'performant-accounting-sync-for-woocommerce' ), $none, (int) $sets['']['orders'] );
		}
		self::row( 'tax_none', $none, $options, (string) $settings['tax_none'] );
		echo '</table>';
	}

	/**
	 * Progress while a scan runs, the empty state, the last scan time, and the Scan orders button.
	 *
	 * @param array<mixed> $sets       Stored tax sets.
	 * @param string       $scanned_at When the last scan finished (UTC).
	 */
	private static function scan_state( array $sets, string $scanned_at ): void {
		$p = Runner::progress( 'scan' );
		if ( 'running' === ( $p['status'] ?? '' ) ) {
			/* translators: 1: orders read, 2: orders to read. */
			$text = sprintf( __( 'Scanned %1$d of %2$d orders', 'performant-accounting-sync-for-woocommerce' ), (int) ( $p['done'] ?? 0 ), (int) ( $p['total'] ?? 0 ) );
			echo '<p data-perfacct-scan-running role="status">' . esc_html( $text ) . '</p>';
		} elseif ( 'failed' === ( $p['status'] ?? '' ) ) {
			echo '<p data-perfacct-scan-failed>' . esc_html__( 'The scan stopped. Press Scan orders to try again.', 'performant-accounting-sync-for-woocommerce' ) . '</p>';
		}
		if ( array() === $sets && 'running' !== ( $p['status'] ?? '' ) ) {
			$statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
			$trigger  = (string) Settings::get()['trigger_status'];
			$label    = (string) ( $statuses[ 'wc-' . $trigger ] ?? $trigger );
			/* translators: %s: an order status label. */
			echo '<p data-perfacct-empty>' . esc_html( sprintf( __( 'No orders to map yet. Tax sets appear here as orders reach %s. The accounts and "Lines with no tax" can still be set.', 'performant-accounting-sync-for-woocommerce' ), $label ) ) . '</p>';
		}
		if ( '' !== $scanned_at ) {
			$time = (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $scanned_at . ' UTC' ) );
			/* translators: %s: date and time. */
			echo '<p data-perfacct-scanned-at>' . esc_html( sprintf( __( 'Last scanned %s.', 'performant-accounting-sync-for-woocommerce' ), $time ) ) . '</p>';
		}
		echo '<p><button type="button" class="button" data-perfacct-action="POST /scan">' . esc_html__( 'Scan orders', 'performant-accounting-sync-for-woocommerce' ) . '</button></p>';
	}

	/**
	 * "4: HST 13% · 3 orders" or "5+6: GST 5% + PST 7% · 2 orders".
	 *
	 * @param string       $set   Tax set.
	 * @param array<mixed> $entry Stored entry: rates and orders.
	 */
	private static function set_label( string $set, array $entry ): string {
		$names = array();
		foreach ( (array) ( $entry['rates'] ?? array() ) as $rate ) {
			$names[] = trim( $rate['name'] . ' ' . ( '' !== $rate['percent'] ? $rate['percent'] . '%' : '' ) );
		}
		/* translators: 1: tax set, 2: its WooCommerce rates, 3: number of orders. */
		return sprintf( __( '%1$s: %2$s (%3$d orders)', 'performant-accounting-sync-for-woocommerce' ), $set, implode( ' + ', $names ), (int) ( $entry['orders'] ?? 0 ) );
	}

	/**
	 * One labelled select; a saved value no longer offered stays selected, with a note.
	 *
	 * @param string                $name    Field name.
	 * @param string                $label   Label text.
	 * @param array<string, string> $options Value => text.
	 * @param string                $value   Saved value.
	 */
	private static function row( string $name, string $label, array $options, string $value ): void {
		$id    = 'perfacct-' . sanitize_html_class( str_replace( array( '[', ']', '+' ), array( '-', '', '_' ), $name ) );
		$stale = '' !== $value && ! isset( $options[ $value ] );
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
		echo '<option value="">' . esc_html__( '— Choose —', 'performant-accounting-sync-for-woocommerce' ) . '</option>';
		if ( $stale ) {
			/* translators: %s: the saved value. */
			printf( '<option value="%1$s" selected>%2$s</option>', esc_attr( $value ), esc_html( sprintf( __( '%s – no longer active in Xero', 'performant-accounting-sync-for-woocommerce' ), $value ) ) );
		}
		foreach ( $options as $key => $text ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $key ), selected( $value, (string) $key, false ), esc_html( $text ) );
		}
		echo '</select>';
		if ( $stale ) {
			echo ' <span class="description">' . esc_html__( 'Choose again: this is no longer active in Xero.', 'performant-accounting-sync-for-woocommerce' ) . '</span>';
		}
		echo '</td></tr>';
	}
}
