<?php
/**
 * Contacts (shared mode) tests, against the Xero lab.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Contacts;
use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Status;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\Client;
use Performant\AccountingSync\Xero\OAuth;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own tables.

require_once dirname( __DIR__ ) . '/fixtures/xero/XeroLab.php';

/**
 * Covers Contacts::resolve_shared() and the map writes.
 */
final class ContactsTest extends WP_UnitTestCase {

	/**
	 * Orders made here; the table drops commit, so they are deleted by hand.
	 *
	 * @var int[]
	 */
	private array $made = array();

	private const LAB_ID = 'c0000000-0000-4000-8000-000000000001';

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		Lifecycle::install();
		update_option( 'perfacct_site_key', '9f8e7d6c' );
		Events::clear();
		delete_option( 'perfacct_settings' );
		delete_option( 'perfacct_state' );
		XeroLab::start();
		$auth = 'Basic ' . base64_encode( XeroLab::CLIENT_ID . ':' . XeroLab::CLIENT_SECRET ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		wp_remote_post(
			'https://identity.xero.com/connect/token',
			array(
				'headers' => array( 'Authorization' => $auth ),
				'body'    => array( 'grant_type' => 'authorization_code' ),
			)
		);
	}

	public function tear_down() {
		foreach ( $this->made as $id ) {
			wp_delete_post( $id, true );
			$order = wc_get_order( $id );
			if ( $order ) {
				$order->delete( true );
			}
		}
		$this->made = array();
		XeroLab::stop();
		Events::clear();
		Vault::forget();
		delete_option( 'perfacct_settings' );
		delete_option( 'perfacct_state' );
		$this->drop();
		parent::tear_down();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
	}

	private function client(): Client {
		return new Client( XeroLab::TENANT_ONE, static fn() => 'lab-access-1' );
	}

