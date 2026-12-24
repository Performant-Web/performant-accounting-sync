<?php
/**
 * ScanJob tests.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Jobs;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Jobs\ScanJob;
use Performant\AccountingSync\Settings;
use WP_UnitTestCase;

/**
 * Covers the scan's sets, batches, statuses and window.
 */
class ScanJobTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WC_Order_Item_Product' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		Settings::update( array( 'trigger_status' => 'completed' ) );
		Settings::update_state( array( 'jobs' => null ) );
		Settings::update_cache( array( 'tax_sets' => null ) );
		as_unschedule_all_actions( ScanJob::HOOK, null, 'perfacct' );
	}

	public function tear_down(): void {
		Clock::reset();
		remove_all_filters( 'woocommerce_order_get_items' );
		parent::tear_down();
	}

	private function order( array $total, string $status = 'completed', int $age_days = 1 ): int {
		$order = new \WC_Order();
		$item  = new \WC_Order_Item_Product();
		$item->set_taxes(
			array(
				'total'    => $total,
				'subtotal' => $total,
			)
		);
		$order->add_item( $item );
		$order->set_status( $status );
		$order->set_date_created( Clock::now() - $age_days * DAY_IN_SECONDS );
		return $order->save();
	}

	/**
	 * Start a scan and let Action Scheduler's runner process it, as WP-Cron would.
	 *
	 * @return int Number of batch actions that completed.
	 */
	private function run_all(): int {
		$this->assertTrue( ScanJob::start() );
		$runs = 0;
		while ( $runs < 20 && $this->scan_queued() ) {
			\ActionScheduler::runner()->run( 'test' );
			++$runs;
		}
		return count( $this->scan_actions( \ActionScheduler_Store::STATUS_COMPLETE ) );
	}

	/**
	 * Drive the batches without the runner: the test's clock is ahead of real time, so a
	 * successor scheduled at the test clock is not yet due for the runner.
	 *
	 * @return int Number of batches run.
	 */
	private function run_batches_directly(): int {
		$this->assertTrue( ScanJob::start() );
		$batches = 0;
		while ( $batches < 20 && Runner::pending( ScanJob::HOOK ) ) {
			as_unschedule_all_actions( ScanJob::HOOK, null, 'perfacct' );
			ScanJob::batch();
			++$batches;
		}
		return $batches;
	}

	private function scan_queued(): bool {
		return array() !== $this->scan_actions( \ActionScheduler_Store::STATUS_PENDING );
	}

	/**
	 * Action ids for the scan hook with the given status.
	 *
	 * @param string $status Action Scheduler status.
	 * @return array<int, int>
	 */
	private function scan_actions( string $status ): array {
		return as_get_scheduled_actions(
			array(
				'hook'     => ScanJob::HOOK,
				'group'    => 'perfacct',
				'status'   => $status,
				'per_page' => -1,
			),
			'ids'
		);
	}

	private function sets(): array {
		return Settings::cache()['tax_sets'] ?? array();
	}

	public function test_finds_sets_with_rates_and_counts(): void {
		$a = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate'      => '20.0000',
				'tax_rate_name' => 'VAT',
			)
		);
		$this->order( array( $a => '1.00' ) );
		$this->order( array( $a => '2.00' ) );
		$this->order( array() );
		$this->run_all();
		$sets = $this->sets();
		$this->assertSame( array( '', (string) $a ), array_map( 'strval', array_keys( $sets ) ) );
		$this->assertSame( 2, $sets[ (string) $a ]['orders'] );
		$this->assertSame( 'VAT', $sets[ (string) $a ]['rates'][0]['name'] );
		$this->assertSame( 1, $sets['']['orders'] );
		$this->assertArrayHasKey( 'scanned_at', Settings::cache() );
		$this->assertSame( 'done', Runner::progress( 'scan' )['status'] );
	}

	public function test_deleted_rate_is_named_by_id(): void {
		$this->order( array( 987654 => '1.00' ) );
		$this->run_all();
		$this->assertSame( '#987654', $this->sets()['987654']['rates'][0]['name'] );
	}

	public function test_batches_of_200(): void {
		for ( $i = 0; $i < 401; $i++ ) {
			$this->order( array( 4 => '1.00' ) );
		}
		$this->assertSame( 3, $this->run_all() );
		$this->assertSame( 401, $this->sets()['4']['orders'] );
	}

	public function test_time_budget_stops_early_without_double_counting(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->order( array( 4 => '1.00' ) );
		}
		$GLOBALS['perfacct_off'] = 0;
		add_filter(
			'woocommerce_order_get_items',
			static function ( $items ) {
				Clock::set_offset( 21 + $GLOBALS['perfacct_off'] );
				$GLOBALS['perfacct_off'] += 21;
				return $items;
			},
			10,
			1
		);
		$batches = $this->run_batches_directly();
		$this->assertGreaterThan( 1, $batches );
		$this->assertSame( 5, $this->sets()['4']['orders'] );
	}

	public function test_statuses_and_window(): void {
		$this->order( array( 4 => '1.00' ), 'processing' );
		$this->order( array( 5 => '1.00' ), 'completed', 31 );
		$this->order( array( 6 => '1.00' ), 'completed', 15 );
		$this->run_all();
		$this->assertSame( array( '6' ), array_map( 'strval', array_keys( $this->sets() ) ) );

		Settings::update( array( 'trigger_status' => 'processing' ) );
		$this->order( array( 7 => '1.00' ), 'completed' );
		$this->run_all();
		$this->assertEqualsCanonicalizing( array( '4', '6', '7' ), array_map( 'strval', array_keys( $this->sets() ) ) );

		Settings::update( array( 'start_date' => gmdate( 'Y-m-d', Clock::now() - 10 * DAY_IN_SECONDS ) ) );
		$this->run_all();
		$this->assertEqualsCanonicalizing( array( '4', '7' ), array_map( 'strval', array_keys( $this->sets() ) ) );
	}

	public function test_start_while_running_and_note_sets(): void {
		$this->assertTrue( ScanJob::start() );
		$this->assertFalse( ScanJob::start() );

		Settings::update_cache(
			array(
				'tax_sets' => array(
					'4' => array(
						'rates'  => array(),
						'orders' => 3,
					),
				),
			)
		);
		$order = new \WC_Order();
		foreach ( array( 4, 9 ) as $id ) {
			$item = new \WC_Order_Item_Product();
			$item->set_taxes(
				array(
					'total'    => array( $id => '1.00' ),
					'subtotal' => array( $id => '1.00' ),
				)
			);
			$order->add_item( $item );
		}
		ScanJob::note_sets( $order );
		$sets = $this->sets();
		$this->assertSame( 3, $sets['4']['orders'] );
		$this->assertSame( 1, $sets['9']['orders'] );
	}

	public function test_start_leaves_exactly_one_pending_action(): void {
		$this->assertTrue( ScanJob::start() );
		$this->assertCount( 1, $this->scan_actions( \ActionScheduler_Store::STATUS_PENDING ) );
	}

	public function test_start_fails_when_no_action_is_stored(): void {
		Events::clear();
		add_filter( 'pre_as_schedule_single_action', '__return_zero' );
		$this->assertFalse( ScanJob::start() );
		remove_filter( 'pre_as_schedule_single_action', '__return_zero' );

		$this->assertSame( 'failed', Runner::progress( 'scan' )['status'] );
		$lines = array_filter(
			Events::lines(),
			static fn( $l ) => 'scan' === ( $l['type'] ?? '' )
		);
		$this->assertCount( 1, $lines );
	}
}
