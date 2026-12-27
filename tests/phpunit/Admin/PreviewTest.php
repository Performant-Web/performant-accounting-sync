<?php
/**
 * The preview half of the Mapping and preview tab, its routes and header line 7 (SPEC F3, F5 line 7).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Admin\Screen;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Status;
use Performant\AccountingSync\Tests\Builder\BuilderCase;
use Performant\AccountingSync\Tests\Support\QueryCount;
use Performant\AccountingSync\Vault;
use WP_REST_Request;
use WP_REST_Response;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own table.

/**
 * Covers Admin\Preview, Admin\PreviewTab, the four routes and Status line 7.
 */
final class PreviewTest extends BuilderCase {

	private const TENANT = 't1';

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		$this->clear_orders();
		Lifecycle::install();
		delete_option( Settings::STATE );
		Vault::save_tokens(
			array(
				'access_token'  => 'a',
				'refresh_token' => 'r',
				'expires_at'    => time() + 1800,
			)
		);
		Settings::update_state(
			array(
				'tenant_id'   => self::TENANT,
				'tenant_name' => 'Lab Store Ltd',
				'siteurl'     => get_option( 'siteurl' ),
			)
		);
		$lists                 = Settings::cache()['lists'];
		$lists['organisation'] = array(
			'name'          => 'Lab',
			'base_currency' => 'CAD',
		);
		Settings::update_cache( array( 'lists' => $lists ) );
		Settings::set_sync_on( false );
		Settings::update(
			array(
				'confirmed_at'   => '',
				'confirmed_hash' => '',
				'start_date'     => '',
			)
		);
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $admin )->add_cap( 'manage_woocommerce' );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$_GET['tab'] = 'mapping';
	}

	public function tear_down(): void {
		$this->drop();
		Vault::forget();
		Clock::reset();
		unset( $_GET['tab'], $_GET['perfacct_order'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Orders and their items from earlier tests survive the rollback in this table set-up; start clean.
	 */
	private function clear_orders(): void {
		global $wpdb;
		foreach ( (array) wc_get_orders(
			array(
				'limit'  => -1,
				'return' => 'ids',
			)
		) as $id ) {
			wp_delete_post( (int) $id, true );
		}
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_order_items" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_order_itemmeta" );
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
	}

	private function mug_order(): \WC_Order {
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_total( '10.00' );
		$shipping->set_taxes( array( 'total' => array( 4 => '1.30' ) ) );
		$order = $this->order( array( $this->product_item( 'Blue Mug (MUG-1)', 3, '36.00', array( 4 => '4.68' ) ), $shipping ), '5.98', '51.98' );
		$order->set_status( 'completed' );
		$order->save();
		return $order;
	}

	private function call( string $method, string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/performant-accounting/v1' . $path );
		$request->set_header( 'Content-Type', 'application/json' );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		return rest_do_request( $request );
	}

	private function page(): string {
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	private function record( int $id, string $status, string $date ): void {
		Ledger::insert(
			array(
				'tenant_id'  => self::TENANT,
				'doc_type'   => 'order',
				'doc_id'     => $id,
				'order_id'   => $id,
				'doc_number' => (string) $id,
				'doc_date'   => $date,
				'wc_total'   => '10.00',
				'currency'   => 'CAD',
				'reference'  => 'WC-' . $id . ' [9f8e7d6c-o' . $id . ']',
				'status'     => $status,
				'reason'     => null,
			)
		);
	}

	public function test_the_preview_is_the_entry_that_would_be_sent(): void {
		$order = $this->mug_order();
		$data  = $this->call( 'GET', '/preview', array( 'order' => $order->get_id() ) )->get_data();
		$entry = $data['entry'];
		$this->assertSame( 'ACCREC', $entry['type'] );
		$this->assertSame( 'DRAFT', $entry['status'] );
		$this->assertSame( 'Web store customers', $entry['contact'] );
		$this->assertSame( Ledger::reference( $order ), $entry['reference'] );
		$this->assertSame( 'CAD', $entry['currency'] );
		$this->assertCount( 2, $entry['lines'], (string) wp_json_encode( $entry['lines'] ) );
		$this->assertSame( 'Blue Mug (MUG-1)', $entry['lines'][0]['description'] );
		$this->assertSame( '3', $entry['lines'][0]['quantity'] );
		$this->assertSame( '12.0000', $entry['lines'][0]['unit_amount'] );
		$this->assertSame( '4.68', $entry['lines'][0]['tax_amount'] );
		$this->assertSame( 'Shipping: Flat rate', $entry['lines'][1]['description'] );
		$this->assertSame( '1.30', $entry['lines'][1]['tax_amount'] );
		$this->assertSame( '51.98', $entry['total'] );
		$this->assertSame( '51.98', $data['order_total'] );
		$this->assertTrue( $data['equal'] );
		$this->assertTrue( $data['can_confirm'] );
		$this->assertContains( 'Shipping address', $data['fields']['never'] );
	}

	public function test_the_preview_makes_no_outside_call(): void {
		$calls  = 0;
		$filter = static function ( $pre ) use ( &$calls ) {
			++$calls;
			return $pre;
		};
		add_filter( 'pre_http_request', $filter );
		$order = $this->mug_order();
		$this->call( 'GET', '/preview', array( 'order' => $order->get_id() ) );
		$this->page();
		remove_filter( 'pre_http_request', $filter );
		$this->assertSame( 0, $calls );
	}

	public function test_the_preview_makes_at_most_4_queries_of_ours(): void {
		$order = $this->mug_order();
		QueryCount::start();
		$this->call( 'GET', '/preview', array( 'order' => $order->get_id() ) );
		$ours = QueryCount::ours();
		// A floor: an empty or mis-filtered query log must not pass the ceiling.
		$this->assertGreaterThan( 0, count( $ours ), 'No query of ours was counted.' );
		$this->assertLessThanOrEqual( 4, count( $ours ), implode( "\n", array_column( $ours, 0 ) ) );
	}

	public function test_an_unmapped_tax_set_names_the_mapping_and_blocks_confirm(): void {
		$order = $this->order( array( $this->product_item( 'Other', 1, '10.00', array( 9 => '1.00' ) ) ), '1.00', '11.00' );
		$data  = $this->call( 'GET', '/preview', array( 'order' => $order->get_id() ) )->get_data();
		$this->assertContains( 'tax:9', $data['missing'] );
		$this->assertFalse( $data['can_confirm'] );
		$_GET['perfacct_order'] = (string) $order->get_id();
		$html                   = $this->page();
		$this->assertStringContainsString( 'Map the tax rates used by this order first', $html );
		$this->assertStringNotContainsString( 'Looks right, confirm', $html );
	}

	public function test_totals_that_differ_block_confirm(): void {
		$order = $this->order(
			array(
				$this->product_item( 'A', 1, '10', array( 4 => '1.00' ) ),
				$this->product_item( 'B', 1, '20', array( 4 => '1.00' ) ),
			),
			'2.05',
			'32.05'
		);
		$data  = $this->call( 'GET', '/preview', array( 'order' => $order->get_id() ) )->get_data();
		$this->assertFalse( $data['equal'] );
		$this->assertFalse( $data['can_confirm'] );
		$this->assertSame( 'perfacct_totals_differ', $this->call( 'POST', '/confirm', array( 'order' => $order->get_id() ) )->get_data()['code'] );
	}

	public function test_another_currency_is_not_sent_in_words(): void {
		$order = $this->mug_order();
		$order->set_currency( 'USD' );
		$order->save();
		$data = $this->call( 'GET', '/preview', array( 'order' => $order->get_id() ) )->get_data();
		$this->assertSame( 'skipped', $data['eligibility']['status'] );
		$this->assertSame( 'currency', $data['eligibility']['reason'] );
		$this->assertStringContainsString( "Not sent: currency differs from the organisation's base currency", $data['eligibility']['text'] );
	}

	public function test_the_oldest_waiting_record_is_chosen_over_a_newer_one(): void {
		$old = $this->mug_order();
		$new = $this->mug_order();
		$this->record( $new->get_id(), 'needs_mapping', '2026-12-02 00:00:00' );
		$this->record( $old->get_id(), 'waiting', '2026-12-01 00:00:00' );
		$data = $this->call( 'GET', '/preview' )->get_data();
		$this->assertSame( $old->get_id(), $data['order_id'] );
	}

	public function test_without_records_the_newest_completed_order_in_the_window(): void {
		$first = $this->mug_order();
		$first->set_status( 'completed' );
		$first->set_date_created( time() - 7200 );
		$first->save();
		$last = $this->mug_order();
		$last->set_status( 'completed' );
		$last->set_date_created( time() - 3600 );
		$last->save();
		$this->assertSame( $last->get_id(), $this->call( 'GET', '/preview' )->get_data()['order_id'] );
	}

	public function test_no_order_gives_the_empty_state(): void {
		$data = $this->call( 'GET', '/preview' )->get_data();
		$this->assertTrue( $data['empty'] ?? false, (string) wp_json_encode( $data ) );
		$this->assertStringContainsString( 'Switch syncing on: the first order will wait here for you to preview and confirm.', $data['text'] );
		$html = $this->page();
		$this->assertStringContainsString( 'Switch syncing on', $html );
		$this->assertStringNotContainsString( 'Looks right, confirm', $html );
	}

	public function test_an_unknown_order_is_404(): void {
		$response = $this->call( 'GET', '/preview', array( 'order' => 999999 ) );
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'perfacct_not_found', $response->get_data()['code'] );
	}

	public function test_sync_on_needs_the_mapping_and_keeps_the_first_start_date(): void {
		Settings::update( array( 'tax_none' => '' ) );
		$response = $this->call( 'POST', '/sync-on' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfacct_mapping_incomplete', $response->get_data()['code'] );
		$this->assertFalse( Settings::sync_on() );

		Settings::update( array( 'tax_none' => 'NONE' ) );
		$this->assertSame( 200, $this->call( 'POST', '/sync-on' )->get_status() );
		$this->assertTrue( Settings::sync_on() );
		$this->assertSame( wp_date( 'Y-m-d' ), Settings::get()['start_date'] );
		Settings::update( array( 'start_date' => '2026-01-05' ) );
		$this->call( 'POST', '/sync-on' );
		$this->assertSame( '2026-01-05', Settings::get()['start_date'] );
	}

	public function test_confirm_stores_the_confirmation_and_sync_off_keeps_it(): void {
		$order = $this->mug_order();
		$this->assertFalse( Mapping::confirmed() );
		$this->assertSame( 200, $this->call( 'POST', '/confirm', array( 'order' => $order->get_id() ) )->get_status() );
		$this->assertTrue( Mapping::confirmed() );
		Settings::set_sync_on( true );
		$this->assertSame( 200, $this->call( 'POST', '/sync-off' )->get_status() );
		$this->assertFalse( Settings::sync_on() );
		$this->assertTrue( Mapping::confirmed() );
		$this->assertSame( 404, $this->call( 'POST', '/confirm', array( 'order' => 999999 ) )->get_status() );
	}

	public function test_routes_refuse_a_subscriber_and_a_visitor(): void {
		$routes = array(
			array( 'GET', '/preview' ),
			array( 'POST', '/sync-on' ),
			array( 'POST', '/sync-off' ),
			array( 'POST', '/confirm' ),
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( $routes as $route ) {
			$this->assertSame( 403, $this->call( $route[0], $route[1] )->get_status(), $route[1] );
		}
		wp_set_current_user( 0 );
		foreach ( $routes as $route ) {
			$this->assertSame( 401, $this->call( $route[0], $route[1] )->get_status(), $route[1] );
		}
	}

	public function test_header_line_7_counts_waiting_documents_until_confirmed(): void {
		Settings::set_sync_on( true );
		foreach ( array( 1, 2, 3 ) as $id ) {
			$this->record( $id, 'waiting', '2026-12-01 00:00:00' );
		}
		$header = Status::header();
		$this->assertSame( 7, $header['line'] );
		$this->assertSame( 'amber', $header['colour'] );
		$this->assertSame( '3 documents are waiting. Preview and confirm to start sending.', $header['text'] );
		$this->call( 'POST', '/confirm', array( 'order' => $this->mug_order()->get_id() ) );
		$this->assertNotSame( 7, Status::header()['line'] );
	}
}
