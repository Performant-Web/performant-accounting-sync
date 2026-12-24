<?php
/**
 * Xero\Lookup tests: the trusted-match rule, against the lab.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Xero;

use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Tests\XeroLab;
use Performant\AccountingSync\Xero\Client;
use Performant\AccountingSync\Xero\Lookup;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own tables.

require_once dirname( __DIR__, 2 ) . '/fixtures/xero/XeroLab.php';

/**
 * Covers Xero\Lookup.
 */
final class LookupTest extends WP_UnitTestCase {

	private const THIS = 'WC-1001 [9f8e7d6c-o1001]';

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		Lifecycle::install();
		// DDL commits the test transaction: start a new one so parent::tear_down() rolls the test's rows back.
		$GLOBALS['wpdb']->query( 'START TRANSACTION' );
		update_option( 'perfacct_site_key', '9f8e7d6c' );
		XeroLab::start();
		wp_remote_post(
			'https://identity.xero.com/connect/token',
			array(
				'headers' => array( 'Authorization' => 'Basic ' . base64_encode( XeroLab::CLIENT_ID . ':' . XeroLab::CLIENT_SECRET ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'body'    => array( 'grant_type' => 'authorization_code' ),
			)
		);
	}

	public function tear_down(): void {
		XeroLab::stop();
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
	 * The ledger row of order 1001, as the lookup receives it.
	 *
	 * @return array<string, mixed>
	 */
	private function record(): array {
		return array(
			'id'        => 1,
			'tenant_id' => XeroLab::TENANT_ONE,
			'doc_type'  => 'order',
			'doc_id'    => 1001,
			'reference' => self::THIS,
		);
	}

	private function record_order( int $id ): void {
		Ledger::insert(
			array(
				'tenant_id'  => XeroLab::TENANT_ONE,
				'doc_type'   => 'order',
				'doc_id'     => $id,
				'order_id'   => $id,
				'doc_number' => (string) $id,
				'doc_date'   => '2026-01-01 00:00:00',
				'wc_total'   => '10.0000',
				'currency'   => 'CAD',
				'reference'  => 'WC-' . $id . ' [9f8e7d6c-o' . $id . ']',
				'status'     => 'created',
				'reason'     => null,
			)
		);
	}

	public function test_one_entry_with_this_documents_suffix_is_a_match(): void {
		XeroLab::seed_invoice( self::THIS, '51.98', 'AUTHORISED' );
		$answer = Lookup::by_label( $this->client(), $this->record() );
		$this->assertSame( 'match', $answer['kind'] );
		$this->assertSame( 1, $answer['count'] );
	}

	public function test_another_recorded_orders_suffix_is_ignored(): void {
		$this->record_order( 777 );
		XeroLab::seed_invoice( 'WC-1001 [9f8e7d6c-o777]', '51.98', 'AUTHORISED' );
		$this->assertSame( 'none', Lookup::by_label( $this->client(), $this->record() )['kind'] );
	}

	public function test_an_unrecorded_orders_suffix_is_untrusted(): void {
		XeroLab::seed_invoice( 'WC-1001 [9f8e7d6c-o555]', '51.98', 'AUTHORISED' );
		$this->assertSame( 'untrusted', Lookup::by_label( $this->client(), $this->record() )['kind'] );
	}

	public function test_another_refunds_suffix_is_ignored(): void {
		XeroLab::seed_invoice( 'WC-1001 [9f8e7d6c-r42]', '51.98', 'AUTHORISED' );
		$this->assertSame( 'none', Lookup::by_label( $this->client(), $this->record() )['kind'] );
	}

	public function test_two_entries_with_this_suffix_are_several(): void {
		XeroLab::seed_invoice( self::THIS, '51.98', 'AUTHORISED' );
		XeroLab::seed_invoice( self::THIS, '51.98', 'DRAFT' );
		$this->assertSame( 'several', Lookup::exact( $this->client(), $this->record() )['kind'] );
	}

	public function test_deleted_and_voided_entries_are_dropped(): void {
		XeroLab::seed_invoice( self::THIS, '51.98', 'DELETED' );
		XeroLab::seed_invoice( self::THIS, '51.98', 'VOIDED' );
		$this->assertSame( 'none', Lookup::exact( $this->client(), $this->record() )['kind'] );
		XeroLab::seed_invoice( self::THIS, '51.98', 'AUTHORISED' );
		$this->assertSame( 'match', Lookup::exact( $this->client(), $this->record() )['kind'] );
	}

	/**
	 * The ledger row of refund 1234 of order 1001.
	 *
	 * @return array<string, mixed>
	 */
	private function refund_record(): array {
		return array(
			'id'        => 2,
			'tenant_id' => XeroLab::TENANT_ONE,
			'doc_type'  => 'refund',
			'doc_id'    => 1234,
			'reference' => 'WC-1001 R [9f8e7d6c-r1234]',
		);
	}

	public function test_a_refund_reads_credit_notes_and_trusts_its_own_suffix(): void {
		XeroLab::seed_invoice( 'WC-1001 R [9f8e7d6c-r1234]', '13.56', 'AUTHORISED', true );
		XeroLab::seed_invoice( 'WC-1001 R [9f8e7d6c-r1234]', '13.56', 'AUTHORISED' );
		$answer = Lookup::exact( $this->client(), $this->refund_record() );
		$this->assertSame( 'match', $answer['kind'] );
		$this->assertSame( 'a0000000-0000-4000-8000-000000000001', $answer['entry']['id'] );
		$this->assertSame( 'CN-1', $answer['entry']['number'] );
		$paths = array_unique( array_column( XeroLab::requests(), 'path' ) );
		$this->assertContains( '/api.xro/2.0/CreditNotes', $paths );
		$this->assertNotContains( '/api.xro/2.0/Invoices', $paths );
	}

	public function test_deleted_and_voided_credit_notes_are_dropped_and_another_refund_is_ignored(): void {
		XeroLab::seed_invoice( 'WC-1001 R [9f8e7d6c-r1234]', '13.56', 'DELETED', true );
		XeroLab::seed_invoice( 'WC-1001 R [9f8e7d6c-r1234]', '13.56', 'VOIDED', true );
		XeroLab::seed_invoice( 'WC-1001 R [9f8e7d6c-r99]', '13.56', 'AUTHORISED', true );
		$this->assertSame( 'none', Lookup::exact( $this->client(), $this->refund_record() )['kind'] );
		$this->assertSame( 'none', Lookup::by_label( $this->client(), $this->refund_record() )['kind'] );
	}
}
