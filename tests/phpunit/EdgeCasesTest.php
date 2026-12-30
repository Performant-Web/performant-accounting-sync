<?php
/**
 * SPEC §12 edge cases and §11 gateway webhooks, each as one test, against the Xero lab.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Lock;
use Performant\AccountingSync\Jobs\BackfillJob;
use Performant\AccountingSync\Jobs\ReevaluateJob;
use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Jobs\SyncJob;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Status;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Watcher;
use Performant\AccountingSync\Xero\OAuth;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own tables.

require_once __DIR__ . '/../fixtures/xero/XeroLab.php';

/**
 * The edge cases of SPEC §12 that no other test covers.
 */
final class EdgeCasesTest extends WP_UnitTestCase {

	private const KEY = '9f8e7d6c';

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
		Lifecycle::install();
		// A fresh install on posts storage has no HPOS tables; the HPOS cases need them.
		$sync = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class );
		if ( ! $sync->check_orders_table_exists() ) {
			$sync->create_database_tables();
		}
		// DDL commits the test transaction: start a new one so parent::tear_down() rolls the test's rows back.
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_order_items" );
		update_option( 'perfacct_site_key', self::KEY );
		delete_option( Settings::STATE );
		delete_option( Settings::CACHE );
		delete_option( Settings::OPTION );
		Vault::forget();
		as_unschedule_all_actions( Runner::SYNC_HOOK, array(), Runner::GROUP );
		XeroLab::start();
		OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
		OAuth::authorize_url( 1 );
		OAuth::callback( array( 'state' => (string) get_transient( 'perfacct_oauth_1' ) ), 1 );
		as_unschedule_all_actions( Runner::SYNC_HOOK, array(), Runner::GROUP );
		Settings::update(
			array(
				'trigger_status'   => 'completed',
				'start_date'       => '2020-01-01',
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

	public function tear_down() {
		XeroLab::stop();
		Vault::forget();
		Clock::reset();
		Lock::release( 'sync' );
		Lock::release( 'backfill' );
		as_unschedule_all_actions( Runner::SYNC_HOOK, array(), Runner::GROUP );
		as_unschedule_all_actions( ReevaluateJob::HOOK, array(), Runner::GROUP );
		as_unschedule_all_actions( BackfillJob::HOOK, array(), Runner::GROUP );
		Runner::set_progress( 'reevaluate', null );
		Runner::set_progress( 'backfill', null );
		wp_set_current_user( 0 );
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'woocommerce_order_number' );
		delete_option( 'perfacct_installed_at' );
		parent::tear_down();
	}

	/**
	 * Queries whose caller (the frame that called $wpdb) is in the plugin's src/, the per-caller count of SPEC §10.
	 *
	 * @var int
	 */
	private int $ours = 0;

	/**
	 * The query filter: count the query when our code called $wpdb.
	 *
	 * @param string $query SQL.
	 */
	public function count_query( $query ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- The per-caller query counter.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$file = $frame['file'] ?? '';
			if ( '' === $file || str_ends_with( $file, 'class-wpdb.php' ) || str_contains( $file, '/wp-includes/class-wp-hook.php' ) || str_contains( $file, '/wp-includes/plugin.php' ) || __FILE__ === $file ) {
				continue;
			}
			if ( str_starts_with( $file, dirname( PERFACCT_FILE ) . '/src/' ) ) {
				++$this->ours;
			}
			break;
		}
		return $query;
	}

	/**
	 * Order storage: HPOS on and off (SPEC §11).
	 *
	 * @return array<string, array{bool}>
	 */
	public static function storage(): array {
		return array(
			'hpos'  => array( true ),
			'posts' => array( false ),
		);
	}

	private function use_hpos( bool $on ): void {
		// A filter, not update_option: WooCommerce's handlers for that option would commit the test transaction.
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', static fn() => $on ? 'yes' : 'no' );
		add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', static fn() => 'no' );
		add_filter( 'pre_option_woocommerce_custom_orders_table_created', static fn() => 'yes' );
		$this->assertSame( $on, \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	/**
	 * An order of one untaxed 10.00 line.
	 *
	 * @param string $status Status.
	 */
	private function make_order( string $status ): \WC_Order {
		$line = new \WC_Order_Item_Product();
		$line->set_name( 'Blue Mug' );
		$line->set_quantity( 1 );
		$line->set_subtotal( '10' );
		$line->set_total( '10' );
		$order = new \WC_Order();
		$order->set_currency( 'CAD' );
		$order->set_billing_email( 'buyer@example.com' );
		$order->add_item( $line );
		$order->set_total( '10.00' );
		$order->set_status( $status );
		$order->save();
		Watcher::forget_new();
		return $order;
	}

	/**
	 * The record of an order for the lab's organisation.
	 *
	 * @param int $order_id Order id.
	 */
	private function record( int $order_id ): ?array {
		return Ledger::find( XeroLab::TENANT_ONE, 'order', $order_id );
	}

	private function count_records(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::records_table() . '`' );
	}

	/**
	 * Requests of one method to a path part.
	 *
	 * @param string $method HTTP method.
	 * @param string $part   Part of the path.
	 * @return array<int, array<string, string>>
	 */
	private function sent( string $method, string $part ): array {
		return array_values( array_filter( XeroLab::requests(), static fn( $r ) => $method === $r['method'] && str_contains( $r['path'], $part ) ) );
	}

	/**
	 * Call a plugin route as an administrator.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route after the namespace.
	 * @param array<string, mixed> $body   JSON body.
	 */
	private function call( string $method, string $route, array $body = array() ): \WP_REST_Response {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $admin )->add_cap( 'manage_woocommerce' );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$request = new \WP_REST_Request( $method, '/performant-accounting/v1' . $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 *
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_a_mapped_account_archived_in_xero_makes_the_record_need_mapping( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order = $this->make_order( 'completed' );
		$id    = (int) $this->record( $order->get_id() )['id'];
		$this->assertSame( 'waiting', Ledger::get( $id )['status'] );

		XeroLab::queue( 'accounts', array( 'accounts-archived' ) );
		$this->assertSame( 200, $this->call( 'POST', '/lists/refresh' )->get_status() );
		$this->assertSame( 'waiting', Ledger::get( $id )['status'], 'Refresh re-evaluates needs_mapping records only.' );

		SyncJob::batch();
		$row = Ledger::get( $id );
		$this->assertSame( 'needs_mapping', $row['status'] );
		$this->assertCount( 0, $this->sent( 'POST', '/Invoices' ) );
		$this->assertStringStartsWith( '1 ', Status::header()['text'] );
		$this->assertSame( 8, Status::header()['line'] );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 *
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_changing_the_trigger_to_processing_queues_nothing_until_find_past_orders( bool $hpos ): void {
		$this->use_hpos( $hpos );
		Settings::set_sync_on( false );
		$first  = $this->make_order( 'completed' );
		$second = $this->make_order( 'completed' );
		Settings::set_sync_on( true );
		$this->assertSame( 0, $this->count_records() );

		$this->assertSame( 200, $this->call( 'POST', '/settings', array( 'trigger_status' => 'processing' ) )->get_status() );
		$this->assertSame( 'processing', Settings::get()['trigger_status'] );
		$this->assertSame( 0, $this->count_records() );

		$third = $this->make_order( 'pending' );
		$third->update_status( 'processing' );
		$this->assertSame( 1, $this->count_records() );
		$this->assertNotNull( $this->record( $third->get_id() ) );

		$this->assertSame( 200, $this->call( 'POST', '/backfill' )->get_status() );
		$batches = 0;
		while ( $batches < 20 && Runner::pending( BackfillJob::HOOK ) ) {
			as_unschedule_all_actions( BackfillJob::HOOK, array(), Runner::GROUP );
			BackfillJob::batch();
			++$batches;
		}
		$this->assertSame( 'done', Runner::progress( 'backfill' )['status'] );
		$this->assertSame( 3, $this->count_records() );
		$this->assertNotNull( $this->record( $first->get_id() ) );
		$this->assertNotNull( $this->record( $second->get_id() ) );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 *
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_a_sequential_number_prefix_is_in_the_reference_and_the_document_number( bool $hpos ): void {
		$this->use_hpos( $hpos );
		add_filter(
			'woocommerce_order_number',
			static fn( $number, $order ) => 'ORDER-' . str_pad( (string) $order->get_id(), 6, '0', STR_PAD_LEFT ),
			10,
			2
		);
		$order  = $this->make_order( 'completed' );
		$row    = $this->record( $order->get_id() );
		$number = 'ORDER-' . str_pad( (string) $order->get_id(), 6, '0', STR_PAD_LEFT );
		$this->assertSame( $number, $row['doc_number'] );
		$this->assertSame( 'WC-' . $number . ' [' . self::KEY . '-o' . $order->get_id() . ']', $row['reference'] );

		remove_all_filters( 'woocommerce_order_number' );
		$long = 'ORDER-' . str_repeat( '9', 40 );
		add_filter( 'woocommerce_order_number', static fn() => $long );
		$reference = Ledger::reference( $order );
		$this->assertSame( substr( 'WC-' . $long, 0, 30 ) . ' [' . self::KEY . '-o' . $order->get_id() . ']', $reference );
		$this->assertSame( 30 + strlen( ' [' . self::KEY . '-o' . $order->get_id() . ']' ), strlen( $reference ) );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 *
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_a_refund_on_a_found_existing_order_creates_one_credit_note( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order = $this->make_order( 'completed' );
		$id    = (int) $this->record( $order->get_id() )['id'];
		// Made before this installation: the lookup by label finds the entry an earlier install made.
		update_option( 'perfacct_installed_at', gmdate( 'Y-m-d H:i:s', time() + 86400 ) );
		XeroLab::seed_invoice( 'WC-' . $order->get_order_number() . ' [' . self::KEY . '-o' . $order->get_id() . ']', '10.00', 'AUTHORISED' );
		SyncJob::batch();
		$this->assertSame( 'found_existing', Ledger::get( $id )['status'] );
		$invoice_id = 'a0000000-0000-4000-8000-000000000001';
		$contact    = 'c0000000-0000-4000-8000-0000000000aa';
		Ledger::write( $id, (int) Ledger::get( $id )['version'], array( 'xero_contact_id' => $contact ) );

		$item_id = (int) array_key_first( $order->get_items() );
		$refund  = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '10.00',
				'line_items' => array(
					$item_id => array(
						'qty'          => 1,
						'refund_total' => 10,
					),
				),
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$refund_row = Ledger::find( XeroLab::TENANT_ONE, 'refund', $refund->get_id() );
		$this->assertSame( 'waiting', $refund_row['status'] );

		$before = count( XeroLab::requests() );
		SyncJob::batch();
		$posts = $this->sent( 'POST', '/CreditNotes' );
		$this->assertCount( 1, $posts );
		$json = json_decode( $posts[0]['json'], true );
		$this->assertSame( 'WC-' . $order->get_order_number() . ' R [' . self::KEY . '-r' . $refund->get_id() . ']', $json['Reference'] );
		$this->assertSame( $contact, $json['Contact']['ContactID'] );
		$this->assertGreaterThan( $before, count( XeroLab::requests() ) );
		$this->assertCount( 0, $this->sent( 'POST', $invoice_id ) );
		$this->assertCount( 0, $this->sent( 'PUT', $invoice_id ) );
		$this->assertCount( 0, $this->sent( 'POST', '/Invoices' ) );
	}

	/**
	 * Webhook cases: the trigger status and the status change a gateway makes.
	 *
	 * @return array<string, array{string, string, bool}>
	 */
	public static function webhooks(): array {
		return array(
			'payment_complete, hpos'  => array( 'processing', 'payment_complete', true ),
			'payment_complete, posts' => array( 'processing', 'payment_complete', false ),
			'update_status, hpos'     => array( 'completed', 'update_status', true ),
			'update_status, posts'    => array( 'completed', 'update_status', false ),
		);
	}

	/**
	 * One waiting record, no outbound request, within the query budget.
	 *
	 * @dataProvider webhooks
	 *
	 * @param string $trigger Trigger status.
	 * @param string $how     What the gateway calls.
	 * @param bool   $hpos    Whether HPOS is on.
	 */
	public function test_a_gateway_webhook_queues_one_waiting_record_and_calls_nothing( string $trigger, string $how, bool $hpos ): void {
		$this->use_hpos( $hpos );
		Settings::update( array( 'trigger_status' => $trigger ) );
		$order = $this->make_order( 'pending' );
		$this->assertSame( 0, $this->count_records() );

		wp_set_current_user( 0 );
		$requests   = count( XeroLab::requests() );
		$this->ours = 0;
		add_filter( 'query', array( $this, 'count_query' ) );
		if ( 'payment_complete' === $how ) {
			$order->payment_complete( 'txn_123' );
		} else {
			$order->update_status( 'completed' );
		}
		remove_filter( 'query', array( $this, 'count_query' ) );

		$this->assertSame( 1, $this->count_records() );
		$this->assertSame( 'waiting', $this->record( $order->get_id() )['status'] );
		$this->assertCount( $requests, XeroLab::requests() );
		$this->assertLessThanOrEqual( 8, $this->ours );
	}
}
