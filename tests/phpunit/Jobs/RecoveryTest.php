<?php
/**
 * SyncJob tests: sending waiting orders, against the Xero lab and the test clock.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Jobs;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Lock;
use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Jobs\SyncJob;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Tests\LabCrash;
use Performant\AccountingSync\Tests\XeroLab;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\OAuth;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own tables.

require_once dirname( __DIR__, 2 ) . '/fixtures/xero/XeroLab.php';

/**
 * Covers F4 steps 1 and 2 of SyncJob::batch().
 */
final class RecoveryTest extends WP_UnitTestCase {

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
		as_unschedule_all_actions( Runner::SYNC_HOOK, array(), Runner::GROUP );
		XeroLab::start();
		OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
		OAuth::authorize_url( 1 );
		OAuth::callback( array( 'state' => (string) get_transient( 'perfacct_oauth_1' ) ), 1 );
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

	/**
	 * The random test's generator state (a fixed-seed LCG, so a failure replays).
	 *
	 * @var int
	 */
	private int $seed = 1;

	private function roll( int $min, int $max ): int {
		$this->seed = ( $this->seed * 1103515245 + 12345 ) % 2147483648;
		return $min + intdiv( $this->seed >> 8, 1 ) % ( $max - $min + 1 );
	}

	private function lookups( string $how ): int {
		$n = 0;
		foreach ( XeroLab::requests() as $r ) {
			if ( 'GET' === $r['method'] && '/api.xro/2.0/Invoices' === $r['path'] && str_contains( $r['where'], 'exact' === $how ? '==' : 'StartsWith' ) ) {
				++$n;
			}
		}
		return $n;
	}

	private function crashing_batch(): void {
		try {
			SyncJob::batch();
			$this->fail( 'The lab should have crashed the batch.' );
		} catch ( LabCrash $e ) {
			Lock::release( 'sync' );
			Clock::set_offset( Clock::now() - time() + 660 );
		}
	}

	private function live_invoices( string $reference ): int {
		return count( array_filter( XeroLab::invoices_held(), static fn( $i ) => $i['reference'] === $reference && ! in_array( $i['status'], array( 'DELETED', 'VOIDED' ), true ) ) );
	}

