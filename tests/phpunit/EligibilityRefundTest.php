<?php
/**
 * Eligibility tests: every row of the F4 refund table, first match wins.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Eligibility;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Tests\Builder\BuilderCase;

require_once __DIR__ . '/Builder/BuilderCase.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own table.

/**
 * Covers Eligibility::refund(), on order #1001 (a mug line and taxed shipping).
 */
class EligibilityRefundTest extends BuilderCase {

	private const TENANT = 't1';

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		// DDL commits the test transaction: create the table only when it is missing.
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Lifecycle::records_table() ) ) ) {
			Lifecycle::install();
			$wpdb->query( 'START TRANSACTION' );
		}
		$wpdb->query( 'DELETE FROM `' . Lifecycle::records_table() . '`' );
	}

	private function order_1001(): \WC_Order {
		$ship = new \WC_Order_Item_Shipping();
		$ship->set_method_title( 'Flat rate' );
		$ship->set_total( '10.00' );
		$ship->set_taxes( array( 'total' => array( 4 => '1.30' ) ) );
		$order = $this->order( array( $this->product_item( 'Blue Mug', 3, '36', array( 4 => '4.68' ) ), $ship ), '4.68', '51.98' );
		$order->set_shipping_tax( '1.30' );
		$order->set_status( 'completed' );
		$order->save();
		return $order;
	}

	/**
	 * A refund made with wc_create_refund().
	 *
	 * @param \WC_Order         $order  Order.
	 * @param string            $amount Amount.
	 * @param array<int, mixed> $lines  Line items for wc_create_refund().
	 */
	private function refund( \WC_Order $order, string $amount, array $lines = array() ): \WC_Order_Refund {
		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $amount,
				'line_items' => $lines,
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		return $refund;
	}

	/**
	 * Refund of 1 mug: 12.00 + 1.56 tax.
	 *
	 * @param \WC_Order $order Order.
	 * @param int       $rate  Tax rate id.
	 */
	private function mug_refund( \WC_Order $order, int $rate = 4 ): \WC_Order_Refund {
		foreach ( $order->get_items() as $id => $item ) {
			return $this->refund(
				$order,
				'13.56',
				array(
					$id => array(
						'qty'          => 1,
						'refund_total' => 12,
						'refund_tax'   => array( $rate => 1.56 ),
					),
				)
			);
		}
		$this->fail( 'no item' );
	}

	private function record( \WC_Order $order, string $status, string $tenant = self::TENANT ): void {
		Ledger::insert(
			array(
				'tenant_id'  => $tenant,
				'doc_type'   => 'order',
				'doc_id'     => $order->get_id(),
				'order_id'   => $order->get_id(),
				'doc_number' => (string) $order->get_id(),
				'doc_date'   => '2026-01-01 00:00:00',
				'wc_total'   => '51.9800',
				'currency'   => 'CAD',
				'reference'  => 'WC-' . $order->get_id(),
				'status'     => $status,
				'reason'     => 'skipped' === $status ? 'currency' : null,
			)
		);
	}

	/**
	 * Status and reason.
	 *
	 * @param \WC_Order_Refund|int $refund Refund or id.
	 * @return array{0:string,1:?string}
	 */
	private function decide( $refund ): array {
		$answer = Eligibility::refund( is_int( $refund ) ? $refund : $refund->get_id(), self::TENANT );
		return array( $answer['status'], $answer['reason'] );
	}

	public function test_row_1_deleted_refund_and_trashed_order(): void {
		$order  = $this->order_1001();
		$refund = $this->mug_refund( $order );
		$id     = $refund->get_id();
		$refund->delete( true );
		$this->assertSame( array( 'skipped', 'deleted' ), $this->decide( $id ) );

		$order2  = $this->order_1001();
		$refund2 = $this->mug_refund( $order2 );
		$order2->delete( false );
		$this->assertSame( array( 'skipped', 'deleted' ), $this->decide( $refund2 ) );
		$this->assertSame( array( 'skipped', 'deleted' ), $this->decide( $order2->get_id() ) );
	}

	public function test_row_2_before_start_even_with_record(): void {
		$order  = $this->order_1001();
		$refund = $this->mug_refund( $order );
		$this->record( $order, 'created' );
		// A fixed far-future date: the refund is dated now, so it stays before the start date.
		Settings::update( array( 'start_date' => '2999-01-01' ) );
		$this->assertSame( array( 'skipped', 'before_start' ), $this->decide( $refund ) );
	}

	public function test_row_3a_order_removed(): void {
		$order = $this->order_1001();
		$order->set_date_created( '2025-12-31 12:00:00' );
		$order->save();
		$refund = $this->mug_refund( $order );
		Settings::update( array( 'removed_before' => '2026-01-01' ) );
		$this->assertSame( array( 'needs_manual', 'order_removed' ), $this->decide( $refund ) );
	}

	public function test_row_3_order_skipped(): void {
		$order  = $this->order_1001();
		$refund = $this->mug_refund( $order );
		$this->record( $order, 'skipped' );
		$this->assertSame( array( 'skipped', 'order_skipped' ), $this->decide( $refund ) );
	}

	public function test_row_3_no_record_and_order_before_start(): void {
		$order = $this->order_1001();
		$order->set_date_created( '2025-12-31 12:00:00' );
		$order->save();
		$refund = $this->mug_refund( $order );
		Settings::update( array( 'start_date' => '2026-01-01' ) );
		// The refund itself is dated now, so only the order is before the start date.
		$this->assertSame( array( 'skipped', 'order_skipped' ), $this->decide( $refund ) );
	}

	public function test_row_4_order_handled(): void {
		$order  = $this->order_1001();
		$refund = $this->mug_refund( $order );
		$this->record( $order, 'handled' );
		$this->assertSame( array( 'needs_manual', 'order_handled' ), $this->decide( $refund ) );
	}

	public function test_row_5_no_record_waits(): void {
		$order  = $this->order_1001();
		$refund = $this->mug_refund( $order );
		$this->assertSame( array( 'waiting_order', null ), $this->decide( $refund ) );
	}

	/**
	 * Order not in Xero yet.
	 *
	 * @dataProvider not_yet_sent
	 * @param string $status Order record status.
	 */
	public function test_row_5_order_not_in_xero( string $status ): void {
		$order  = $this->order_1001();
		$refund = $this->mug_refund( $order );
		$this->record( $order, $status );
		$this->assertSame( array( 'waiting_order', null ), $this->decide( $refund ) );
	}

	/**
	 * Data set.
	 *
	 * @return array<string, array{0:string}>
	 */
	public static function not_yet_sent(): array {
		return array(
			'waiting'     => array( 'waiting' ),
			'sending'     => array( 'sending' ),
			'failed'      => array( 'failed' ),
			'needs_check' => array( 'needs_check' ),
		);
	}

	public function test_row_5_other_tenant_does_not_count(): void {
		$order  = $this->order_1001();
		$refund = $this->mug_refund( $order );
		$this->record( $order, 'created', 'other' );
		$this->assertSame( array( 'waiting_order', null ), $this->decide( $refund ) );
	}

	public function test_row_6_no_lines(): void {
		$order  = $this->order_1001();
		$refund = $this->refund( $order, '5.00' );
		$this->record( $order, 'created' );
		$this->assertSame( array( 'needs_manual', 'no_lines' ), $this->decide( $refund ) );
	}

	public function test_row_7_unmapped_tax_set(): void {
		$order  = $this->order_1001();
		$refund = $this->mug_refund( $order, 9 );
		$this->record( $order, 'created' );
		$answer = Eligibility::refund( $refund->get_id(), self::TENANT );
		$this->assertSame( 'needs_mapping', $answer['status'] );
		// Rate 9 has no tax_map entry, so the one missing entry is the tax set CreditNoteBuilder passes on.
		$this->assertSame( array( 'tax:9' ), $answer['missing'] );
	}

	public function test_row_8_total_differs(): void {
		$order  = $this->order_1001();
		$id     = (int) array_key_first( $order->get_items() );
		$refund = $this->refund(
			$order,
			'20.00',
			array(
				$id => array(
					'qty'          => 1,
					'refund_total' => 12,
					'refund_tax'   => array( 4 => 1.56 ),
				),
			)
		);
		$this->record( $order, 'created' );
		$this->assertSame( array( 'needs_manual', 'total_differs' ), $this->decide( $refund ) );
	}

	/**
	 * Order in Xero.
	 *
	 * @dataProvider in_xero
	 * @param string $status Order record status.
	 */
	public function test_row_9_waiting( string $status ): void {
		$order  = $this->order_1001();
		$refund = $this->mug_refund( $order );
		$this->record( $order, $status );
		$answer = Eligibility::refund( $refund->get_id(), self::TENANT );
		$this->assertSame( 'waiting', $answer['status'] );
		$this->assertNull( $answer['reason'] );
		$this->assertSame( '13.5600', $answer['wc_total'] );
		$this->assertSame( (string) $refund->get_id(), $answer['doc_number'] );
		$this->assertSame( 'CAD', $answer['currency'] );
	}

	/**
	 * Data set.
	 *
	 * @return array<string, array{0:string}>
	 */
	public static function in_xero(): array {
		return array(
			'created'          => array( 'created' ),
			'created_mismatch' => array( 'created_mismatch' ),
			'found_existing'   => array( 'found_existing' ),
		);
	}

	public function test_rows_3_to_5_use_one_query_and_no_request(): void {
		global $wpdb;
		$order  = $this->order_1001();
		$refund = $this->mug_refund( $order );
		$this->record( $order, 'waiting' );
		$table = \Performant\AccountingSync\Lifecycle::records_table();
		$ours  = 0;
		$count = static function ( $sql ) use ( &$ours, $table ) {
			if ( false !== strpos( $sql, $table ) ) {
				++$ours;
			}
			return $sql;
		};
		$http  = 0;
		$block = static function () use ( &$http ) {
			++$http;
			return new \WP_Error( 'blocked', 'no' );
		};
		add_filter( 'query', $count );
		add_filter( 'pre_http_request', $block );
		$this->decide( $refund );
		remove_filter( 'query', $count );
		remove_filter( 'pre_http_request', $block );
		$this->assertSame( 1, $ours );
		$this->assertSame( 0, $http );
	}
}
