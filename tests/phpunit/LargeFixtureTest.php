<?php
/**
 * The budgets of SPEC §10 against the large fixture of §12: 99,000 records and 1,000 orders.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Admin\Screen;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Lock;
use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Jobs\SyncJob;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Tests\Support\QueryCount;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\OAuth;
use WP_REST_Request;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own table.

require_once __DIR__ . '/../fixtures/xero/XeroLab.php';
require_once __DIR__ . '/../fixtures/orders/LargeLedger.php';

/**
 * Query counts are asserted; time is only printed (QUALITY §5.3).
 */
final class LargeFixtureTest extends WP_UnitTestCase {

	/**
	 * The ids of the 1,000 seeded orders.
	 *
	 * @var int[]
	 */
	private static array $order_ids = array();

	/**
	 * The administrator's id.
	 *
	 * @var int
	 */
	private int $admin;

	public static function wpSetUpBeforeClass(): void {
		global $wpdb;
		if ( ! class_exists( 'WC_Order' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
		Lifecycle::install();
		$started = microtime( true );
		LargeLedger::seed_records( XeroLab::TENANT_ONE );
		$records = microtime( true ) - $started;

		self::$order_ids = LargeLedger::seed_orders();
		self::say( sprintf( 'seed: %d records in %.2f s, %d orders, %.2f s in all', LargeLedger::RECORDS, $records, count( self::$order_ids ), microtime( true ) - $started ) );
	}

	public static function wpTearDownAfterClass(): void {
		global $wpdb;
		LargeLedger::drop_orders( self::$order_ids );
		self::$order_ids = array();
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
	}

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		delete_option( Settings::STATE );
		delete_option( Settings::CACHE );
		delete_option( Settings::OPTION );
		Vault::forget();
		remove_action( 'woocommerce_order_status_changed', array( \Performant\AccountingSync\Watcher::class, 'on_status_changed' ), 10 );
		XeroLab::start();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $this->admin )->add_cap( 'manage_woocommerce' );
		if ( is_multisite() ) {
			grant_super_admin( $this->admin );
		}
		wp_set_current_user( $this->admin );
		OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
		XeroLab::set_connections( 'one' );
		OAuth::authorize_url( $this->admin );
		OAuth::callback( array( 'state' => (string) get_transient( 'perfacct_oauth_' . $this->admin ) ), $this->admin );
		as_unschedule_all_actions( Runner::SYNC_HOOK, array(), Runner::GROUP );
		Settings::update(
			array(
				'trigger_status'   => 'completed',
				'account_sales'    => '200',
				'account_shipping' => '260',
				'account_fees'     => '400',
				'tax_none'         => 'NONE',
				'tax_map'          => array( '4' => 'OUTPUT' ),
			)
		);
		Settings::update( array( 'confirmed_hash' => Mapping::hash() ) );
		Settings::set_sync_on( true );
		Clock::$fake_sleep = true;
	}

	public function tear_down(): void {
		XeroLab::stop();
		Vault::forget();
		Clock::reset();
		Lock::release( 'sync' );
		as_unschedule_all_actions( Runner::SYNC_HOOK, array(), Runner::GROUP );
		remove_all_filters( 'pre_http_request' );
		$_GET = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Print a line to the PHPUnit output.
	 *
	 * @param string $line The line.
	 */
	private static function say( string $line ): void {
		fwrite( STDERR, "\n[large fixture] " . $line . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}

	/**
	 * Run a step, print its wall time, return its result and its queries of ours.
	 *
	 * @param string   $name The check's name.
	 * @param callable $step What to run.
	 * @return array{0:mixed,1:array<int, array{0:string,1:float,2:string}>}
	 */
	private function measure( string $name, callable $step ): array {
		QueryCount::start();
		$started = microtime( true );
		$result  = $step();
		$elapsed = microtime( true ) - $started;
		$ours    = QueryCount::ours();
		self::say( sprintf( '%s: %.1f ms, %d queries of ours', $name, $elapsed * 1000, count( $ours ) ) );
		$this->assertGreaterThan( 0, count( $ours ), 'No query of ours was counted.' );
		return array( $result, $ours );
	}

	private function reconciliation(): string {
		$_GET['tab'] = 'reconciliation';
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	/**
	 * Record ids in the order the tab lists them.
	 *
	 * @param string $html The tab.
	 * @return int[]
	 */
	private function listed_ids( string $html ): array {
		preg_match_all( '/data-perfacct-record="(\d+)"/', $html, $found );
		return array_map( 'intval', $found[1] );
	}

	/**
	 * The ids the first page must list.
	 *
	 * @param string $where Extra condition.
	 * @return int[]
	 */
	private function expected_ids( string $where ): array {
		global $wpdb;
		$from = gmdate( 'Y-m-d H:i:s', Clock::now() - 31 * 86400 );
		$sql  = 'SELECT id FROM `' . Lifecycle::records_table() . "` WHERE tenant_id = %s AND doc_date >= %s {$where} ORDER BY doc_date DESC, id DESC LIMIT 50";
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, XeroLab::TENANT_ONE, $from ) ) );
	}