	/**
	 * POST an owner action route as an administrator.
	 *
	 * @param int    $id      Record id.
	 * @param string $action  Route action.
	 * @param ?int   $version The version sent; the row's own when null.
	 */
	private function act( int $id, string $action, ?int $version = null ): \WP_REST_Response {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $admin )->add_cap( 'manage_woocommerce' );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$request = new \WP_REST_Request( 'POST', "/performant-accounting/v1/records/{$id}/{$action}" );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'version' => $version ?? (int) Ledger::get( $id )['version'] ) ) );
		return rest_do_request( $request );
	}

	private function park( int $id, string $status ): void {
		global $wpdb;
		$wpdb->update( Lifecycle::records_table(), array( 'status' => $status ), array( 'id' => $id ) );
	}

	public function test_retry_a_failed_record_sends_again_with_attempt_two(): void {
		list( $id, $order ) = $this->waiting();
		$this->park( $id, 'failed' );
		$response = $this->act( $id, 'retry' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'waiting', $this->status( $id ) );
		$this->assertSame( 2, (int) Ledger::get( $id )['attempt'] );
		SyncJob::batch();
		$posts = $this->invoice_posts();
		$this->assertCount( 1, $posts );
		$this->assertStringEndsWith( "-o-{$order->get_id()}-2", $posts[0]['idempotency_key'] );
	}

	public function test_send_anyway_pressed_twice_goes_up_once_and_posts_once(): void {
		list( $id ) = $this->waiting();
		$this->park( $id, 'needs_check' );
		$version = (int) Ledger::get( $id )['version'];
		$this->assertSame( 200, $this->act( $id, 'send-anyway', $version )->get_status() );
		$second = $this->act( $id, 'send-anyway', $version );
		$this->assertSame( 409, $second->get_status() );
		$this->assertSame( 2, (int) Ledger::get( $id )['attempt'] );
		SyncJob::batch();
		$this->assertCount( 1, $this->invoice_posts() );
	}

	public function test_a_stale_version_and_a_wrong_status_are_refused(): void {
		list( $id ) = $this->waiting();
		$this->assertSame( 'perfacct_wrong_status', $this->act( $id, 'retry' )->get_data()['code'] );
		$this->park( $id, 'failed' );
		$this->assertSame( 'perfacct_changed', $this->act( $id, 'retry', 999 )->get_data()['code'] );
		$this->assertSame( 404, $this->act( $id + 9999, 'retry', 0 )->get_status() );
	}

	public function test_look_again_finds_the_entry_or_goes_back_to_waiting(): void {
		list( $id, $order ) = $this->waiting();
		$this->park( $id, 'needs_check' );
		$this->assertSame( 200, $this->act( $id, 'look-again' )->get_status() );
		$this->assertSame( 'waiting', $this->status( $id ) );
		$this->assertSame( 1, (int) Ledger::get( $id )['attempt'] );
		$this->assertSame( 0, (int) Ledger::get( $id )['lookup_first'] );

		XeroLab::seed_invoice( Ledger::get( $id )['reference'], '51.98' );
		$this->park( $id, 'needs_check' );
		$this->act( $id, 'look-again' );
		$this->assertSame( 'created', $this->status( $id ) );
	}

	public function test_look_again_without_an_answer_stays_with_a_notice(): void {
		list( $id ) = $this->waiting();
		$this->park( $id, 'needs_check' );
		XeroLab::queue( 'invoice_list', array( 'timeout' ) );
		$response = $this->act( $id, 'look-again' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( "Couldn't read from Xero; try again.", $response->get_data()['notice'] );
		$this->assertSame( 'needs_check', $this->status( $id ) );
	}

	public function test_another_tenants_records_are_read_only_except_mark_handled_on_needs_check(): void {
		global $wpdb;
		list( $failed ) = $this->waiting();
		list( $check )  = $this->waiting();
		$this->park( $failed, 'failed' );
		$this->park( $check, 'needs_check' );
		$wpdb->query( $wpdb->prepare( 'UPDATE `' . Lifecycle::records_table() . '` SET tenant_id = %s WHERE id IN (%d,%d)', 'other-tenant', $failed, $check ) );
		$this->assertSame( 'perfacct_read_only', $this->act( $failed, 'retry' )->get_data()['code'] );
		$this->assertSame( 'perfacct_read_only', $this->act( $failed, 'handled' )->get_data()['code'] );
		$this->assertSame( 200, $this->act( $check, 'handled' )->get_status() );
		$this->assertSame( 'handled', $this->status( $check ) );
	}

	public function test_mark_handled_and_mark_resolved(): void {
		list( $id ) = $this->waiting();
		$this->park( $id, 'failed' );
		$this->act( $id, 'handled' );
		$row = Ledger::get( $id );
		$this->assertSame( 'handled', $row['status'] );
		$this->assertSame( get_current_user_id(), (int) $row['handled_by'] );

		list( $mismatch ) = $this->waiting();
		$this->park( $mismatch, 'created_mismatch' );
		$this->assertSame( 1, Ledger::summary( XeroLab::TENANT_ONE )['created_mismatch']['changes'] );
		$this->act( $mismatch, 'resolve' );
		$row = Ledger::get( $mismatch );
		$this->assertSame( 'created_mismatch', $row['status'] );
		$this->assertNotEmpty( $row['resolved_at'] );
		$this->assertSame( 0, Ledger::summary( XeroLab::TENANT_ONE )['created_mismatch']['changes'] );
	}

	/**
	 * Every route against every status it does not apply to (SPEC F5 row actions).
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function wrong_statuses(): array {
		$all     = array( 'waiting', 'waiting_order', 'sending', 'failed', 'needs_manual', 'needs_check', 'needs_mapping', 'created', 'created_mismatch', 'found_existing', 'handled', 'skipped' );
		$allowed = array(
			'retry'       => array( 'failed' ),
			'look-again'  => array( 'needs_check' ),
			'send-anyway' => array( 'needs_check' ),
			'handled'     => array( 'failed', 'needs_manual', 'needs_check', 'needs_mapping', 'waiting_order' ),
			'resolve'     => array( 'created_mismatch', 'created', 'found_existing' ),
		);
		$cases   = array();
		foreach ( $allowed as $action => $statuses ) {
			foreach ( array_diff( $all, $statuses ) as $status ) {
				$cases[ "$action on $status" ] = array( $action, $status );
			}
		}
		return $cases;
	}

	/**
	 * A route refuses a status it does not apply to, and changes nothing.
	 *
	 * @dataProvider wrong_statuses
	 *
	 * @param string $action The route.
	 * @param string $status The record's status.
	 */
	public function test_each_route_refuses_the_statuses_it_does_not_apply_to( string $action, string $status ): void {
		list( $id ) = $this->waiting();
		$this->park( $id, $status );
		$version  = (int) Ledger::get( $id )['version'];
		$response = $this->act( $id, $action );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfacct_wrong_status', $response->get_data()['code'] );
		$this->assertSame( $status, $this->status( $id ) );
		$this->assertSame( $version, (int) Ledger::get( $id )['version'] );
	}

	public function test_look_again_with_two_entries_stays_needs_check_with_the_new_message(): void {
		list( $id, $order ) = $this->waiting();
		$this->park( $id, 'needs_check' );
		XeroLab::seed_invoice( Ledger::get( $id )['reference'], '51.98', 'AUTHORISED' );
		XeroLab::seed_invoice( Ledger::get( $id )['reference'], '51.98', 'DRAFT' );
		$this->assertSame( 200, $this->act( $id, 'look-again' )->get_status() );
		$row = Ledger::get( $id );
		$this->assertSame( 'needs_check', $row['status'] );
		$this->assertSame( 'Xero has 2 entries starting with WC-' . $order->get_order_number() . '; check them', $row['message'] );
		$this->assertCount( 0, $this->invoice_posts() );
	}

	public function test_look_again_with_an_untrusted_label_match_stays_needs_check(): void {
		global $wpdb;
		list( $id, $order ) = $this->old_order();
		$this->park( $id, 'needs_check' );
		$wpdb->update( Lifecycle::records_table(), array( 'lookup_first' => 1 ), array( 'id' => $id ) );
		XeroLab::seed_invoice( 'WC-' . $order->get_order_number() . ' [9f8e7d6c-o555]', '51.98', 'AUTHORISED' );
		$this->assertSame( 200, $this->act( $id, 'look-again' )->get_status() );
		$row = Ledger::get( $id );
		$this->assertSame( 'needs_check', $row['status'] );
		$this->assertStringStartsWith( 'Xero has ', (string) $row['message'] );
		$this->assertCount( 0, $this->invoice_posts() );
	}

	public function test_look_again_finding_a_different_total_is_created_mismatch(): void {
		list( $id ) = $this->waiting();
		$this->park( $id, 'needs_check' );
		XeroLab::seed_invoice( Ledger::get( $id )['reference'], '10.00' );
		$this->assertSame( 200, $this->act( $id, 'look-again' )->get_status() );
		$this->assertSame( 'created_mismatch', $this->status( $id ) );
	}

	public function test_mark_resolved_on_a_record_with_a_change(): void {
		global $wpdb;
		list( $id ) = $this->waiting();
		$this->park( $id, 'created' );
		$this->assertSame( 'perfacct_wrong_status', $this->act( $id, 'resolve' )->get_data()['code'] );
		$wpdb->update( Lifecycle::records_table(), array( 'wc_change' => 'total' ), array( 'id' => $id ) );
		$this->assertSame( 200, $this->act( $id, 'resolve' )->get_status() );
		$row = Ledger::get( $id );
		$this->assertSame( 'created', $row['status'] );
		$this->assertNotEmpty( $row['resolved_at'] );
	}

	public function test_an_action_answers_with_the_row_and_the_header(): void {
		list( $id ) = $this->waiting();
		$this->park( $id, 'failed' );
		$data = $this->act( $id, 'retry' )->get_data();
		$this->assertSame( 'waiting', $data['record']['status'] );
		$this->assertStringContainsString( 'data-perfacct-record="' . $id . '"', $data['html'] );
		$this->assertArrayHasKey( 'text', $data['header'] );
	}

	public function test_crash_after_sending_is_looked_up_then_sent_once(): void {
		list( $id, $order ) = $this->waiting();
		XeroLab::ignore_idempotency( true );
		XeroLab::crash_at( 'after_sending' );
		$this->crashing_batch();
		$this->assertSame( 'sending', $this->status( $id ) );
		$this->assertCount( 1, $this->invoice_posts() );

		SyncJob::batch();
		$this->assertSame( 1, $this->lookups( 'exact' ) );
		$posts = $this->invoice_posts();
		$this->assertCount( 2, $posts );
		$this->assertSame( $posts[0]['idempotency_key'], $posts[1]['idempotency_key'] );
		$this->assertSame( 1, $this->live_invoices( Ledger::reference( $order ) ) );
		$this->assertSame( 'created', $this->status( $id ) );
	}

	public function test_crash_after_xero_stored_it_finds_it(): void {
		list( $id, $order ) = $this->waiting();
		XeroLab::ignore_idempotency( true );
		XeroLab::crash_at( 'after_answer' );
		$this->crashing_batch();

		SyncJob::batch();
		$this->assertCount( 1, $this->invoice_posts() );
		$this->assertSame( 'created', $this->status( $id ) );
		$this->assertSame( 1, $this->live_invoices( Ledger::reference( $order ) ) );
	}

	public function test_crash_after_the_record_write_sends_nothing_more(): void {
		list( $id, $order ) = $this->waiting();
		XeroLab::ignore_idempotency( true );
		XeroLab::crash_at( 'after_record' );
		$this->crashing_batch();
		$this->assertSame( 'created', $this->status( $id ) );
		SyncJob::batch();
		$this->assertCount( 1, $this->invoice_posts() );
	}

	public function test_post_timeout_waits_ten_minutes_then_one_lookup(): void {
		list( $id ) = $this->waiting();
		XeroLab::queue( 'invoice_create', array( 'timeout' ) );
		SyncJob::batch();
		$this->assertSame( 'sending', $this->status( $id ) );
		$requests = count( XeroLab::requests() );

		Clock::set_offset( Clock::now() - time() + 300 );
		SyncJob::batch();
		$this->assertCount( $requests, XeroLab::requests() );

		Clock::set_offset( Clock::now() - time() + 400 );
		SyncJob::batch();
		$this->assertSame( 1, $this->lookups( 'exact' ) );
		$this->assertSame( 'created', $this->status( $id ) );
	}

	public function test_recovery_lookup_timeout_is_needs_check_and_never_sends(): void {
		list( $id ) = $this->waiting();
		XeroLab::queue( 'invoice_create', array( 'timeout' ) );
		SyncJob::batch();
		XeroLab::queue( 'invoice_list', array( 'timeout' ) );
		Clock::set_offset( Clock::now() - time() + 700 );
		SyncJob::batch();
		$this->assertSame( 'needs_check', $this->status( $id ) );
		for ( $i = 0; $i < 5; $i++ ) {
			Clock::set_offset( Clock::now() - time() + 700 * ( $i + 2 ) );
			SyncJob::batch();
		}
		$this->assertCount( 1, $this->invoice_posts() );
	}

	public function test_a_stalled_batch_loses_its_compare_and_set(): void {
		list( $id, $order ) = $this->waiting();
		XeroLab::queue( 'invoice_create', array( 'timeout' ) );
		SyncJob::batch();
		Clock::set_offset( Clock::now() - time() + 700 );
		$fired = false;
		// While the first batch's lookup is in flight, a second batch recovers, sends and records.
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$fired ) {
				if ( ! $fired && 'GET' === $args['method'] && str_contains( $url, '/Invoices' ) ) {
					$fired = true;
					Lock::release( 'sync' );
					remove_all_filters( 'pre_http_request', 0 );
					Clock::set_offset( Clock::now() - time() + 700 );
					$GLOBALS['perfacct_inner'] = true;
					SyncJob::batch();
				}
				return $pre;
			},
			0,
			3
		);
		SyncJob::batch();
		$this->assertSame( 'created', $this->status( $id ) );
		$this->assertCount( 2, $this->invoice_posts() );
		$this->assertSame( 1, $this->live_invoices( Ledger::reference( $order ) ) );
	}

	public function test_two_entries_with_the_reference_need_a_check(): void {
		list( $id, $order ) = $this->waiting();
		XeroLab::queue( 'invoice_create', array( 'timeout' ) );
		SyncJob::batch();
		XeroLab::seed_invoice( Ledger::reference( $order ), '51.98', 'AUTHORISED' );
		XeroLab::seed_invoice( Ledger::reference( $order ), '51.98', 'DRAFT' );
		Clock::set_offset( Clock::now() - time() + 700 );
		SyncJob::batch();
		$row = Ledger::get( $id );
		$this->assertSame( 'needs_check', $row['status'] );
		$this->assertSame( 'Xero has 2 entries starting with WC-' . $order->get_order_number() . '; check them', $row['message'] );
		$this->assertCount( 1, $this->invoice_posts() );
	}

	public function test_a_deleted_entry_does_not_count(): void {
		list( $id, $order ) = $this->waiting();
		XeroLab::queue( 'invoice_create', array( 'timeout' ) );
		SyncJob::batch();
		XeroLab::seed_invoice( Ledger::reference( $order ), '51.98', 'DELETED' );
		Clock::set_offset( Clock::now() - time() + 700 );
		SyncJob::batch();
		$posts = $this->invoice_posts();
		$this->assertCount( 2, $posts );
		$this->assertSame( $posts[0]['idempotency_key'], $posts[1]['idempotency_key'] );
		$this->assertSame( 'created', $this->status( $id ) );
	}

	private function old_order(): array {
		list( $id, $order ) = $this->waiting();
		update_option( 'perfacct_installed_at', gmdate( 'Y-m-d H:i:s', time() + 86400 ) );
		return array( $id, $order );
	}

	public function test_lookup_first_finds_an_earlier_installations_entry(): void {
		list( $id, $order ) = $this->old_order();
		XeroLab::seed_invoice( 'WC-' . $order->get_order_number() . ' [9f8e7d6c-o' . $order->get_id() . ']', '51.98', 'AUTHORISED' );
		XeroLab::seed_invoice( 'WC-' . $order->get_order_number() . ' [9f8e7d6c-o' . $order->get_id() . ']', '51.98', 'DELETED' );
		SyncJob::batch();
		$this->assertSame( 'found_existing', $this->status( $id ) );
		$this->assertCount( 0, $this->invoice_posts() );
	}

	public function test_lookup_first_untrusted_match_needs_a_check(): void {
		list( $id, $order ) = $this->old_order();
		XeroLab::seed_invoice( 'WC-' . $order->get_order_number() . ' [9f8e7d6c-o555]', '51.98', 'AUTHORISED' );
		SyncJob::batch();
		$this->assertSame( 'needs_check', $this->status( $id ) );
		$this->assertCount( 0, $this->invoice_posts() );
	}

	public function test_lookup_first_with_no_match_sends_and_remembers(): void {
		list( $id ) = $this->old_order();
		SyncJob::batch();
		$row = Ledger::get( $id );
		$this->assertSame( 'created', $row['status'] );
		$this->assertSame( '1', (string) $row['label_checked'] );
		$this->assertSame( 1, $this->lookups( 'exact' ) );
		$this->assertSame( 1, $this->lookups( 'label' ) );
	}

	public function test_label_lookup_failing_three_runs_is_needs_check(): void {
		list( $id ) = $this->old_order();
		XeroLab::queue( 'invoice_label', array( '500', '500', '500' ) );
		for ( $i = 0; $i < 3; $i++ ) {
			SyncJob::batch();
			$this->assertSame( 2 === $i ? 'needs_check' : 'waiting', $this->status( $id ) );
		}
		$this->assertSame( 3, $this->lookups( 'exact' ) );
		$this->assertSame( 3, $this->lookups( 'label' ) );
		$this->assertCount( 0, $this->invoice_posts() );
	}

	public function test_lookup_first_flag_at_attempt_two_looks_before_sending(): void {
		$id  = $this->waiting()[0];
		$row = Ledger::get( $id );

		$changes = array(
			'attempt'      => 2,
			'lookup_first' => 1,
		);
		Ledger::write( $id, (int) $row['version'], $changes );
		SyncJob::batch();
		$this->assertSame( 1, $this->lookups( 'exact' ) );
		$this->assertSame( 'created', $this->status( $id ) );
	}

	public function test_cancelled_while_in_flight_is_created_with_the_change(): void {
		list( $id, $order ) = $this->waiting();
		XeroLab::ignore_idempotency( true );
		XeroLab::crash_at( 'after_answer' );
		$this->crashing_batch();
		$order->set_status( 'cancelled' );
		$order->save();
		SyncJob::batch();
		$row = Ledger::get( $id );
		$this->assertSame( 'created', $row['status'] );
		$this->assertSame( 'cancelled', $row['wc_change'] );
	}

	public function test_random_runs_never_make_two_live_entries(): void {
		$this->seed = 20260101;
		XeroLab::ignore_idempotency( true );
		$points = array( 'after_sending', 'after_answer', 'after_record' );
		$ended  = array();
		for ( $run = 0; $run < 1000; $run++ ) {
			list( $id, $order ) = $this->waiting();
			$reference          = Ledger::reference( $order );
			$where              = 'seed 20260101 run ' . $run;
			for ( $round = 0; $round < 3; $round++ ) {
				$this->random_event( $order, $points, 0 === $round );
				$this->random_batch();
				$this->assertLessThanOrEqual( 1, $this->live_invoices( $reference ), $where . ' round ' . $round );
			}
			// Lead decision on #71: assert once the ledger has settled, with at most 5 extra batches.
			for ( $extra = 0; $extra < 5; $extra++ ) {
				if ( 0 === $this->sending_count() ) {
					break;
				}
				$this->random_batch();
				$this->assertLessThanOrEqual( 1, $this->live_invoices( $reference ), $where . ' extra batch ' . $extra );
			}
			$this->assertSame( 0, $this->sending_count(), $where . ': the ledger has not settled after 5 extra batches' );
			$status = $this->status( $id );
			$live   = $this->live_invoices( $reference );
			if ( in_array( $status, array( 'created', 'created_mismatch', 'found_existing' ), true ) ) {
				$this->assertSame( 1, $live, $where . ' is ' . $status );
			} else {
				// #56's Decisions: anything else has no live entry, or is held for the owner to check.
				$this->assertTrue( 0 === $live || 'needs_check' === $status, $where . ' is ' . $status . ' with ' . $live . ' live entries' );
			}
			$ended[ $status ] = ( $ended[ $status ] ?? 0 ) + 1;
		}
		$this->assertGreaterThan( 0, $ended['created'] ?? 0, 'no run ended created: ' . wp_json_encode( $ended ) );
		$this->assertGreaterThan( 0, $ended['needs_check'] ?? 0, 'no run ended needs_check: ' . wp_json_encode( $ended ) );
	}

	/**
	 * One batch of the random test, then time moves on past the retry wait and any stalled lock.
	 */
	private function random_batch(): void {
		try {
			SyncJob::batch();
		} catch ( LabCrash $e ) {
			Lock::release( 'sync' );
		}
		remove_all_actions( 'perfacct_entry_created' );
		Settings::update_state( array( 'pause_until' => null ) );
		Clock::set_offset( Clock::now() - time() + 700 );
	}

	private function sending_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', Lifecycle::records_table(), 'sending' ) );
	}

	/**
	 * One random thing that happens before a batch.
	 *
	 * @param \WC_Order $order  The order.
	 * @param string[]  $points Crash points.
	 * @param bool      $first  Whether this is the run's first round.
	 */
	private function random_event( \WC_Order $order, array $points, bool $first ): void {
		$dice = $this->roll( 0, 11 );
		if ( $dice < 3 ) {
			XeroLab::crash_at( $points[ $this->roll( 0, 2 ) ] );
		} elseif ( $dice < 5 ) {
			XeroLab::queue( 'invoice_create', array( array( 'timeout', '500', '429' )[ $this->roll( 0, 2 ) ] ) );
		} elseif ( 5 === $dice ) {
			XeroLab::queue( 'invoice_list', array( array( 'timeout', '500', '400' )[ $this->roll( 0, 2 ) ] ) );
		} elseif ( 6 === $dice ) {
			$order->set_status( array( 'cancelled', 'completed' )[ $this->roll( 0, 1 ) ] );
			$order->save();
		} elseif ( 7 === $dice ) {
			$order->set_customer_note( 'edited ' . $this->roll( 0, 999 ) );
			$order->save();
		} elseif ( 8 === $dice ) {
			$order->set_status( 'trash' );
			$order->save();
		} elseif ( 9 === $dice && ! $first ) {
			$order->set_status( 'completed' );
			$order->save();
		} elseif ( 10 === $dice ) {
			// A stalled batch: another run holds the lock past its life.
			Lock::acquire( 'sync', 600 );
		}
	}
}
