<?php
/**
 * SyncJob tests: sending waiting orders, against the Xero lab and the test clock.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Jobs;

use Performant\AccountingSync\Contacts;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Lock;
use Performant\AccountingSync\Jobs\ReevaluateJob;
use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Jobs\SyncJob;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Tests\XeroLab;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\OAuth;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own tables.

require_once dirname( __DIR__, 2 ) . '/fixtures/xero/XeroLab.php';

/**
 * Covers SyncJob::batch().
 */
final class SyncJobTest extends WP_UnitTestCase {

	/**
	 * The record's status as each invoice POST left.
	 *
	 * @var string[]
	 */
	private array $sent_status = array();

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		Lifecycle::install();
		// DDL commits the test transaction: start a new one so parent::tear_down() rolls the test's rows back.
		$GLOBALS['wpdb']->query( 'START TRANSACTION' );
		// Items left committed by earlier DDL would join a new order that reuses their id.
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->prefix}woocommerce_order_items" );
		update_option( 'perfacct_site_key', '9f8e7d6c' );
		delete_option( Settings::STATE );
		delete_option( Settings::CACHE );
		delete_option( Settings::OPTION );
		Vault::forget();
		// These tests make their own records; Watcher would record the fixture orders too (WatcherTest covers it).
		remove_action( 'woocommerce_order_status_changed', array( \Performant\AccountingSync\Watcher::class, 'on_status_changed' ), 10 );
		as_unschedule_all_actions( Runner::SYNC_HOOK, array(), Runner::GROUP );
		XeroLab::start();
		OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
		OAuth::authorize_url( 1 );
		OAuth::callback( array( 'state' => (string) get_transient( 'perfacct_oauth_1' ) ), 1 );
		// Connect kicks a run; each test starts with none pending.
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
		$this->sent_status = array();
	}

	public function tear_down() {
		XeroLab::stop();
		Vault::forget();
		Clock::reset();
		Lock::release( 'sync' );
		as_unschedule_all_actions( Runner::SYNC_HOOK, array(), Runner::GROUP );
		as_unschedule_all_actions( ReevaluateJob::HOOK, array(), Runner::GROUP );
		Runner::set_progress( 'reevaluate', null );
		wp_set_current_user( 0 );
		remove_all_actions( 'perfacct_entry_created' );
		remove_all_actions( 'perfacct_send_failed' );
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
	}

	/**
	 * Order #1001 style: 51.98 in CAD, completed, with a waiting record.
	 *
	 * @param string $date The record's doc_date.
	 * @return array{0:int,1:\WC_Order}
	 */
	private function waiting( string $date = '2026-01-01 00:00:00' ): array {
		$ship = new \WC_Order_Item_Shipping();
		$ship->set_method_title( 'Flat rate' );
		$ship->set_total( '10.00' );
		$ship->set_taxes( array( 'total' => array( 4 => '1.30' ) ) );
		$line = new \WC_Order_Item_Product();
		$line->set_name( 'Blue Mug' );
		$line->set_quantity( 3 );
		$line->set_subtotal( '36' );
		$line->set_total( '36' );
		$line->set_taxes(
			array(
				'total'    => array( 4 => '4.68' ),
				'subtotal' => array( 4 => '4.68' ),
			)
		);
		$line->set_total_tax( '4.68' );
		$order = new \WC_Order();
		$order->set_currency( 'CAD' );
		$order->add_item( $line );
		$order->add_item( $ship );
		$order->set_cart_tax( '4.68' );
		$order->set_shipping_tax( '1.30' );
		$order->set_total( '51.98' );
		$order->set_status( 'completed' );
		$order->save();
		$res = Ledger::insert(
			array(
				'tenant_id'  => XeroLab::TENANT_ONE,
				'doc_type'   => 'order',
				'doc_id'     => $order->get_id(),
				'order_id'   => $order->get_id(),
				'doc_number' => (string) $order->get_order_number(),
				'doc_date'   => $date,
				'wc_total'   => '51.9800',
				'currency'   => 'CAD',
				'reference'  => Ledger::reference( $order ),
				'status'     => 'waiting',
				'reason'     => null,
			)
		);
		return array( $res['id'], $order );
	}

	private function status( int $id ): string {
		return (string) Ledger::get( $id )['status'];
	}

	/**
	 * Invoice requests seen by the lab.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function invoice_posts(): array {
		return array_values( array_filter( XeroLab::requests(), static fn( $r ) => 'POST' === $r['method'] && '/api.xro/2.0/Invoices' === $r['path'] ) );
	}

	private function next_action(): ?int {
		$ids = as_get_scheduled_actions(
			array(
				'hook'   => Runner::SYNC_HOOK,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		if ( ! $ids ) {
			return null;
		}
		return (int) \ActionScheduler::store()->get_date( $ids[0] )->getTimestamp();
	}

	private function pending_count(): int {
		return count(
			as_get_scheduled_actions(
				array(
					'hook'   => Runner::SYNC_HOOK,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			)
		);
	}

	public function test_order_is_sent_as_sending_then_created(): void {
		list( $id, $order ) = $this->waiting();
		$fired              = array();
		add_action(
			'perfacct_entry_created',
			static function ( $rid, $xid ) use ( &$fired ) {
				$fired[] = array( $rid, $xid );
			},
			10,
			2
		);
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $id ) {
				if ( str_contains( $url, '/Invoices' ) ) {
					$this->sent_status[] = $this->status( $id );
				}
				return $pre;
			},
			0,
			3
		);
		$result = SyncJob::batch();

		$this->assertNull( $result['stopped'] );
		$posts = $this->invoice_posts();
		$this->assertCount( 1, $posts );
		$this->assertStringEndsWith( '-o-' . $order->get_id() . '-1', $posts[0]['idempotency_key'] );
		$body = json_decode( $posts[0]['json'], true );
		$this->assertSame( 'DRAFT', $body['Status'] );
		$this->assertSame( Ledger::reference( $order ), $body['Reference'] );
		$this->assertSame( array( 'sending' ), $this->sent_status );
		$row = Ledger::get( $id );
		$this->assertSame( 'created', $row['status'] );
		$this->assertSame( 'INV-1', $row['xero_number'] );
		$this->assertSame( 'a0000000-0000-4000-8000-000000000001', $row['xero_id'] );
		$this->assertSame( 'none', $row['wc_change'] );
		$this->assertSame( array( array( $id, $row['xero_id'] ) ), $fired );
	}

	public function test_nothing_is_sent_before_confirm(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->waiting();
		}
		Settings::update( array( 'confirmed_hash' => '' ) );
		SyncJob::batch();
		$this->assertCount( 0, $this->invoice_posts() );
		$this->assertNull( $this->next_action() );

		Settings::update( array( 'confirmed_hash' => Mapping::hash() ) );
		SyncJob::batch();
		$this->assertCount( 3, $this->invoice_posts() );
	}

	public function test_a_batch_is_20_calls_spaced_by_a_second(): void {
		for ( $i = 0; $i < 45; $i++ ) {
			$this->waiting( gmdate( 'Y-m-d H:i:s', 1700000000 + $i ) );
		}
		$times  = array();
		$before = count( XeroLab::requests() );
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$times ) {
				$times[] = Clock::now();
				return $pre;
			},
			0
		);
		$start  = Clock::now();
		$result = SyncJob::batch();

		$this->assertLessThanOrEqual( 20, $result['calls'] );
		$this->assertGreaterThan( 5, count( $times ) );
		$this->assertLessThanOrEqual( 20, count( XeroLab::requests() ) - $before );
		$this->assertSame( count( $times ), count( array_unique( $times ) ) );
		$this->assertSame( 1, $this->pending_count() );
		$this->assertGreaterThanOrEqual( $start + 60, (int) $this->next_action() );
		$this->assertLessThan( $start + 600, (int) $this->next_action() );
	}

	/**
	 * The times of the HTTP calls, as the test clock saw them.
	 *
	 * @param array<int, array{0:int,1:string}> $log Filled with time and URL (by reference).
	 */
	private function log_calls( array &$log ): void {
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$log ) {
				$log[] = array( Clock::now(), (string) $url );
				return $pre;
			},
			0,
			3
		);
	}

	public function test_a_mapped_contact_costs_no_pause_so_a_batch_sends_20(): void {
		for ( $i = 0; $i < 25; $i++ ) {
			$this->waiting( gmdate( 'Y-m-d H:i:s', 1700000000 + $i ) );
		}
		Contacts::resolve_shared( OAuth::client(), XeroLab::TENANT_ONE );
		$log = array();
		$this->log_calls( $log );
		$start  = Clock::now();
		$result = SyncJob::batch();

		$this->assertSame( 20, $result['calls'] );
		$this->assertCount( 20, $log );
		$this->assertCount( 20, $this->invoice_posts() );
		$this->assertSame( 20, Ledger::count_status( XeroLab::TENANT_ONE, 'created' ) );
		$this->assertLessThanOrEqual( 19, Clock::now() - $start );
	}

	public function test_an_unmapped_contact_lookup_and_post_are_a_second_apart(): void {
		$this->waiting( '2026-01-01 00:00:00' );
		$this->waiting( '2026-01-02 00:00:00' );
		$log = array();
		$this->log_calls( $log );
		SyncJob::batch();

		$this->assertGreaterThanOrEqual( 3, count( $log ) );
		$this->assertStringContainsString( '/Contacts', $log[0][1] );
		$this->assertStringContainsString( '/Invoices', $log[1][1] );
		$this->assertSame( $log[0][0] + 1, $log[1][0] );
		$this->assertStringContainsString( '/Invoices', $log[2][1] );
		$this->assertSame( $log[1][0] + 1, $log[2][0] );
	}

	public function test_an_odd_cent_total_is_compared_rounded_half_up(): void {
		$line = new \WC_Order_Item_Product();
		$line->set_name( 'Odd cent' );
		$line->set_quantity( 1 );
		$line->set_subtotal( '10.005' );
		$line->set_total( '10.005' );
		$order = new \WC_Order();
		$order->set_currency( 'CAD' );
		$order->add_item( $line );
		$order->set_status( 'completed' );
		$order->save();
		// WooCommerce rounds on set_total(); a stored 10.005 reaches the plugin as this string.
		add_filter(
			'woocommerce_order_get_total',
			static function () {
				return '10.005';
			}
		);
		$res = Ledger::insert(
			array(
				'tenant_id'  => XeroLab::TENANT_ONE,
				'doc_type'   => 'order',
				'doc_id'     => $order->get_id(),
				'order_id'   => $order->get_id(),
				'doc_number' => (string) $order->get_order_number(),
				'doc_date'   => '2026-01-01 00:00:00',
				'wc_total'   => '10.0100',
				'currency'   => 'CAD',
				'reference'  => Ledger::reference( $order ),
				'status'     => 'waiting',
				'reason'     => null,
			)
		);
		XeroLab::invoice_total( '10.01' );
		SyncJob::batch();
		$this->assertSame( 'created', $this->status( $res['id'] ) );
	}

	public function test_day_limit_pauses_until_00_05(): void {
		$this->waiting( '2026-01-01 00:00:00' );
		$this->waiting( '2026-01-02 00:00:00' );
		XeroLab::day_remaining( 50 );
		$result = SyncJob::batch();
		$this->assertSame( 'day_limit', $result['stopped'] );
		$this->assertCount( 1, $this->invoice_posts() );
		$pause = strtotime( Settings::state()['pause_until'] . ' UTC' );
		$this->assertSame( '00:05:00', gmdate( 'H:i:s', $pause ) );
		$this->assertGreaterThan( Clock::now(), $pause );
		$this->assertSame( $pause, $this->next_action() );

		Clock::sleep( ( $pause - Clock::now() + 1 ) * 1000000 );
		XeroLab::day_remaining( null );
		SyncJob::batch();
		$this->assertCount( 2, $this->invoice_posts() );
		$this->assertArrayNotHasKey( 'day_remaining', Settings::state() );
	}

	public function test_a_400_fails_the_record(): void {
		list( $id ) = $this->waiting();
		$failed     = array();
		add_action(
			'perfacct_send_failed',
			static function ( $rid, $message ) use ( &$failed ) {
				$failed[] = array( $rid, $message );
			},
			10,
			2
		);
		XeroLab::queue( 'invoice_create', array( '400-account' ) );
		SyncJob::batch();
		$row = Ledger::get( $id );
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( "Account code '999' is not a valid code", $row['message'] );
		$this->assertSame( array( array( $id, $row['message'] ) ), $failed );
	}

	/**
	 * A batch-level answer puts the record back and stops.
	 *
	 * @dataProvider batch_level_answers
	 *
	 * @param string[] $queue Queued answers.
	 * @param string   $stop  Expected stop.
	 */
	public function test_batch_level_answers_return_the_record_to_waiting( array $queue, string $stop ): void {
		list( $id ) = $this->waiting();
		$this->waiting( '2026-02-01 00:00:00' );
		XeroLab::queue( 'invoice_create', $queue );
		$result = SyncJob::batch();
		$this->assertSame( $stop, $result['stopped'] );
		$this->assertSame( 'waiting', $this->status( $id ) );
		$this->assertCount( count( $queue ), $this->invoice_posts() );
	}

	public function batch_level_answers(): array {
		return array(
			'401 twice' => array( array( '401', '401' ), 'connection' ),
			'403'       => array( array( '403' ), 'connection' ),
			'429'       => array( array( '429' ), 'rate_limited' ),
			'429 day'   => array( array( '429-day' ), 'day_limit' ),
		);
	}

	public function test_429_pauses_for_the_wait_and_the_day_to_00_05(): void {
		$this->waiting();
		XeroLab::queue( 'invoice_create', array( '429' ) );
		$now = Clock::now();
		SyncJob::batch();
		$this->assertEqualsWithDelta( $now + 30, strtotime( Settings::state()['pause_until'] . ' UTC' ), 2 );
	}

	public function test_401_twice_sets_the_connection_error(): void {
		$this->waiting();
		XeroLab::queue( 'invoice_create', array( '401', '401' ) );
		SyncJob::batch();
		$this->assertNotEmpty( Settings::state()['connection_error'] );
	}

	public function test_timeouts_leave_sending_and_stop_after_three(): void {
		$ids = array();
		for ( $i = 0; $i < 4; $i++ ) {
			list( $ids[] ) = $this->waiting( '2026-01-0' . ( $i + 1 ) . ' 00:00:00' );
		}
		XeroLab::queue( 'invoice_create', array( 'timeout', 'timeout', 'timeout' ) );
		$result = SyncJob::batch();
		$this->assertSame( 'no_answer', $result['stopped'] );
		$this->assertCount( 3, $this->invoice_posts() );
		$this->assertSame( array( 'sending', 'sending', 'sending', 'waiting' ), array_map( array( $this, 'status' ), $ids ) );
		$this->assertEqualsWithDelta( Clock::now() + 60, $this->next_action(), 2 );
	}

	public function test_sending_only_schedules_ten_minutes_after_sent_at(): void {
		list( $id ) = $this->waiting();
		XeroLab::queue( 'invoice_create', array( 'timeout' ) );
		SyncJob::batch();
		$this->assertSame( 'sending', $this->status( $id ) );
		$sent = strtotime( Ledger::get( $id )['sent_at'] . ' UTC' );
		$this->assertSame( $sent + 601, $this->next_action() );
	}

	public function test_an_order_that_left_the_trigger_status_is_skipped_without_a_call(): void {
		list( $id, $order ) = $this->waiting();
		$order->set_status( 'processing' );
		$order->save();
		SyncJob::batch();
		$row = Ledger::get( $id );
		$this->assertSame( 'skipped', $row['status'] );
		$this->assertSame( 'status_changed', $row['reason'] );
		$this->assertCount( 0, $this->invoice_posts() );
	}

	public function test_a_different_total_is_created_mismatch(): void {
		list( $id ) = $this->waiting();
		XeroLab::invoice_total( '52.00' );
		SyncJob::batch();
		$row = Ledger::get( $id );
		$this->assertSame( 'created_mismatch', $row['status'] );
		$this->assertSame( '52.0000', $row['xero_total'] );
		$this->assertSame( '51.9800', $row['wc_total'] );
	}

	public function test_an_order_cancelled_before_the_answer_is_stored_gets_wc_change(): void {
		list( $id, $order ) = $this->waiting();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( $order ) {
				if ( str_contains( $url, '/Invoices' ) ) {
					$fresh = wc_get_order( $order->get_id() );
					$fresh->set_status( 'cancelled' );
					$fresh->save();
				}
				return $pre;
			},
			0,
			3
		);
		SyncJob::batch();
		$this->assertSame( 'created', $this->status( $id ) );
		$this->assertSame( 'cancelled', Ledger::get( $id )['wc_change'] );
	}

	public function test_a_contact_time_out_three_runs_fails_the_record_without_an_invoice(): void {
		list( $id ) = $this->waiting();
		XeroLab::queue( 'contacts', array( 'timeout', 'timeout', 'timeout' ) );
		SyncJob::batch();
		$this->assertSame( 'waiting', $this->status( $id ) );
		SyncJob::batch();
		SyncJob::batch();
		$row = Ledger::get( $id );
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( "Couldn't confirm the contact in Xero", $row['message'] );
		$this->assertCount( 0, $this->invoice_posts() );
	}

	public function test_a_per_customer_contact_time_out_sends_no_invoice_then_looks_up_by_email_first(): void {
		Settings::update( array( 'contact_mode' => 'per_customer' ) );
		Settings::update( array( 'confirmed_hash' => Mapping::hash() ) );
		list( $id, $order ) = $this->waiting();
		$order->set_billing_email( 'a@example.com' );
		$order->set_billing_first_name( 'Ada' );
		$order->save();
		XeroLab::queue( 'contact_create', array( 'timeout' ) );
		SyncJob::batch();
		$this->assertCount( 0, $this->invoice_posts() );
		$row = Ledger::get( $id );
		$this->assertSame( 'waiting', $row['status'] );
		$this->assertSame( '1', (string) $row['contact_fails'] );

		$seen = count( XeroLab::requests() );
		SyncJob::batch();
		$contacts = array_values( array_filter( array_slice( XeroLab::requests(), $seen ), static fn( $r ) => '/api.xro/2.0/Contacts' === $r['path'] ) );
		$this->assertSame( array( 'GET', 'POST' ), array_column( $contacts, 'method' ) );
		$this->assertSame( 'EmailAddress=="a@example.com"', $contacts[0]['where'] );
		$this->assertCount( 1, $this->invoice_posts() );
	}

	public function test_a_taken_lock_makes_no_call_and_schedules_one_run(): void {
		$this->waiting();
		Lock::acquire( 'sync', 600 );
		$result = SyncJob::batch();
		$this->assertSame( 'locked', $result['stopped'] );
		$this->assertCount( 0, $this->invoice_posts() );
		$this->assertSame( 1, $this->pending_count() );
		$this->assertEqualsWithDelta( Clock::now() + 60, $this->next_action(), 2 );
	}

	public function test_a_changed_site_address_switches_syncing_off(): void {
		$this->waiting();
		Settings::update_state( array( 'siteurl' => 'https://elsewhere.example' ) );
		SyncJob::batch();
		$this->assertCount( 0, $this->invoice_posts() );
		$this->assertFalse( Settings::sync_on() );
		$this->assertNotEmpty( Settings::state()['address_changed_at'] );
	}

	public function test_nothing_unsafe_is_ever_sent(): void {
		$this->waiting();
		$this->waiting( '2026-02-01 00:00:00' );
		XeroLab::queue( 'invoice_create', array( '500' ) );
		SyncJob::batch();
		SyncJob::batch();
		$allowed = array( 'Type', 'Status', 'Contact', 'Date', 'DueDate', 'Reference', 'CurrencyCode', 'LineAmountTypes', 'LineItems' );
		foreach ( $this->invoice_posts() as $post ) {
			$this->assertEqualsCanonicalizing( $allowed, array_keys( json_decode( $post['json'], true ) ) );
		}
		foreach ( XeroLab::requests() as $r ) {
			$this->assertContains( $r['method'], array( 'GET', 'POST' ) );
			$this->assertDoesNotMatchRegularExpression( '#Invoices/#', $r['path'] );
		}
	}

	/**
	 * POST a route as an administrator.
	 *
	 * @param string               $path Route path.
	 * @param array<string, mixed> $body JSON body.
	 */
	private function rest( string $path, array $body = array() ): \WP_REST_Response {
		if ( 0 === get_current_user_id() ) {
			$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
			get_user_by( 'id', $admin )->add_cap( 'manage_woocommerce' );
			if ( is_multisite() ) {
				grant_super_admin( $admin );
			}
			wp_set_current_user( $admin );
		}
		$request = new \WP_REST_Request( 'POST', '/performant-accounting/v1' . $path );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	/**
	 * A record in the status, for the order.
	 *
	 * @param int    $order_id Order id.
	 * @param int    $doc_id   Record's document id.
	 * @param string $status   Status.
	 */
	private function record( int $order_id, int $doc_id, string $status ): int {
		return (int) Ledger::insert(
			array(
				'tenant_id'  => XeroLab::TENANT_ONE,
				'doc_type'   => 'order',
				'doc_id'     => $doc_id,
				'order_id'   => $order_id,
				'doc_number' => (string) $doc_id,
				'doc_date'   => '2026-01-01 00:00:00',
				'wc_total'   => '51.9800',
				'currency'   => 'CAD',
				'reference'  => 'WC-' . $doc_id,
				'status'     => $status,
				'reason'     => null,
			)
		)['id'];
	}

	public function test_each_owner_event_schedules_one_run_a_minute_later(): void {
		$order  = $this->waiting()[1];
		$events = array(
			'sync-on'              => fn() => $this->rest( '/sync-on' ),
			'confirm'              => fn() => $this->rest( '/confirm', array( 'order' => $order->get_id() ) ),
			'connect'              => static function () {
				OAuth::disconnect();
				OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
				OAuth::authorize_url( 1 );
				OAuth::callback( array( 'state' => (string) get_transient( 'perfacct_oauth_1' ) ), 1 );
			},
			'lists/refresh'        => fn() => $this->rest( '/lists/refresh' ),
			'check-before-sending' => fn() => $this->rest( '/check-before-sending' ),
		);
		foreach ( $events as $name => $event ) {
			as_unschedule_all_actions( Runner::SYNC_HOOK, array(), Runner::GROUP );
			$event();
			$this->assertSame( 1, $this->pending_count(), $name );
			$this->assertEqualsWithDelta( Clock::now() + 60, (int) $this->next_action(), 2, $name );
			$event();
			$this->assertSame( 1, $this->pending_count(), $name . ' twice' );
		}
	}

	public function test_switching_on_after_the_address_changed_looks_everything_up_first(): void {
		$order    = $this->waiting()[1];
		$statuses = array( 'waiting', 'needs_mapping', 'failed', 'needs_check', 'created', 'created_mismatch', 'found_existing', 'handled', 'sending' );
		$ids      = array();
		foreach ( $statuses as $i => $status ) {
			$ids[ $status ] = $this->record( $order->get_id(), 7000 + $i, $status );
		}
		Settings::set_sync_on( false );
		Settings::update_state(
			array(
				'siteurl'            => 'http://old.example',
				'address_changed_at' => Clock::mysql(),
			)
		);

		$this->assertSame( 200, $this->rest( '/sync-on' )->get_status() );

		foreach ( $ids as $status => $id ) {
			$expected = in_array( $status, array( 'created', 'created_mismatch', 'found_existing', 'handled', 'sending' ), true ) ? 0 : 1;
			$this->assertSame( $expected, (int) Ledger::get( $id )['lookup_first'], $status );
		}
		$state = Settings::state();
		$this->assertSame( get_option( 'siteurl' ), $state['siteurl'] );
		$this->assertEmpty( $state['address_changed_at'] ?? null );
		$this->assertSame( 'running', Runner::progress( 'backfill' )['status'], 'Find past orders and refunds starts (F4 line 354).' );
	}

	public function test_a_restored_database_sends_nothing_twice_after_check_before_sending(): void {
		global $wpdb;
		$sent    = $this->waiting()[0];
		$retried = $this->waiting( '2026-01-02 00:00:00' )[0];
		Ledger::write( $retried, (int) Ledger::get( $retried )['version'], array( 'status' => 'failed' ) );
		$table  = Lifecycle::records_table();
		$backup = $wpdb->get_results( "SELECT * FROM `{$table}`", ARRAY_A );

		SyncJob::batch();
		$this->assertSame( 'created', $this->status( $sent ) );
		Ledger::write( $retried, (int) Ledger::get( $retried )['version'], array( 'status' => 'waiting' ) );
		SyncJob::batch();
		$this->assertSame( 'created', $this->status( $retried ) );
		$this->assertCount( 2, $this->invoice_posts() );

		$wpdb->query( "DELETE FROM `{$table}`" );
		foreach ( $backup as $row ) {
			$wpdb->insert( $table, $row );
		}
		$this->assertSame( 200, $this->rest( '/check-before-sending' )->get_status() );

		SyncJob::batch();
		$this->assertCount( 2, $this->invoice_posts() );
		$this->assertNotSame( 'waiting', $this->status( $sent ) );
		// Retry at attempt 2: by Ledger::write until the Reconciliation actions land.
		$row = Ledger::get( $retried );
		$this->assertSame( 'failed', $row['status'] );
		Ledger::write(
			$retried,
			(int) $row['version'],
			array(
				'status'  => 'waiting',
				'attempt' => 2,
			)
		);
		SyncJob::batch();
		$this->assertCount( 2, $this->invoice_posts() );
		$this->assertNotSame( 'waiting', $this->status( $retried ) );
	}

	public function test_saving_the_mapping_re_evaluates_needs_mapping_records(): void {
		$order = $this->waiting()[1];
		Settings::update( array( 'tax_map' => array() ) );
		$ids = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = $this->record( $order->get_id(), 8000 + $i, 'needs_mapping' );
		}
		$this->assertSame( 200, $this->rest( '/mapping', array( 'tax_map' => array( '4' => 'OUTPUT' ) ) )->get_status() );
		$this->assertSame( 0, $this->pending_count() );
		$this->assertTrue( Runner::pending( ReevaluateJob::HOOK ) );

		ReevaluateJob::batch();

		foreach ( $ids as $id ) {
			$this->assertSame( 'waiting', $this->status( $id ) );
		}
		$this->assertSame( 1, $this->pending_count() );
	}

	public function test_re_evaluation_runs_in_batches_of_200(): void {
		$order = $this->waiting()[1];
		Settings::update( array( 'tax_map' => array() ) );
		for ( $i = 0; $i < 450; $i++ ) {
			$this->record( $order->get_id(), 9000 + $i, 'needs_mapping' );
		}
		$this->rest( '/mapping', array( 'tax_map' => array( '4' => 'OUTPUT' ) ) );

		$reads = array();
		$more  = Runner::pending( ReevaluateJob::HOOK );
		for ( $i = 0; $i < 10 && $more; $i++ ) {
			as_unschedule_all_actions( ReevaluateJob::HOOK, array(), Runner::GROUP );
			$reads[] = ReevaluateJob::batch();
			$more    = Runner::pending( ReevaluateJob::HOOK );
		}
		$this->assertSame( array( 200, 200, 50 ), $reads );
		$this->assertSame( 0, Ledger::count_status( XeroLab::TENANT_ONE, 'needs_mapping' ) );
	}
}