	/**
	 * Assert the first page of a view is 50 rows, newest first, within the budget.
	 *
	 * @param string $name  Check name.
	 * @param string $where Extra condition for the expected list.
	 */
	private function assert_first_page( string $name, string $where = '' ): void {
		list( $html, $ours ) = $this->measure( $name, fn() => $this->reconciliation() );
		$ids                 = $this->listed_ids( $html );
		$this->assertCount( 50, $ids );
		$this->assertSame( $this->expected_ids( $where ), $ids );
		$this->assertLessThanOrEqual( 10, count( $ours ), implode( "\n", array_column( $ours, 0 ) ) );
	}

	public function test_first_page_of_the_reconciliation_tab(): void {
		$this->assert_first_page( 'reconciliation first page' );
	}

	public function test_first_page_with_the_failed_filter(): void {
		$_GET['status'] = 'failed';
		$this->assert_first_page( 'reconciliation status=failed', "AND status = 'failed'" );
	}

	public function test_first_page_of_the_last_30_days(): void {
		$today        = gmdate( 'Y-m-d', Clock::now() );
		$_GET['from'] = gmdate( 'Y-m-d', Clock::now() - 30 * 86400 );
		$_GET['to']   = $today;
		$this->assert_first_page( 'reconciliation last 30 days' );
	}

	public function test_a_page_past_the_end_is_empty_and_cheap(): void {
		$request = new WP_REST_Request( 'GET', '/performant-accounting/v1/records' );
		$request->set_query_params( array( 'page' => '1000' ) );
		list( $response, $ours ) = $this->measure( 'GET /records?page=1000', fn() => rest_do_request( $request ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data()['rows'] );
		$this->assertLessThanOrEqual( 10, count( $ours ), implode( "\n", array_column( $ours, 0 ) ) );
	}

	public function test_mapping_tab_costs_12_queries_with_1000_orders_and_99000_records(): void {
		$orders = wc_get_orders(
			array(
				'status' => 'completed',
				'limit'  => -1,
				'return' => 'ids',
			)
		);
		$this->assertCount( 1000, $orders );
		Settings::update_cache(
			array(
				'tax_sets'   => array(
					'4' => array(
						'rates'  => array(
							array(
								'id'      => 4,
								'name'    => 'HST',
								'percent' => '5',
							),
						),
						'orders' => 1000,
					),
				),
				'scanned_at' => gmdate( 'Y-m-d H:i:s', Clock::now() - 600 ),
			)
		);
		$_GET['tab'] = 'mapping';

		list( , $ours ) = $this->measure(
			'mapping tab',
			function () {
				ob_start();
				Screen::render();
				return ob_get_clean();
			}
		);
		$this->assertLessThanOrEqual( 12, count( $ours ), implode( "\n", array_column( $ours, 0 ) ) );
	}

	/**
	 * A completed order of 10.00 with a waiting record older than the whole seed, so it is sent first.
	 *
	 * @param int $n Its number.
	 */
	private function waiting_order( int $n ): void {
		$line = new \WC_Order_Item_Product();
		$line->set_name( 'Blue Mug' );
		$line->set_quantity( 1 );
		$line->set_subtotal( '10' );
		$line->set_total( '10' );
		$order = new \WC_Order();
		$order->set_currency( 'CAD' );
		$order->add_item( $line );
		$order->set_total( '10.00' );
		$order->set_status( 'completed' );
		$order->save();
		Ledger::insert(
			array(
				'tenant_id'  => XeroLab::TENANT_ONE,
				'doc_type'   => 'order',
				'doc_id'     => $order->get_id(),
				'order_id'   => $order->get_id(),
				'doc_number' => (string) $order->get_order_number(),
				'doc_date'   => gmdate( 'Y-m-d H:i:s', Clock::now() - 500 * 86400 + $n ),
				'wc_total'   => '10.0000',
				'currency'   => 'CAD',
				'reference'  => Ledger::reference( $order ),
				'status'     => 'waiting',
				'reason'     => null,
			)
		);
	}

	public function test_one_batch_over_the_waiting_records_stays_in_20_calls_and_20_seconds(): void {
		foreach ( range( 1, 25 ) as $n ) {
			$this->waiting_order( $n );
		}
		$times = array();
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$times ) {
				$times[] = Clock::now();
				return $pre;
			},
			0
		);
		$start  = Clock::now();
		$before = count( XeroLab::requests() );

		list( $result ) = $this->measure( 'SyncJob batch', fn() => SyncJob::batch() );
		$this->assertGreaterThan( 0, $result['calls'], 'The batch sent nothing.' );
		$this->assertLessThanOrEqual( 20, $result['calls'] );
		$this->assertLessThanOrEqual( 20, count( XeroLab::requests() ) - $before );
		$this->assertNotEmpty( $times );
		$this->assertLessThanOrEqual( $start + SyncJob::SECS, max( $times ), 'A call started after 20 seconds.' );
	}

	public function test_status_counts_99000_records_and_the_ledger_is_not_full(): void {
		list( $response ) = $this->measure( 'GET /status', fn() => rest_do_request( new WP_REST_Request( 'GET', '/performant-accounting/v1/status' ) ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 99000, array_sum( array_column( Ledger::summary( XeroLab::TENANT_ONE ), 'n' ) ) );
		$this->assertNotSame( 6, $data['header']['line'], 'The ledger is under the cap.' );
		$this->assertFalse( Ledger::at_cap() );
		$this->assertNotEmpty( $data['counts'], 'The default period has counts.' );
	}
}
