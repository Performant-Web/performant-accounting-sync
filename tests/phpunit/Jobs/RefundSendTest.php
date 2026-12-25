<?php
/**
 * Refund sending: waiting refunds as draft credit notes (SPEC F6), against the Xero lab and the test clock.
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
use Performant\AccountingSync\Tests\LabCrash;
use Performant\AccountingSync\Tests\XeroLab;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\OAuth;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own tables.

require_once dirname( __DIR__, 2 ) . '/fixtures/xero/XeroLab.php';

/**
 * Covers SyncJob::batch() for refund records.
 */
final class RefundSendTest extends WP_UnitTestCase {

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

	private const CONTACT = 'c0000000-0000-4000-8000-0000000000aa';

	/**
	 * Order #1001 (completed, in Xero with a contact) and its record.
	 *
	 * @param string $contact The contact id on the order's record.
	 * @return array{0:int,1:\WC_Order}
	 */
	private function sent_order( string $contact = self::CONTACT ): array {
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
				'doc_date'   => '2026-01-01 00:00:00',
				'wc_total'   => '51.9800',
				'currency'   => 'CAD',
				'reference'  => Ledger::reference( $order ),
				'status'     => 'created',
				'reason'     => null,
			)
		);
		Ledger::write( $res['id'], (int) Ledger::get( $res['id'] )['version'], array( 'xero_contact_id' => $contact ) );
		return array( $res['id'], $order );
	}

	/**
	 * A refund of one mug (12.00 + 1.56 tax) and its waiting record.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $date  The record's doc_date.
	 * @return array{0:int,1:\WC_Order_Refund}
	 */
	private function waiting_refund( \WC_Order $order, string $date = '2026-01-02 00:00:00' ): array {
		$item_id = (int) array_key_first( $order->get_items() );
		$refund  = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '13.56',
				'line_items' => array(
					$item_id => array(
						'qty'          => 1,
						'refund_total' => 12,
						'refund_tax'   => array( 4 => 1.56 ),
					),
				),
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$res = Ledger::insert(
			array(
				'tenant_id'  => XeroLab::TENANT_ONE,
				'doc_type'   => 'refund',
				'doc_id'     => $refund->get_id(),
				'order_id'   => $order->get_id(),
				'doc_number' => (string) $refund->get_id(),
				'doc_date'   => $date,
				'wc_total'   => '13.5600',
				'currency'   => 'CAD',
				'reference'  => Ledger::reference( $refund ),
				'status'     => 'waiting',
				'reason'     => null,
			)
		);
		return array( $res['id'], $refund );
	}

	/**
	 * POSTs the lab saw to an endpoint.
	 *
	 * @param string $kind Invoices or CreditNotes.
	 * @return array<int, array<string, string>>
	 */
	private function posts( string $kind ): array {
		return array_values( array_filter( XeroLab::requests(), static fn( $r ) => 'POST' === $r['method'] && '/api.xro/2.0/' . $kind === $r['path'] ) );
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

	private function status( int $id ): string {
		return (string) Ledger::get( $id )['status'];
	}

	public function test_a_waiting_refund_is_sent_as_a_draft_credit_note(): void {
		list( , $order )     = $this->sent_order();
		list( $id, $refund ) = $this->waiting_refund( $order );
		$result              = SyncJob::batch();
		$this->assertSame( 1, $result['calls'] );
		$posts = $this->posts( 'CreditNotes' );
		$this->assertCount( 1, $posts );
		$this->assertStringEndsWith( '-r-' . $refund->get_id() . '-1', $posts[0]['idempotency_key'] );
		$json = json_decode( $posts[0]['json'], true );
		$this->assertSame( 'ACCRECCREDIT', $json['Type'] );
		$this->assertSame( 'DRAFT', $json['Status'] );
		$this->assertSame( 'WC-' . $order->get_id() . ' R [9f8e7d6c-r' . $refund->get_id() . ']', $json['Reference'] );
		$this->assertSame( self::CONTACT, $json['Contact']['ContactID'] );
		$this->assertCount( 1, $json['LineItems'] );
		$this->assertEmpty( $this->posts( 'Invoices' ) );
		$row = Ledger::get( $id );
		$this->assertSame( 'created', $row['status'] );
		$this->assertSame( 'CN-1', $row['xero_number'] );
		$this->assertSame( self::CONTACT, $row['xero_contact_id'] );
		$this->assertSame( 'none', $row['wc_change'] );
		$this->assertCount( 1, XeroLab::credit_notes_held() );
	}

	public function test_a_per_customer_refund_uses_its_orders_contact_with_no_contact_call(): void {
		Settings::update( array( 'contact_mode' => 'per_customer' ) );
		Settings::update( array( 'confirmed_hash' => Mapping::hash() ) );
		list( , $order ) = $this->sent_order();
		$order->set_billing_email( 'a@example.com' );
		$order->save();
		$this->waiting_refund( $order );
		SyncJob::batch();
		$this->assertSame( array(), array_filter( XeroLab::requests(), static fn( $r ) => '/api.xro/2.0/Contacts' === $r['path'] ) );
		$posts = $this->posts( 'CreditNotes' );
		$this->assertCount( 1, $posts );
		$this->assertSame( self::CONTACT, json_decode( $posts[0]['json'], true )['Contact']['ContactID'] );
	}

	public function test_two_refunds_of_one_order_make_two_credit_notes(): void {
		list( , $order ) = $this->sent_order();
		list( $a )       = $this->waiting_refund( $order );
		list( $b )       = $this->waiting_refund( $order, '2026-01-03 00:00:00' );
		SyncJob::batch();
		$this->assertCount( 2, $this->posts( 'CreditNotes' ) );
		$this->assertSame( 'created', $this->status( $a ) );
		$this->assertSame( 'created', $this->status( $b ) );
		$this->assertCount( 2, XeroLab::credit_notes_held() );
	}

	public function test_a_refund_whose_order_went_back_to_needs_check_waits(): void {
		list( $oid, $order ) = $this->sent_order();
		list( $id )          = $this->waiting_refund( $order );
		Ledger::write( $oid, (int) Ledger::get( $oid )['version'], array( 'status' => 'needs_check' ) );
		Ledger::write( $id, (int) Ledger::get( $id )['version'], array( 'status' => 'waiting' ) );
		SyncJob::batch();
		$this->assertEmpty( $this->posts( 'CreditNotes' ) );
		$this->assertSame( 'waiting_order', $this->status( $id ) );
	}

	public function test_an_order_without_a_recorded_contact_fails_the_refund_with_no_post(): void {
		list( , $order ) = $this->sent_order( '' );
		list( $id )      = $this->waiting_refund( $order );
		SyncJob::batch();
		$this->assertEmpty( $this->posts( 'CreditNotes' ) );
		$row = Ledger::get( $id );
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( "Its order's Xero contact is not recorded. Press Look again on the order, then Retry.", $row['message'] );
	}

	public function test_crash_after_sending_is_looked_up_then_sent_once_with_the_same_key(): void {
		list( , $order ) = $this->sent_order();
		list( $id )      = $this->waiting_refund( $order );
		XeroLab::ignore_idempotency( true );
		XeroLab::crash_at( 'after_sending' );
		$this->crashing_batch();
		$this->assertSame( 'sending', $this->status( $id ) );
		SyncJob::batch();
		$posts = $this->posts( 'CreditNotes' );
		$this->assertCount( 2, $posts );
		$this->assertSame( $posts[0]['idempotency_key'], $posts[1]['idempotency_key'] );
		$exact = array_filter( XeroLab::requests(), static fn( $r ) => 'GET' === $r['method'] && '/api.xro/2.0/CreditNotes' === $r['path'] && str_contains( $r['where'], '==' ) );
		$this->assertCount( 1, $exact );
		$this->assertCount( 1, XeroLab::credit_notes_held() );
		$this->assertSame( 'created', $this->status( $id ) );
	}

	public function test_crash_after_xero_stored_it_finds_it_and_posts_no_second(): void {
		list( , $order ) = $this->sent_order();
		list( $id )      = $this->waiting_refund( $order );
		XeroLab::ignore_idempotency( true );
		XeroLab::crash_at( 'after_answer' );
		$this->crashing_batch();
		SyncJob::batch();
		$this->assertCount( 1, $this->posts( 'CreditNotes' ) );
		$this->assertSame( 'created', $this->status( $id ) );
		$this->assertCount( 1, XeroLab::credit_notes_held() );
	}

	public function test_a_refund_from_before_the_installation_is_looked_up_by_label_first(): void {
		list( , $order ) = $this->sent_order();
		list( $id )      = $this->waiting_refund( $order );
		update_option( 'perfacct_installed_at', gmdate( 'Y-m-d H:i:s', time() + 86400 ) );
		XeroLab::seed_invoice( 'WC-' . $order->get_id() . ' R [9f8e7d6c-r999999]', '13.56', 'AUTHORISED', true );
		SyncJob::batch();
		$label = array_filter( XeroLab::requests(), static fn( $r ) => 'GET' === $r['method'] && '/api.xro/2.0/CreditNotes' === $r['path'] && str_contains( $r['where'], 'StartsWith("WC-' ) );
		$this->assertCount( 1, $label );
		$this->assertCount( 1, $this->posts( 'CreditNotes' ) );
		$this->assertSame( 'created', $this->status( $id ) );
	}

	public function test_a_refund_batch_makes_no_put_delete_or_post_to_an_existing_entry(): void {
		list( , $order ) = $this->sent_order();
		$this->waiting_refund( $order );
		SyncJob::batch();
		foreach ( XeroLab::requests() as $r ) {
			$this->assertNotContains( $r['method'], array( 'PUT', 'DELETE' ) );
			$this->assertDoesNotMatchRegularExpression( '#/(Invoices|CreditNotes)/#', $r['path'] );
		}
	}
}