	/**
	 * Contact requests seen.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function calls(): array {
		return array_values( array_filter( XeroLab::requests(), static fn( $r ) => '/api.xro/2.0/Contacts' === $r['path'] ) );
	}

	private function rows(): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM `' . Lifecycle::contacts_table() . '`', ARRAY_A );
	}

	public function test_lookup_stores_the_lab_contact_then_no_request(): void {
		$res = Contacts::resolve_shared( $this->client(), XeroLab::TENANT_ONE );
		$this->assertSame(
			array(
				'kind'       => 'ok',
				'contact_id' => self::LAB_ID,
			),
			$res
		);
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( '0', $rows[0]['created_by_us'] );
		$this->assertCount( 1, $this->calls() );

		$this->assertSame( self::LAB_ID, Contacts::resolve_shared( $this->client(), XeroLab::TENANT_ONE )['contact_id'] );
		$this->assertCount( 1, $this->calls() );
	}

	public function test_none_found_creates_once_with_the_key(): void {
		XeroLab::queue( 'contacts', array( 'none' ) );
		$res = Contacts::resolve_shared( $this->client(), XeroLab::TENANT_ONE );
		$this->assertSame( 'ok', $res['kind'] );
		$calls = $this->calls();
		$this->assertSame( array( 'GET', 'POST' ), array_column( $calls, 'method' ) );
		$this->assertSame( 'perfacct-9f8e7d6c-11111111-c-shared-1', $calls[1]['idempotency_key'] );
		$rows = $this->rows();
		$this->assertSame( '1', $rows[0]['created_by_us'] );
		$this->assertSame( $res['contact_id'], $rows[0]['xero_contact_id'] );
	}

	public function test_two_found_uses_the_first(): void {
		XeroLab::queue( 'contacts', array( 'two' ) );
		$this->assertSame( self::LAB_ID, Contacts::resolve_shared( $this->client(), XeroLab::TENANT_ONE )['contact_id'] );
	}

	public function test_create_400_fails_with_redacted_message_and_no_row(): void {
		XeroLab::queue( 'contacts', array( 'none' ) );
		XeroLab::queue( 'contact_create', array( 'name-taken' ) );
		$res = Contacts::resolve_shared( $this->client(), XeroLab::TENANT_ONE );
		$this->assertSame( 'failed', $res['kind'] );
		$this->assertStringContainsString( 'already assigned to another contact', $res['message'] );
		$this->assertStringNotContainsString( 'Web store customers', $res['message'] );
		$this->assertSame( array(), $this->rows() );

		XeroLab::queue( 'contacts', array( 'none' ) );
		XeroLab::queue( 'contact_create', array( '400' ) );
		$this->assertSame( 'The lab says this is not valid', Contacts::resolve_shared( $this->client(), XeroLab::TENANT_ONE )['message'] );
	}

	public function test_create_timeout_is_no_answer_and_next_call_looks_up_first(): void {
		XeroLab::queue( 'contacts', array( 'none' ) );
		XeroLab::queue( 'contact_create', array( 'timeout' ) );
		$this->assertSame( 'no_answer', Contacts::resolve_shared( $this->client(), XeroLab::TENANT_ONE )['kind'] );
		$this->assertSame( array(), $this->rows() );

		Contacts::resolve_shared( $this->client(), XeroLab::TENANT_ONE );
		$this->assertSame( array( 'GET', 'POST', 'GET' ), array_column( $this->calls(), 'method' ) );
	}

	public function test_forget_shared_then_new_name_looks_up_the_new_name(): void {
		Contacts::resolve_shared( $this->client(), XeroLab::TENANT_ONE );
		Contacts::forget_shared( XeroLab::TENANT_ONE );
		$this->assertSame( array(), $this->rows() );
		Settings::update( array( 'shared_contact_name' => 'Shop sales' ) );
		XeroLab::queue( 'contacts', array( 'none' ) );
		Contacts::resolve_shared( $this->client(), XeroLab::TENANT_ONE );
		$this->assertSame( 'Name=="Shop sales"', $this->latest_lookup_name() );
	}

	public function test_shared_mapped_answers_the_id_then_nothing_after_forget(): void {
		$this->assertSame( '', Contacts::shared_mapped( XeroLab::TENANT_ONE ) );
		Contacts::resolve_shared( $this->client(), XeroLab::TENANT_ONE );
		$this->assertSame( self::LAB_ID, Contacts::shared_mapped( XeroLab::TENANT_ONE ) );
		Contacts::forget_shared( XeroLab::TENANT_ONE );
		$this->assertSame( '', Contacts::shared_mapped( XeroLab::TENANT_ONE ) );
	}

	private function latest_lookup_name(): string {
		$last = array_values( array_filter( $this->calls(), static fn( $r ) => 'GET' === $r['method'] ) );
		return (string) end( $last )['where'];
	}

	public function test_forget_deletes_one_row(): void {
		Contacts::resolve_shared( $this->client(), XeroLab::TENANT_ONE );
		Contacts::forget( XeroLab::TENANT_ONE, 'other' );
		$this->assertCount( 1, $this->rows() );
		Contacts::forget( XeroLab::TENANT_ONE, self::LAB_ID );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_missing_table_is_no_answer_with_no_call(): void {
		$this->drop();
		$this->assertSame( array( 'kind' => 'no_answer' ), Contacts::resolve_shared( $this->client(), XeroLab::TENANT_ONE ) );
		$this->assertSame( array(), $this->calls() );
	}

	private function order( string $email = 'a@example.com' ): \WC_Order {
		$order = new \WC_Order();
		$order->set_billing_email( $email );
		$order->set_billing_first_name( 'Ada' );
		$order->set_billing_last_name( 'Lovelace' );
		$order->set_billing_address_1( '1 Main St' );
		$order->set_billing_city( 'Toronto' );
		$order->set_billing_country( 'CA' );
		$order->set_shipping_address_1( '9 Secret Rd' );
		$order->set_billing_phone( '555-0100' );
		$order->save();
		$this->made[] = $order->get_id();
		return $order;
	}

	public function test_customer_creates_once_with_only_the_13_keys_and_maps_the_hash(): void {
		$order = $this->order();
		$res   = Contacts::resolve_customer( $this->client(), XeroLab::TENANT_ONE, $order );
		$this->assertSame( 'ok', $res['kind'] );
		$calls = $this->calls();
		$this->assertSame( array( 'GET', 'POST' ), array_column( $calls, 'method' ) );
		$this->assertMatchesRegularExpression( '/^perfacct-9f8e7d6c-11111111-c-[0-9a-f]{16}-1$/', $calls[1]['idempotency_key'] );
		$body = json_decode( (string) $calls[1]['json'], true );
		$this->assertSame( array( 'Name', 'FirstName', 'LastName', 'EmailAddress', 'Addresses' ), array_keys( $body ) );
		$this->assertSame( 'Ada Lovelace', $body['Name'] );
		$this->assertSame( array( 'AddressType', 'AddressLine1', 'City', 'Country' ), array_keys( $body['Addresses'][0] ) );
		$rows = $this->rows();
		$this->assertSame( Contacts::email_hash( 'a@example.com' ), $rows[0]['email_hash'] );
		$this->assertSame( '1', $rows[0]['created_by_us'] );
		$this->assertSame( $res['contact_id'], Contacts::customer_mapped( XeroLab::TENANT_ONE, $this->order() ) );
	}

	public function test_customer_name_taken_makes_one_more_create_with_the_email(): void {
		XeroLab::queue( 'contact_create', array( 'name-taken' ) );
		$res = Contacts::resolve_customer( $this->client(), XeroLab::TENANT_ONE, $this->order() );
		$this->assertSame( 'ok', $res['kind'] );
		$posts = array_values( array_filter( $this->calls(), static fn( $r ) => 'POST' === $r['method'] ) );
		$this->assertCount( 2, $posts );
		$this->assertStringEndsWith( '-1', $posts[0]['idempotency_key'] );
		$this->assertStringEndsWith( '-2', $posts[1]['idempotency_key'] );
		$this->assertSame( 'Ada Lovelace (a@example.com)', json_decode( (string) $posts[1]['json'], true )['Name'] );
	}

	public function test_a_second_order_from_the_same_email_makes_no_contact_call(): void {
		$first = Contacts::resolve_customer( $this->client(), XeroLab::TENANT_ONE, $this->order() );
		$seen  = count( XeroLab::requests() );
		$again = Contacts::resolve_customer( $this->client(), XeroLab::TENANT_ONE, $this->order( 'A@Example.com' ) );
		$this->assertSame( $first, $again );
		$this->assertCount( $seen, XeroLab::requests() );
	}

	public function test_a_contact_found_by_email_is_mapped_with_no_create(): void {
		$found = 'c0000000-0000-4000-8000-0000000000e1';
		// After the lab's filter (priority 1), which logs the request and answers whatever came before.
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( $found ) {
				if ( ! str_contains( urldecode( (string) $url ), '/api.xro/2.0/Contacts?where=EmailAddress==' ) ) {
					return $pre;
				}
				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'body'     => (string) wp_json_encode( array( 'Contacts' => array( array( 'ContactID' => $found ) ) ) ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			2,
			3
		);
		$res = Contacts::resolve_customer( $this->client(), XeroLab::TENANT_ONE, $this->order() );
		$this->assertSame( $found, $res['contact_id'] );
		$this->assertSame( array( 'GET' ), array_column( $this->calls(), 'method' ) );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( $found, $rows[0]['xero_contact_id'] );
		$this->assertSame( '0', $rows[0]['created_by_us'] );
	}

	public function test_the_name_filter_escapes_backslash_then_quote(): void {
		Settings::update( array( 'shared_contact_name' => 'Web store \\ customers "A"' ) );
		XeroLab::queue( 'contacts', array( 'none' ) );
		Contacts::resolve_shared( $this->client(), XeroLab::TENANT_ONE );
		$this->assertSame( 'Name=="Web store \\\\ customers \\"A\\""', $this->latest_lookup_name() );
	}

	public function test_customer_create_timeout_leaves_no_row(): void {
		XeroLab::queue( 'contact_create', array( 'timeout' ) );
		$this->assertSame( 'no_answer', Contacts::resolve_customer( $this->client(), XeroLab::TENANT_ONE, $this->order() )['kind'] );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_no_billing_email_uses_the_shared_contact_and_counts(): void {
		$res = Contacts::resolve_customer( $this->client(), XeroLab::TENANT_ONE, $this->order( '' ) );
		$this->assertSame( 'ok', $res['kind'] );
		$this->assertSame( 1, Settings::state()['contacts_capped'] );
		$this->assertSame( '', $this->rows()[0]['email_hash'] );
	}

	public function test_the_cap_uses_the_shared_contact_and_counts(): void {
		add_filter( 'perfacct_max_contacts', static fn() => 1 );
		Contacts::resolve_customer( $this->client(), XeroLab::TENANT_ONE, $this->order( 'one@example.com' ) );
		$this->assertArrayNotHasKey( 'contacts_capped', Settings::state() );
		$res = Contacts::resolve_customer( $this->client(), XeroLab::TENANT_ONE, $this->order( 'two@example.com' ) );
		$this->assertSame( 'ok', $res['kind'] );
		$this->assertSame( 1, Settings::state()['contacts_capped'] );
		$this->assertCount( 2, $this->rows() );
		OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
		OAuth::authorize_url( 1 );
		OAuth::callback( array( 'state' => (string) get_transient( 'perfacct_oauth_1' ) ), 1 );
		Settings::update( array( 'confirmed_hash' => Mapping::hash() ) );
		$header = Status::header();
		$this->assertSame( 8, $header['line'] );
		$this->assertStringContainsString( '1 order used the shared contact (contacts list full, or no billing email)', $header['text'] );
	}
}
