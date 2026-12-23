<?php
/**
 * Eligibility tests: every line of the F4 order table, first match wins, and the refreshed fields.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Eligibility;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Tests\Builder\BuilderCase;

require_once __DIR__ . '/Builder/BuilderCase.php';

/**
 * Covers Eligibility::order(), with the lab lists cached (base currency CAD) and the mapping complete.
 */
class EligibilityTest extends BuilderCase {

	public function set_up(): void {
		parent::set_up();
		$lists                 = (array) Settings::cache()['lists'];
		$lists['organisation'] = array(
			'name'          => 'Lab Co',
			'base_currency' => 'CAD',
		);
		Settings::update_cache( array( 'lists' => $lists ) );
	}

	/**
	 * Order #1001: a mug line and taxed shipping, totals equal.
	 *
	 * @param string $status   Status.
	 * @param string $currency Currency.
	 */
	private function order_1001( string $status = 'completed', string $currency = 'CAD' ): \WC_Order {
		$ship = new \WC_Order_Item_Shipping();
		$ship->set_method_title( 'Flat rate' );
		$ship->set_total( '10.00' );
		$ship->set_taxes( array( 'total' => array( 4 => '1.30' ) ) );
		$order = $this->order( array( $this->product_item( 'Blue Mug', 3, '36', array( 4 => '4.68' ) ), $ship ), '4.68', '51.98' );
		$order->set_shipping_tax( '1.30' );
		return $this->finish( $order, $status, $currency );
	}

	/**
	 * Set status and currency, and save.
	 *
	 * @param \WC_Order $order    Order.
	 * @param string    $status   Status.
	 * @param string    $currency Currency.
	 */
	private function finish( \WC_Order $order, string $status = 'completed', string $currency = 'CAD' ): \WC_Order {
		$order->set_currency( $currency );
		$order->set_status( $status );
		$order->save();
		return $order;
	}

	/**
	 * Status and reason only.
	 *
	 * @param \WC_Order|int $order Order or id.
	 * @return array{0:string,1:?string}
	 */
	private function decide( $order ): array {
		$answer = Eligibility::order( is_int( $order ) ? $order : $order->get_id() );
		return array( $answer['status'], $answer['reason'] );
	}

	public function test_row_1_deleted_order(): void {
		$order = $this->order_1001();
		$id    = $order->get_id();
		$order->delete( true );
		$answer = Eligibility::order( $id );
		$this->assertSame( array( 'skipped', 'deleted' ), array( $answer['status'], $answer['reason'] ) );
		$this->assertSame( '0.0000', $answer['wc_total'] );
		$this->assertSame( '', $answer['doc_number'] );
		$this->assertSame( '', $answer['currency'] );
		$this->assertSame( array( 'skipped', 'deleted' ), $this->decide( 999999 ) );
	}

	public function test_row_1_trashed_order(): void {
		$order = $this->order_1001();
		$order->delete( false );
		$this->assertSame( array( 'skipped', 'deleted' ), $this->decide( $order->get_id() ) );
	}

	public function test_row_1_refund_id_is_not_an_order(): void {
		$order  = $this->order_1001();
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '5.00',
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$this->assertSame( array( 'skipped', 'deleted' ), $this->decide( $refund->get_id() ) );
	}

	public function test_row_2_before_start(): void {
		$start = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->setTime( 0, 0 );
		Settings::update( array( 'start_date' => $start->format( 'Y-m-d' ) ) );
		$order = $this->order_1001();
		$order->set_date_created( $start->getTimestamp() - 1 );
		$order->save();
		$this->assertSame( array( 'skipped', 'before_start' ), $this->decide( $order ) );

		$order->set_date_created( $start->getTimestamp() );
		$order->save();
		$this->assertSame( array( 'waiting', null ), $this->decide( $order ) );
	}

	public function test_empty_start_date_lets_an_old_order_through(): void {
		$order = $this->order_1001();
		$order->set_date_created( strtotime( '2020-01-01 12:00:00' ) );
		$order->save();
		$this->assertSame( array( 'waiting', null ), $this->decide( $order ) );
	}

	public function test_row_3_status_changed(): void {
		$this->assertSame( array( 'skipped', 'status_changed' ), $this->decide( $this->order_1001( 'processing' ) ) );
		$this->assertSame( array( 'skipped', 'status_changed' ), $this->decide( $this->order_1001( 'refunded' ) ) );
	}

