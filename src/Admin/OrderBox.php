<?php
/**
 * The Accounting box on the order edit screen (SPEC F5, §9).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Admin;

use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Rest;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Status;
use Performant\AccountingSync\Xero\OAuth;

/**
 * One read-only box listing the order's records, for HPOS and posts storage. Actions stay on the Reconciliation tab.
 */
final class OrderBox {

	public const ID = 'perfacct-order';

	/**
	 * Hook the box.
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add' ) );
	}

	/**
	 * Register the box on the order screen, for a user who may use the plugin.
	 */
	public static function add(): void {
		if ( ! current_user_can( Rest::capability() ) ) {
			return;
		}
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( self::ID, __( 'Accounting', 'performant-accounting-sync-for-woocommerce' ), array( self::class, 'render' ), $screen, 'side', 'default' );
	}

	/**
	 * The box's content.
	 *
	 * @param mixed $box_object The order (HPOS) or the post.
	 */
	public static function render( $box_object ): void {
		$order_id = $box_object instanceof \WC_Order ? $box_object->get_id() : (int) ( $box_object->ID ?? 0 );
		$rows     = $order_id > 0 ? self::sorted( Ledger::for_order( $order_id ) ) : array();
		if ( ! $rows ) {
			echo '<p data-perfacct-empty>' . esc_html( self::empty_text() ) . '</p>';
		}
		$current = OAuth::tenant();
		$seen    = (array) ( Settings::state()['orgs_seen'] ?? array() );
		echo '<ul>';
		foreach ( $rows as $row ) {
			self::item( $row, $current['id'] ?? '', $seen );
		}
		echo '</ul>';
		printf( '<p><a href="%s">%s</a></p>', esc_url( Status::tab_url() ), esc_html__( 'Open Accounting Sync', 'performant-accounting-sync-for-woocommerce' ) );
	}

	/**
	 * Current organisation first, then the others; the order before its refunds.
	 *
	 * @param array<int, array<string, mixed>> $rows Ledger rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function sorted( array $rows ): array {
		$tenant = OAuth::tenant()['id'] ?? '';
		usort(
			$rows,
			static fn( $a, $b ) => array( (string) $a['tenant_id'] !== $tenant, 'order' !== $a['doc_type'] ) <=> array( (string) $b['tenant_id'] !== $tenant, 'order' !== $b['doc_type'] )
		);
		return $rows;
	}

	/**
	 * One record.
	 *
	 * @param array<string, mixed>  $row     Ledger row.
	 * @param string                $current The connected organisation's id.
	 * @param array<string, string> $seen    Organisation names by id.
	 */
	private static function item( array $row, string $current, array $seen ): void {
		$view = RecordView::record_view( $row );
		$doc  = 'refund' === $row['doc_type']
			/* translators: %s: the refund's id. */
			? sprintf( __( 'Refund #%s', 'performant-accounting-sync-for-woocommerce' ), (string) $row['doc_id'] )
			: __( 'Order', 'performant-accounting-sync-for-woocommerce' );
		echo '<li><strong>' . esc_html( $doc ) . '</strong>: ' . esc_html( $view['label'] );
		if ( (string) $row['tenant_id'] !== $current ) {
			echo ' (' . esc_html( (string) ( $seen[ $row['tenant_id'] ] ?? $row['tenant_id'] ) ) . ')';
		}
		$number = (string) ( $row['xero_number'] ?? '' );
		$url    = RecordView::xero_url( $row );
		if ( '' !== $number && '' !== $url ) {
			echo '<br><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $number ) . '</a>';
		} elseif ( '' !== $number ) {
			echo '<br>' . esc_html( $number );
		}
		if ( '' !== $view['fix'] ) {
			echo '<br>' . esc_html( $view['fix'] );
		}
		echo '</li>';
	}

	/**
	 * What to say when there is no record.
	 */
	private static function empty_text(): string {
		if ( ! OAuth::is_connected() ) {
			return __( 'Not connected to Xero.', 'performant-accounting-sync-for-woocommerce' );
		}
		/* translators: %s: the trigger status's label. */
		return sprintf( __( 'Not sent to Xero. Orders are recorded when they reach %s while syncing is on.', 'performant-accounting-sync-for-woocommerce' ), RecordView::trigger_label() );
	}
}
