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
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Xero\Client;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own tables.

require_once dirname( __DIR__ ) . '/fixtures/xero/XeroLab.php';

/**
 * Covers Contacts::resolve_shared() and the map writes.
 */
final class ContactsTest extends WP_UnitTestCase {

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
		XeroLab::stop();
		Events::clear();
		delete_option( 'perfacct_settings' );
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
}