	public function test_trigger_processing_accepts_processing_and_completed(): void {
		Settings::update( array( 'trigger_status' => 'processing' ) );
		$this->assertSame( array( 'waiting', null ), $this->decide( $this->order_1001( 'processing' ) ) );
		$this->assertSame( array( 'waiting', null ), $this->decide( $this->order_1001( 'completed' ) ) );
		$this->assertSame( array( 'skipped', 'status_changed' ), $this->decide( $this->order_1001( 'on-hold' ) ) );
	}

	public function test_row_4_currency(): void {
		$answer = Eligibility::order( $this->order_1001( 'completed', 'USD' )->get_id() );
		$this->assertSame( array( 'skipped', 'currency' ), array( $answer['status'], $answer['reason'] ) );
		$this->assertSame( 'USD', $answer['currency'] );
	}

	public function test_row_4_no_cached_organisation(): void {
		$lists = (array) Settings::cache()['lists'];
		unset( $lists['organisation'] );
		Settings::update_cache( array( 'lists' => $lists ) );
		$this->assertSame( array( 'skipped', 'currency' ), $this->decide( $this->order_1001() ) );
	}

	public function test_row_5_zero_total(): void {
		$order = $this->finish( $this->order( array( $this->product_item( 'Free', 1, '0', array() ) ), '0', '0.00' ) );
		$this->assertSame( array( 'skipped', 'zero_total' ), $this->decide( $order ) );
	}

	public function test_row_6_needs_mapping(): void {
		$order  = $this->finish( $this->order( array( $this->product_item( 'A', 1, '10', array( 9 => '1.00' ) ) ), '1.00', '11.00' ) );
		$answer = Eligibility::order( $order->get_id() );
		$this->assertSame( 'needs_mapping', $answer['status'] );
		$this->assertNull( $answer['reason'] );
		$this->assertSame( array( 'tax:9' ), $answer['missing'] );
	}

	public function test_row_7_total_differs(): void {
		$items = array(
			$this->product_item( 'A', 1, '10', array( 4 => '1.00' ) ),
			$this->product_item( 'B', 1, '20', array( 4 => '1.00' ) ),
		);
		$order = $this->finish( $this->order( $items, '2.05', '32.05' ) );
		$this->assertSame( array( 'needs_manual', 'total_differs' ), $this->decide( $order ) );
	}

	public function test_row_8_waiting_with_document_fields(): void {
		$order  = $this->order_1001();
		$answer = Eligibility::order( $order->get_id() );
		$this->assertSame(
			array(
				'status'     => 'waiting',
				'reason'     => null,
				'missing'    => array(),
				'wc_total'   => '51.9800',
				'doc_number' => (string) $order->get_order_number(),
				'currency'   => 'CAD',
				'doc_date'   => gmdate( 'Y-m-d H:i:s', $order->get_date_created()->getTimestamp() ),
			),
			$answer
		);
	}

	public function test_first_match_wins(): void {
		$trashed = $this->order_1001( 'completed', 'USD' );
		$trashed->delete( false );
		$this->assertSame( array( 'skipped', 'deleted' ), $this->decide( $trashed->get_id() ) );

		$unmapped = $this->finish( $this->order( array( $this->product_item( 'A', 1, '10', array( 9 => '1.00' ) ) ), '1.00', '11.00' ), 'completed', 'USD' );
		$this->assertSame( array( 'skipped', 'currency' ), $this->decide( $unmapped ) );
	}

	public function test_document_fields_follow_an_edit(): void {
		$order = $this->order_1001();
		$first = Eligibility::order( $order->get_id() );
		$this->assertSame( '51.9800', $first['wc_total'] );

		$order->set_total( '60.12' );
		$order->set_currency( 'EUR' );
		$order->save();
		$number = static function () {
			return 'A-77';
		};
		add_filter( 'woocommerce_order_number', $number );
		$second = Eligibility::order( $order->get_id() );
		remove_filter( 'woocommerce_order_number', $number );

		$this->assertSame( '60.1200', $second['wc_total'] );
		$this->assertSame( 'A-77', $second['doc_number'] );
		$this->assertSame( 'EUR', $second['currency'] );
	}
}
