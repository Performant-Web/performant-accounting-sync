<?php
/**
 * Rest tests: the F1 routes through rest_do_request, against the lab.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Jobs\SyncJob;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\Lists;
use Performant\AccountingSync\Xero\OAuth;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/xero/XeroLab.php';

/**
 * Covers Rest (SPEC §9 REST, F1, F5's 401/403 criterion).
 */
final class RestTest extends WP_UnitTestCase {

	private const ROUTES = array( '/credentials', '/connect', '/organisation', '/disconnect', '/lists/refresh', '/mapping', '/scan', '/settings', '/check-before-sending', '/backfill', '/records/cleanup' );

	public function test_records_refuses_an_unknown_status_naming_the_field(): void {
		$request = new WP_REST_Request( 'GET', '/performant-accounting/v1/records' );
		$request->set_query_params( array( 'status' => 'bogus' ) );
		$response = rest_do_request( $request );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'status', $response->get_data()['data']['field'] );
	}

	public function test_records_answers_403_and_401(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/performant-accounting/v1/records' ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, rest_do_request( new WP_REST_Request( 'GET', '/performant-accounting/v1/records' ) )->get_status() );
	}

	/**
	 * The administrator's id.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Whether this test made real (not temporary) tables, to drop in tear_down().
	 *
	 * @var bool
	 */
	private bool $real_tables = false;

	public function set_up(): void {
		parent::set_up();
		XeroLab::start();
		Vault::forget();
		delete_option( Settings::STATE );
		delete_option( Settings::CACHE );
		delete_option( Settings::OPTION );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $this->admin )->add_cap( 'manage_woocommerce' );
		if ( is_multisite() ) {
			grant_super_admin( $this->admin );
		}
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		if ( $this->real_tables ) {
			$this->drop_real_tables();
		}
		XeroLab::stop();
		Vault::forget();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * POST a route as the current user.
	 *
	 * @param string               $path Route path.
	 * @param array<string, mixed> $body JSON body.
	 */
	private function post( string $path, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/performant-accounting/v1' . $path );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	/**
	 * A credentials body.
	 *
	 * @param string $id     Client id.
	 * @param string $secret Client secret.
	 * @param bool   $tenant Add a tenant id, for routes that take one.
	 * @return array<string, string>
	 */
	private function creds( string $id, string $secret, bool $tenant = false ): array {
		$body = array(
			'client_id'     => $id,
			'client_secret' => $secret,
		);
		return $tenant ? $body + array( 'tenant_id' => 'x' ) : $body;
	}

	private function code( WP_REST_Response $response ): string {
		return (string) ( $response->get_data()['code'] ?? '' );
	}

	private function credentials(): void {
		$this->post( '/credentials', $this->creds( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET ) );
	}

	/**
	 * Connect through the callback with the lab's set of organisations.
	 *
	 * @param string $set one or two.
	 */
	private function connect_through( string $set ): void {
		$this->credentials();
		XeroLab::set_connections( $set );
		$this->post( '/connect' );
		$state = (string) get_transient( 'perfacct_oauth_' . $this->admin );
		OAuth::callback( array( 'state' => $state ), $this->admin );
	}

	public function test_credentials_refuse_an_empty_secret(): void {
		$response = $this->post( '/credentials', $this->creds( 'abc', '  ' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfacct_invalid', $this->code( $response ) );
		$this->assertFalse( Vault::has_credentials() );
	}

	public function test_credentials_refuse_201_characters(): void {
		$response = $this->post( '/credentials', $this->creds( str_repeat( 'a', 201 ), 'secret' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfacct_invalid', $this->code( $response ) );
	}

	public function test_credentials_save_and_never_echo(): void {
		$response = $this->post( '/credentials', $this->creds( ' ' . XeroLab::CLIENT_ID . ' ', XeroLab::CLIENT_SECRET ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'saved' => true ), $response->get_data() );
		$body = (string) wp_json_encode( $response->get_data() );
		$this->assertStringNotContainsString( XeroLab::CLIENT_ID, $body );
		$this->assertStringNotContainsString( XeroLab::CLIENT_SECRET, $body );
		$this->assertSame( XeroLab::CLIENT_ID, Vault::credentials()['client_id'] );
	}

	public function test_connect_needs_credentials_then_answers_the_url(): void {
		$response = $this->post( '/connect' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfacct_no_credentials', $this->code( $response ) );

		$this->credentials();
		$response = $this->post( '/connect' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringStartsWith( 'https://login.xero.com/', $response->get_data()['url'] );
		$this->assertSame( array( 'url' ), array_keys( $response->get_data() ) );
		$this->assertSame( array(), XeroLab::requests() );
	}

	public function test_connect_while_connected_is_refused(): void {
		$this->connect_through( 'one' );
		$this->assertTrue( OAuth::is_connected() );
		$response = $this->post( '/connect' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfacct_connected', $this->code( $response ) );
	}

	public function test_organisation_must_be_in_the_list(): void {
		$this->connect_through( 'two' );
		$response = $this->post( '/organisation', array( 'tenant_id' => 'not-in-list' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfacct_invalid', $this->code( $response ) );
		$this->assertFalse( OAuth::is_connected() );

		$response = $this->post( '/organisation', array( 'tenant_id' => XeroLab::TENANT_TWO ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['connected'] );
		$this->assertSame( 'Second Lab Co', $data['organisation']['name'] );
		$this->assertTrue( $data['lists_ready'] );
		$this->assertNoSecret( $data );
	}

	public function test_lists_refresh_needs_a_connection(): void {
		$response = $this->post( '/lists/refresh' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfacct_not_connected', $this->code( $response ) );
		$this->assertSame( array(), XeroLab::requests() );
	}

	public function test_lists_refresh_counts_the_lists(): void {
		$this->connect_through( 'one' );
		$response = $this->post( '/lists/refresh' );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 3, $data['accounts'] );
		$this->assertSame( 3, $data['tax_rates'] );
		$this->assertSame( 'Lab Store Ltd', $data['organisation']['name'] );
		$this->assertNotSame( '', $data['read_at'] );
		$this->assertNoSecret( $data );
	}

	public function test_lists_refresh_failure_answers_502(): void {
		$this->connect_through( 'one' );
		XeroLab::queue( 'tax_rates', array( '500' ) );
		$response = $this->post( '/lists/refresh' );
		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 'perfacct_xero_unreadable', $this->code( $response ) );
		$this->assertSame( Lists::ERROR_TEXT, $response->get_data()['message'] );
		$this->assertSame( "Couldn't read from Xero. Press Refresh from Xero.", $response->get_data()['message'] );
	}

	public function test_mapping_needs_a_connection(): void {
		$response = $this->post( '/mapping', array( 'account_sales' => '200' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfacct_not_connected', $this->code( $response ) );
	}

	public function test_mapping_refuses_an_unknown_account_naming_the_field(): void {
		$this->connect_through( 'one' );
		$response = $this->post( '/mapping', array( 'account_sales' => '999' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfacct_invalid', $this->code( $response ) );
		$this->assertSame( 'account_sales', $response->get_data()['data']['field'] );
	}

	public function test_mapping_saves_and_a_change_after_confirm_clears_the_confirmation(): void {
		$this->connect_through( 'one' );
		$response = $this->post(
			'/mapping',
			array(
				'account_sales'    => '200',
				'account_shipping' => '260',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'saved'                => true,
				'confirmation_cleared' => false,
			),
			$response->get_data()
		);
		$this->assertSame( '200', Settings::get()['account_sales'] );
		Settings::update( array( 'confirmed_hash' => Mapping::hash() ) );
		$response = $this->post( '/mapping', array( 'account_shipping' => '400' ) );
		$this->assertTrue( $response->get_data()['confirmation_cleared'] );
		$this->assertSame( '', Settings::get()['confirmed_hash'] );
	}

	public function test_scan_starts_once_then_is_busy(): void {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$this->assertSame( 409, $this->post( '/scan' )->get_status() );
		$this->connect_through( 'one' );
		Settings::update_state( array( 'jobs' => null ) );
		$first = $this->post( '/scan' );
		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( array( 'started' => true ), $first->get_data() );
		$second = $this->post( '/scan' );
		$this->assertSame( 409, $second->get_status() );
		$this->assertSame( 'perfacct_busy', $this->code( $second ) );
		$status = rest_do_request( new WP_REST_Request( 'GET', '/performant-accounting/v1/status' ) )->get_data();
		$this->assertSame( 'running', $status['jobs']['scan']['status'] );
	}

	public function test_backfill_needs_recording_then_starts_once_then_is_busy(): void {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$this->assertSame( 'perfacct_not_connected', $this->code( $this->post( '/backfill' ) ) );
		$this->connect_through( 'one' );
		$this->assertSame( 409, $this->post( '/backfill' )->get_status(), 'Not switched on.' );
		Settings::set_sync_on( true );
		Settings::update_state( array( 'jobs' => null ) );
		$first = $this->post( '/backfill' );
		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( array( 'started' => true ), $first->get_data() );
		$second = $this->post( '/backfill' );
		$this->assertSame( 409, $second->get_status() );
		$this->assertSame( 'perfacct_busy', $this->code( $second ) );
	}

	public function test_disconnect(): void {
		$this->connect_through( 'one' );
		$response = $this->post( '/disconnect' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'disconnected' => true ), $response->get_data() );
		$this->assertFalse( OAuth::is_connected() );
	}

	public function test_a_subscriber_gets_403_everywhere_and_nothing_changes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( self::ROUTES as $path ) {
			$response = $this->post( $path, $this->creds( 'a', 'b', true ) );
			$this->assertSame( 403, $response->get_status(), $path );
		}
		$this->assertFalse( Vault::has_credentials() );
		$this->assertSame( array(), XeroLab::requests() );
	}

	public function test_logged_out_gets_401_everywhere(): void {
		wp_set_current_user( 0 );
		foreach ( self::ROUTES as $path ) {
			$this->assertSame( 401, $this->post( $path, $this->creds( 'a', 'b' ) )->get_status(), $path );
		}
		$this->assertFalse( Vault::has_credentials() );
	}

	public function test_the_capability_filter_shuts_out_a_shop_manager(): void {
		if ( null === get_role( 'shop_manager' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active: no shop manager role.' );
		}
		$manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		// WooCommerce gives the role its capabilities on install, which the test database may not have run.
		get_user_by( 'id', $manager )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $manager );
		$this->assertFalse( current_user_can( 'manage_options' ) );
		$this->assertSame( 200, $this->post( '/credentials', $this->creds( 'a', 'b' ) )->get_status() );

		add_filter( 'perfacct_capability', static fn() => 'manage_options' );
		foreach ( self::ROUTES as $path ) {
			$this->assertSame( 403, $this->post( $path )->get_status(), $path );
		}
	}

	public function test_record_actions_refuse_a_subscriber_and_a_logged_out_caller(): void {
		foreach ( array( 'retry', 'look-again', 'send-anyway', 'handled', 'resolve', 'create-again' ) as $action ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
			$this->assertSame( 403, $this->post( "/records/1/{$action}", array( 'version' => 0 ) )->get_status() );
			wp_set_current_user( 0 );
			$this->assertSame( 401, $this->post( "/records/1/{$action}", array( 'version' => 0 ) )->get_status() );
		}
	}

	public function test_check_before_sending_needs_a_connection(): void {
		$response = $this->post( '/check-before-sending' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfacct_not_connected', $this->code( $response ) );
	}

	public function test_check_before_sending_answers_the_count(): void {
		$this->connect_through( 'one' );
		Lifecycle::install();
		$tenant = OAuth::tenant()['id'];
		foreach ( array( 'waiting', 'failed', 'created' ) as $i => $status ) {
			Ledger::insert(
				array(
					'tenant_id'  => $tenant,
					'doc_type'   => 'order',
					'doc_id'     => 5000 + $i,
					'order_id'   => 5000 + $i,
					'doc_number' => (string) ( 5000 + $i ),
					'doc_date'   => '2026-01-01 00:00:00',
					'wc_total'   => '10.00',
					'currency'   => 'GBP',
					'reference'  => 'WC-' . ( 5000 + $i ),
					'status'     => $status,
				)
			);
		}
		$response = $this->post( '/check-before-sending' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 2, $response->get_data()['flagged'] );
		$this->assertSame( '2 documents will be checked in Xero before they are sent.', $response->get_data()['message'] );
	}

	/**
	 * Install the tables for real: the suite's temporary tables can't be named twice in one query, on MySQL,
	 * and Remove old records looks for an order's refund records with a self-join.
	 */
	private function install_real_tables(): void {
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->real_tables = true;
		$this->drop_real_tables();
		Lifecycle::install();
	}

	private function drop_real_tables(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( 'perfacct_db_version' );
	}

	/**
	 * Connect, then add one old record that may be removed and one that may not.
	 */
	private function old_records(): string {
		$this->connect_through( 'one' );
		$this->install_real_tables();
		$tenant = OAuth::tenant()['id'];
		foreach ( array( 'created', 'waiting' ) as $i => $status ) {
			Ledger::insert(
				array(
					'tenant_id'  => $tenant,
					'doc_type'   => 'order',
					'doc_id'     => 6000 + $i,
					'order_id'   => 6000 + $i,
					'doc_number' => (string) ( 6000 + $i ),
					'doc_date'   => '2020-01-01 00:00:00',
					'wc_total'   => '10.00',
					'currency'   => 'GBP',
					'reference'  => 'WC-' . ( 6000 + $i ),
					'status'     => $status,
				)
			);
		}
		return $tenant;
	}

	public function test_cleanup_dry_run_answers_the_count_and_removes_nothing(): void {
		$tenant   = $this->old_records();
		$response = $this->post( '/records/cleanup', array( 'dry_run' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'count'   => 1,
				'cutoff'  => Ledger::cutoff(),
				'removed' => false,
			),
			$response->get_data()
		);
		$this->assertSame( 1, Ledger::count_status( $tenant, 'created' ) );
		$this->assertSame( '', Settings::get()['removed_before'] );
	}

	public function test_cleanup_removes_the_count_and_moves_removed_before(): void {
		$tenant   = $this->old_records();
		$response = $this->post( '/records/cleanup' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'count'   => 1,
				'cutoff'  => Ledger::cutoff(),
				'removed' => true,
			),
			$response->get_data()
		);
		$this->assertSame( 0, Ledger::count_status( $tenant, 'created' ) );
		$this->assertSame( 1, Ledger::count_status( $tenant, 'waiting' ) );
		$this->assertSame( Ledger::cutoff(), Settings::get()['removed_before'] );
	}

	/**
	 * A connected tenant's record with an entry in Xero.
	 *
	 * @param string $status      Record status.
	 * @param string $xero_status Xero's status as read.
	 * @param string $tenant      Tenant id ('' for the connected one).
	 */
	private function entry_record( string $status, string $xero_status, string $tenant = '' ): int {
		global $wpdb;
		Lifecycle::install();
		$n     = 7000 + (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::records_table() . '`' ); // phpcs:ignore WordPress.DB
		$id    = (int) Ledger::insert(
			array(
				'tenant_id'  => '' === $tenant ? OAuth::tenant()['id'] : $tenant,
				'doc_type'   => 'order',
				'doc_id'     => $n,
				'order_id'   => $n,
				'doc_number' => (string) $n,
				'doc_date'   => '2026-01-01 00:00:00',
				'wc_total'   => '10.00',
				'currency'   => 'GBP',
				'reference'  => 'WC-' . $n . ' [9f8e7d6c-o' . $n . ']',
				'status'     => $status,
			)
		)['id'];
		$entry = array(
			'xero_id'     => 'a0000000-0000-4000-8000-000000000001',
			'xero_number' => 'INV-1',
			'xero_status' => $xero_status,
		);
		$wpdb->update( Lifecycle::records_table(), $entry, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $id;
	}

	public function test_check_refuses_51_ids_and_a_bad_list_and_needs_a_connection(): void {
		$this->assertSame( 'perfacct_not_connected', $this->code( $this->post( '/records/check', array( 'ids' => array( 1 ) ) ) ) );
		$this->assertSame( 'perfacct_too_many', $this->code( $this->post( '/records/check', array( 'ids' => range( 1, 51 ) ) ) ) );
		$this->assertSame( 'perfacct_bad_ids', $this->code( $this->post( '/records/check', array( 'ids' => array() ) ) ) );
		$this->assertSame( 'perfacct_bad_ids', $this->code( $this->post( '/records/check', array( 'ids' => array( 'x' ) ) ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->post( '/records/check', array( 'ids' => array( 1 ) ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->post( '/records/check', array( 'ids' => array( 1 ) ) )->get_status() );
	}

	public function test_check_makes_no_call_for_a_waiting_record(): void {
		$this->connect_through( 'one' );
		$id     = $this->entry_record( 'waiting', 'DRAFT' );
		$before = count( XeroLab::requests() );
		$answer = $this->post( '/records/check', array( 'ids' => array( $id ) ) );
		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame( $before, count( XeroLab::requests() ) );
		$this->assertSame( 'DRAFT', Ledger::get( $id )['xero_status'] );
	}

	public function test_check_stores_the_status_and_create_again_resets_the_record(): void {
		$this->connect_through( 'one' );
		XeroLab::seed_invoice( 'x', '10.00', 'DELETED' );
		$id = $this->entry_record( 'created', 'AUTHORISED' );
		$this->assertSame( 'perfacct_wrong_status', $this->code( $this->post( "/records/{$id}/create-again", array( 'version' => 0 ) ) ) );
		$this->post( '/records/check', array( 'ids' => array( $id ) ) );
		$row = Ledger::get( $id );
		$this->assertSame( 'DELETED', $row['xero_status'] );
		$this->assertSame( 'perfacct_changed', $this->code( $this->post( "/records/{$id}/create-again", array( 'version' => 99 ) ) ) );
		$this->assertSame( 200, $this->post( "/records/{$id}/create-again", array( 'version' => (int) $row['version'] ) )->get_status() );
		$after = Ledger::get( $id );
		$this->assertSame( 'waiting', $after['status'] );
		$this->assertSame( 2, (int) $after['attempt'] );
		$this->assertSame( 0, (int) $after['lookup_first'] );
		$this->assertSame( 1, (int) $after['label_checked'] );
		$this->assertNull( $after['xero_id'] );
		$this->assertNull( $after['xero_status'] );
	}

	public function test_create_again_then_one_batch_posts_once_with_attempt_two_and_no_label_lookup(): void {
		if ( ! class_exists( 'WC_Order' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$this->connect_through( 'one' );
		Settings::update(
			array(
				'trigger_status'   => 'completed',
				'account_sales'    => '200',
				'account_shipping' => '260',
				'account_fees'     => '400',
				'tax_none'         => 'NONE',
			)
		);
		Settings::update( array( 'confirmed_hash' => Mapping::hash() ) );
		Settings::set_sync_on( true );
		Clock::$fake_sleep = true;

		// Real tables, as RecoveryTest has them: the contact lookup checks the table exists.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( 'perfacct_db_version' );
		Lifecycle::install();
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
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
		$id = (int) Ledger::insert(
			array(
				'tenant_id'  => OAuth::tenant()['id'],
				'doc_type'   => 'order',
				'doc_id'     => $order->get_id(),
				'order_id'   => $order->get_id(),
				'doc_number' => (string) $order->get_order_number(),
				'doc_date'   => '2026-01-01 00:00:00',
				'wc_total'   => '10.0000',
				'currency'   => 'CAD',
				'reference'  => Ledger::reference( $order ),
				'status'     => 'created',
			)
		)['id'];
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Lifecycle::records_table(),
			array(
				'status'      => 'created',
				'xero_id'     => 'a0000000-0000-4000-8000-000000000001',
				'xero_number' => 'INV-1',
				'xero_status' => 'DELETED',
			),
			array( 'id' => $id )
		);
		$version = (int) Ledger::get( $id )['version'];
		$this->assertSame( 200, $this->post( "/records/{$id}/create-again", array( 'version' => $version ) )->get_status() );
		$before = count( XeroLab::requests() );

		SyncJob::batch();

		$seen  = array_slice( XeroLab::requests(), $before );
		$posts = array_values( array_filter( $seen, static fn( $r ) => 'POST' === $r['method'] && '/api.xro/2.0/Invoices' === $r['path'] ) );
		$this->assertCount( 1, $posts );
		$this->assertStringEndsWith( "-o-{$order->get_id()}-2", $posts[0]['idempotency_key'] );
		foreach ( $seen as $request ) {
			$this->assertStringNotContainsString( 'Reference.StartsWith', (string) ( $request['where'] ?? '' ) );
		}
	}

	public function test_with_the_records_table_missing_check_answers_empty_and_create_again_404s(): void {
		$this->connect_through( 'one' );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' ); // phpcs:ignore WordPress.DB
		$before = count( XeroLab::requests() );
		$check  = $this->post( '/records/check', array( 'ids' => array( 1 ) ) );
		$this->assertSame( 200, $check->get_status() );
		$this->assertSame( array(), $check->get_data()['records'] );
		$this->assertSame( $before, count( XeroLab::requests() ) );
		$again = $this->post( '/records/1/create-again', array( 'version' => 0 ) );
		$this->assertSame( 404, $again->get_status() );
		$this->assertSame( 'perfacct_not_found', $this->code( $again ) );
		Lifecycle::install();
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_create_again_refuses_another_tenants_record(): void {
		$this->connect_through( 'one' );
		$id = $this->entry_record( 'created', 'DELETED', 'other-tenant' );
		$this->assertSame( 'perfacct_read_only', $this->code( $this->post( "/records/{$id}/create-again", array( 'version' => 0 ) ) ) );
	}

	/**
	 * No secret, token or state in an answer (Must never 8).
	 *
	 * @param array<string, mixed> $data The answer.
	 */
	private function assertNoSecret( array $data ): void {
		$body = (string) wp_json_encode( $data );
		foreach ( array( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET, 'lab-access-', 'lab-refresh-' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $body );
		}
	}
}
