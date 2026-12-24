<?php
/**
 * Cli tests: the result of each wp performant-accounting subcommand, against the Xero lab.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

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
use Performant\AccountingSync\Cli;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\OAuth;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own tables.

require_once dirname( __DIR__ ) . '/fixtures/xero/XeroLab.php';

/**
 * Covers Cli.
 */
final class CliTest extends WP_UnitTestCase {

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

	private function posts(): int {
		return count( array_filter( XeroLab::requests(), static fn( $r ) => 'POST' === $r['method'] && '/api.xro/2.0/Invoices' === $r['path'] ) );
	}

	public function test_run_not_connected_exits_1_without_a_request(): void {
		OAuth::disconnect();
		$before = count( XeroLab::requests() );
		$result = Cli::run_result( array() );
		$this->assertSame( 1, $result[0] );
		$this->assertSame( array( 'Not connected' ), $result[1] );
		$this->assertCount( $before, XeroLab::requests() );
	}

	public function test_run_on_429_prints_the_pause_and_exits_0(): void {
		$this->waiting();
		XeroLab::queue( 'invoice_create', array( '429' ) );
		$result = Cli::run_result( array() );
		$this->assertSame( 0, $result[0] );
		$this->assertMatchesRegularExpression( '/Paused until .* UTC\./', implode( "\n", $result[1] ) );
	}

	public function test_run_other_refusals_exit_1(): void {
		Settings::set_sync_on( false );
		$this->assertSame( array( 1, array( 'Syncing is off.' ), array() ), Cli::run_result( array() ) );
		Settings::set_sync_on( true );
		Settings::update( array( 'account_sales' => '201' ) );
		$this->assertStringContainsString( "isn't confirmed", Cli::run_result( array() )[1][0] );
		Settings::update( array( 'account_sales' => '200' ) );
		Settings::update_state( array( 'siteurl' => 'http://elsewhere.example' ) );
		$this->assertStringContainsString( 'address changed', Cli::run_result( array() )[1][0] );
		Settings::update_state(
			array(
				'siteurl'          => get_option( 'siteurl' ),
				'connection_error' => 'invalid_grant',
			)
		);
		$this->assertSame( 1, Cli::run_result( array() )[0] );
		Settings::update_state( array( 'connection_error' => null ) );
		Lock::acquire( 'sync', 600 );
		$this->assertSame( array( 1, array( 'A run is already in progress.' ), array() ), Cli::run_result( array() ) );
	}

	public function test_run_limit_is_checked_and_applied(): void {
		$this->assertSame( 2, Cli::run_result( array( 'limit' => '0' ) )[0] );
		$this->assertSame( 2, Cli::run_result( array( 'limit' => '21' ) )[0] );
		$this->waiting();
		$this->waiting();
		$this->waiting();
		Contacts::resolve_shared( OAuth::client(), XeroLab::TENANT_ONE );
		$result = Cli::run_result( array( 'limit' => '2' ) );
		$this->assertSame( 0, $result[0] );
		$this->assertSame( 2, $this->posts() );
		$this->assertStringContainsString( 'Sent 2, failed 0, waiting 1.', $result[1][0] );
	}

	public function test_list_validates_and_orders_rows(): void {
		$this->assertSame( 2, Cli::list_result( array( 'status' => 'bogus' ) )[0] );
		$this->assertSame( 2, Cli::list_result( array( 'format' => 'xml' ) )[0] );
		$this->waiting( '2026-01-01 00:00:00' );
		$this->waiting( '2026-03-01 00:00:00' );
		list( $id ) = $this->waiting( '2026-03-01 00:00:00' );
		Ledger::write(
			$id,
			(int) Ledger::get( $id )['version'],
			array(
				'status'  => 'failed',
				'message' => 'Secret words',
			)
		);
		$result = Cli::list_result( array() );
		$this->assertSame( 0, $result[0] );
		$this->assertCount( 3, $result[2] );
		$this->assertSame( Cli::COLUMNS, array_keys( $result[2][0] ) );
		$this->assertSame( $id, $result[2][0]['id'] );
		$this->assertSame( '2026-01-01 00:00:00', $result[2][2]['date'] );
		$this->assertStringNotContainsString( 'Secret words', wp_json_encode( $result ) );
		$this->assertCount( 1, Cli::list_result( array( 'status' => 'failed' ) )[2] );
	}

	public function test_preview_prints_the_entry_without_a_request(): void {
		list( , $order ) = $this->waiting();
		$before          = count( XeroLab::requests() );
		$result          = Cli::preview_result( (string) $order->get_id() );
		$this->assertSame( 0, $result[0] );
		$text = implode( "\n", $result[1] );
		$this->assertStringContainsString( Ledger::reference( $order ), $text );
		$this->assertStringContainsString( '200', $text );
		$this->assertStringContainsString( 'DRAFT', $text );
		$this->assertCount( $before, XeroLab::requests() );
		$this->assertSame( 2, Cli::preview_result( '99999999' )[0] );
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '1.00',
			)
		);
		$this->assertSame( 2, Cli::preview_result( (string) $refund->get_id() )[0] );
	}

	public function test_retry(): void {
		list( $id ) = $this->waiting();
		$this->assertSame( 2, Cli::retry_result( (string) $id )[0] );
		$this->assertSame( 'waiting', $this->status( $id ) );
		Ledger::write( $id, (int) Ledger::get( $id )['version'], array( 'status' => 'failed' ) );
		$this->assertSame( 0, Cli::retry_result( (string) $id )[0] );
		$row = Ledger::get( $id );
		$this->assertSame( 'waiting', $row['status'] );
		$this->assertSame( 2, (int) $row['attempt'] );
		$this->assertSame( 2, Cli::retry_result( '999999' )[0] );
		$this->assertSame( 2, Cli::retry_result( 'abc' )[0] );
		$other = Ledger::insert(
			array(
				'tenant_id'  => 'other-tenant',
				'doc_type'   => 'order',
				'doc_id'     => 5,
				'order_id'   => 5,
				'doc_number' => '5',
				'doc_date'   => '2026-01-01 00:00:00',
				'wc_total'   => '1.0000',
				'currency'   => 'CAD',
				'reference'  => 'WC-5',
				'status'     => 'failed',
				'reason'     => null,
			)
		)['id'];
		$this->assertSame( 2, Cli::retry_result( (string) $other )[0] );
		$this->assertSame( 'failed', $this->status( $other ) );
	}

	public function test_status_lists_every_status(): void {
		$this->waiting();
		$lines = Cli::status_result()[1];
		$this->assertSame( 'Syncing: on', $lines[1] );
		$this->assertContains( 'waiting: 1', $lines );
		foreach ( Cli::STATUSES as $status ) {
			$this->assertNotEmpty( preg_grep( '/^' . $status . ': \d+$/', $lines ) );
		}
	}

	private function status( int $id ): string {
		return (string) Ledger::get( $id )['status'];
	}
}
