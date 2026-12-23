<?php
/**
 * Disconnect and revoke (SPEC F1), against the lab.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Xero;

use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Tests\XeroLab;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\OAuth;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/xero/XeroLab.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests inspect our own table.

/**
 * Covers OAuth::disconnect() and OAuth::revoke().
 */
final class DisconnectTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		// The suite makes CREATE TABLE temporary; SHOW TABLES in install() needs the real table.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::install();
		XeroLab::start();
		Vault::forget();
		delete_option( Settings::STATE );
		delete_option( Settings::CACHE );
		Settings::set_sync_on( true );
		OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
		OAuth::authorize_url( 1 );
		OAuth::callback( array( 'state' => (string) get_transient( 'perfacct_oauth_1' ) ), 1 );
		$this->assertTrue( OAuth::is_connected() );
		Settings::update( array( 'account_sales' => '200' ) );
		$this->add_record( 101 );
		$this->add_record( 102 );
	}

	public function tear_down(): void {
		XeroLab::stop();
		Vault::forget();
		Lifecycle::uninstall();
		parent::tear_down();
	}

	private function add_record( int $doc_id ): void {
		global $wpdb;
		$wpdb->insert(
			Lifecycle::records_table(),
			array(
				'tenant_id'  => XeroLab::TENANT_ONE,
				'doc_type'   => 'order',
				'doc_id'     => $doc_id,
				'order_id'   => $doc_id,
				'doc_number' => (string) $doc_id,
				'doc_date'   => '2026-12-01 10:00:00',
				'wc_total'   => '10.0000',
				'currency'   => 'GBP',
				'reference'  => 'Order ' . $doc_id,
				'status'     => 'created',
				'created_at' => '2026-12-01 10:00:00',
				'updated_at' => '2026-12-01 10:00:00',
			)
		);
	}

	private function records(): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . Lifecycle::records_table() . ' ORDER BY id', ARRAY_A );
	}

	private function revokes(): array {
		return array_values( array_filter( XeroLab::requests(), static fn( $r ) => '/connect/revocation' === $r['path'] ) );
	}

	/**
	 * Disconnect revokes once and forgets the connection whatever Xero answers; the records stay.
	 *
	 * @dataProvider answers
	 * @param string $answer The queued revoke answer.
	 * @param int    $status The status recorded.
	 */
	public function test_disconnect_forgets_the_connection_and_keeps_the_records( string $answer, int $status ): void {
		XeroLab::queue( 'revoke', array( $answer ) );
		$records = $this->records();
		$this->assertCount( 2, $records );

		OAuth::disconnect();

		$revokes = $this->revokes();
		$this->assertCount( 1, $revokes );
		$this->assertSame( 'identity.xero.com', $revokes[0]['host'] );
		$this->assertSame( 'POST', $revokes[0]['method'] );
		$this->assertFalse( get_option( Vault::CREDENTIALS, false ) );
		$this->assertFalse( get_option( Vault::TOKENS, false ) );
		$state = Settings::state();
		$this->assertArrayNotHasKey( 'tenant_id', $state );
		$this->assertArrayNotHasKey( 'tenant_name', $state );
		$this->assertArrayHasKey( XeroLab::TENANT_ONE, $state['orgs_seen'] );
		$this->assertFalse( OAuth::is_connected() );
		$this->assertSame( '0', get_option( Settings::SYNC_ON ) );
		$this->assertSame( '200', Settings::get()['account_sales'] );
		$this->assertSame( $records, $this->records() );

		$last = Events::lines( 1 )[0];
		$this->assertSame( 'disconnect', $last['type'] );
		$this->assertSame( array( 'revoke_status' => $status ), $last['context'] );
	}

	public static function answers(): array {
		return array(
			'200'     => array( 'ok', 200 ),
			'500'     => array( '500', 500 ),
			'timeout' => array( 'timeout', 0 ),
		);
	}

	public function test_revoke_sends_the_refresh_token(): void {
		$seen = array();
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args ) use ( &$seen ) {
				$seen[] = $args;
				return $preempt;
			},
			0,
			2
		);
		$this->assertSame( 200, OAuth::revoke() );
		$this->assertSame( 'lab-refresh-1', $seen[0]['body']['token'] );
		$this->assertSame( 'refresh_token', $seen[0]['body']['token_type_hint'] );
		$this->assertStringStartsWith( 'Basic ', $seen[0]['headers']['Authorization'] );
	}

	public function test_revoke_without_tokens_makes_no_request(): void {
		Vault::delete_tokens();
		$before = count( XeroLab::requests() );
		$this->assertSame( 0, OAuth::revoke() );
		$this->assertCount( $before, XeroLab::requests() );
	}
}
