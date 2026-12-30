<?php
/**
 * Tests for the Xero lab itself (SPEC §12).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Core\Clock;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/xero/XeroLab.php';

/**
 * XeroLab answers as SPEC §12 and the lab's issue say.
 */
final class XeroLabTest extends WP_UnitTestCase {

	private const API = 'https://api.xero.com';

	public function set_up(): void {
		parent::set_up();
		XeroLab::start();
	}

	public function tear_down(): void {
		XeroLab::stop();
		parent::tear_down();
	}

	/**
	 * Call the token endpoint.
	 *
	 * @param array<string,string> $body   Form fields.
	 * @param string               $secret Client secret.
	 * @return array<string, mixed>
	 */
	private function token( array $body, string $secret = XeroLab::CLIENT_SECRET ): array {
		$auth = 'Basic ' . base64_encode( XeroLab::CLIENT_ID . ':' . $secret ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$res  = wp_remote_post(
			'https://identity.xero.com/connect/token',
			array(
				'headers' => array( 'Authorization' => $auth ),
				'body'    => $body,
			)
		);
		return array(
			'code' => wp_remote_retrieve_response_code( $res ),
			'json' => json_decode( wp_remote_retrieve_body( $res ), true ),
		);
	}

	/**
	 * GET an api.xero.com path.
	 *
	 * @param string $path   Path.
	 * @param string $bearer Access token.
	 * @param bool   $tenant Send the tenant header.
	 * @return array|\WP_Error
	 */
	private function api( string $path, string $bearer = 'lab-access-1', bool $tenant = true ) {
		$headers = array( 'Authorization' => 'Bearer ' . $bearer );
		if ( $tenant ) {
			$headers['xero-tenant-id'] = XeroLab::TENANT_ONE;
		}
		return wp_remote_get( self::API . $path, array( 'headers' => $headers ) );
	}

	private function exchange(): array {
		return $this->token( array( 'grant_type' => 'authorization_code' ) );
	}

	private function refresh( string $refresh_token ): array {
		return $this->token(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh_token,
			)
		);
	}

	public function test_token_exchange_and_refresh(): void {
		$first = $this->exchange();
		$this->assertSame( 200, $first['code'] );
		$this->assertSame( 'lab-access-1', $first['json']['access_token'] );
		$this->assertSame( 'lab-refresh-1', $first['json']['refresh_token'] );

		$second = $this->refresh( 'lab-refresh-1' );
		$this->assertSame( 'lab-access-2', $second['json']['access_token'] );
		$this->assertSame( 'lab-refresh-2', $second['json']['refresh_token'] );

		$again = $this->refresh( 'lab-refresh-1' );
		$this->assertSame( 400, $again['code'] );
		$this->assertSame( 'invalid_grant', $again['json']['error'] );
	}

	public function test_wrong_secret_is_invalid_client(): void {
		$res = $this->token( array( 'grant_type' => 'authorization_code' ), 'nope' );
		$this->assertSame( 400, $res['code'] );
		$this->assertSame( 'invalid_client', $res['json']['error'] );
	}

	public function test_revocation_answers_200_empty(): void {
		$res = wp_remote_post( 'https://identity.xero.com/connect/revocation', array( 'body' => array( 'token' => 'x' ) ) );
		$this->assertSame( 200, wp_remote_retrieve_response_code( $res ) );
		$this->assertSame( '', wp_remote_retrieve_body( $res ) );
	}

	public function test_connections_sets(): void {
		$this->exchange();
		$sets = array(
			'one'  => 1,
			'two'  => 2,
			'none' => 0,
		);
		foreach ( $sets as $set => $count ) {
			XeroLab::set_connections( $set );
			$list = json_decode( wp_remote_retrieve_body( $this->api( '/connections' ) ), true );
			$this->assertCount( $count, $list );
		}
	}

	public function test_organisation_bearer_and_tenant_checks(): void {
		$this->exchange();
		$ok = $this->api( '/api.xro/2.0/Organisation' );
		$this->assertSame( 'CAD', json_decode( wp_remote_retrieve_body( $ok ), true )['Organisations'][0]['BaseCurrency'] );

		$this->assertSame( 403, wp_remote_retrieve_response_code( $this->api( '/api.xro/2.0/Organisation', 'lab-access-1', false ) ) );
		$this->assertSame( 401, wp_remote_retrieve_response_code( $this->api( '/api.xro/2.0/Organisation', 'lab-access-9' ) ) );

		Clock::set_offset( 1801 );
		$this->assertSame( 401, wp_remote_retrieve_response_code( $this->api( '/api.xro/2.0/Organisation' ) ) );
	}

	public function test_queue_and_headers(): void {
		$this->exchange();
		XeroLab::queue( 'accounts', array( '500', 'timeout' ) );
		$this->assertSame( 500, wp_remote_retrieve_response_code( $this->api( '/api.xro/2.0/Accounts' ) ) );
		$this->assertWPError( $this->api( '/api.xro/2.0/Accounts' ) );
		$list = json_decode( wp_remote_retrieve_body( $this->api( '/api.xro/2.0/Accounts' ) ), true );
		$this->assertCount( 5, $list['Accounts'] );

		XeroLab::queue( 'tax_rates', array( '429', '429-day', '400' ) );
		$this->assertSame( '30', wp_remote_retrieve_header( $this->api( '/api.xro/2.0/TaxRates' ), 'retry-after' ) );
		$day = $this->api( '/api.xro/2.0/TaxRates' );
		$this->assertSame( '3600', wp_remote_retrieve_header( $day, 'retry-after' ) );
		$this->assertSame( 'day', wp_remote_retrieve_header( $day, 'x-rate-limit-problem' ) );
		$bad = json_decode( wp_remote_retrieve_body( $this->api( '/api.xro/2.0/TaxRates' ) ), true );
		$this->assertSame( 'A validation exception occurred', $bad['Message'] );

		XeroLab::day_remaining( 50 );
		$this->assertSame( '50', wp_remote_retrieve_header( $this->api( '/api.xro/2.0/TaxRates' ), 'x-daylimit-remaining' ) );
	}

	public function test_other_hosts_refused_and_log_is_clean(): void {
		$this->exchange();
		$this->api( '/api.xro/2.0/Organisation' );
		$res = wp_remote_get( 'https://example.com/' );
		$this->assertWPError( $res );
		$this->assertSame( 'perfacct_lab', $res->get_error_code() );
		$this->assertSame( 405, wp_remote_retrieve_response_code( $this->api( '/api.xro/2.0/Items' ) ) );
		$this->assertCount( 1, XeroLab::take_forbidden() );

		$log = XeroLab::requests();
		$this->assertSame( array( 'POST', 'identity.xero.com', '/connect/token' ), array( $log[0]['method'], $log[0]['host'], $log[0]['path'] ) );
		$this->assertSame( 'authorization_code', $log[0]['grant_type'] );
		$this->assertSame( array( 'GET', 'api.xero.com', '/api.xro/2.0/Organisation' ), array( $log[1]['method'], $log[1]['host'], $log[1]['path'] ) );
		$this->assertSame( XeroLab::TENANT_ONE, $log[1]['tenant'] );
		$this->assertSame( 'example.com', $log[2]['host'] );
		$encoded = (string) wp_json_encode( $log );
		$this->assertStringNotContainsString( 'lab-access-', $encoded );
		$this->assertStringNotContainsString( 'lab-client-secret', $encoded );
	}

	public function test_contact_routes(): void {
		$this->exchange();
		$get = fn( string $where ) => json_decode( wp_remote_retrieve_body( $this->api( '/api.xro/2.0/Contacts?where=' . rawurlencode( $where ) ) ), true )['Contacts'];

		$found = $get( 'Name=="Web store customers"' );
		$this->assertSame( array( 'c0000000-0000-4000-8000-000000000001' ), array_column( $found, 'ContactID' ) );
		$this->assertSame( array(), $get( 'Name=="Nobody"' ) );

		XeroLab::queue( 'contacts', array( 'none', 'two' ) );
		$this->assertSame( array(), $get( 'Name=="Web store customers"' ) );
		$this->assertCount( 2, $get( 'Name=="Web store customers"' ) );

		$create = fn( string $name, string $key ) => wp_remote_post(
			self::API . '/api.xro/2.0/Contacts',
			array(
				'headers' => array(
					'Authorization'   => 'Bearer lab-access-1',
					'xero-tenant-id'  => XeroLab::TENANT_ONE,
					'Idempotency-Key' => $key,
				),
				'body'    => wp_json_encode( array( 'Name' => $name ) ),
			)
		);
		$first  = json_decode( wp_remote_retrieve_body( $create( 'Shop sales', 'k1' ) ), true );
		$second = json_decode( wp_remote_retrieve_body( $create( 'Shop sales', 'k1' ) ), true );
		$this->assertSame( $first, $second );
		$this->assertCount( 1, $get( 'Name=="Shop sales"' ) );

		XeroLab::queue( 'contact_create', array( 'name-taken' ) );
		$taken = $create( 'Shop sales', 'k2' );
		$this->assertSame( 400, wp_remote_retrieve_response_code( $taken ) );
		$this->assertStringContainsString( 'The contact name Shop sales is already assigned', wp_remote_retrieve_body( $taken ) );
	}

	public function test_forbidden_calls_are_refused_and_listed(): void {
		$headers = array( 'Authorization' => 'Bearer x' );
		$calls   = array(
			array( 'PUT', '/api.xro/2.0/Invoices', '' ),
			array( 'DELETE', '/connections/x', '' ),
			array( 'POST', '/api.xro/2.0/Invoices/abc', '{"Invoices":[{}]}' ),
			array( 'POST', '/api.xro/2.0/Invoices', '{"Invoices":[{"InvoiceID":"abc"}]}' ),
			array( 'PUT', '/api.xro/2.0/Payments', '' ),
			array( 'GET', '/api.xro/2.0/BankTransactions', '' ),
		);
		foreach ( $calls as $call ) {
			$response = wp_safe_remote_request(
				self::API . $call[1],
				array(
					'method'  => $call[0],
					'headers' => $headers,
					'body'    => $call[2],
				)
			);
			$this->assertSame( 405, wp_remote_retrieve_response_code( $response ), "{$call[0]} {$call[1]}" );
			$this->assertSame( "Xero lab: forbidden call {$call[0]} {$call[1]}", json_decode( wp_remote_retrieve_body( $response ), true )['Message'] );
		}
		$taken = XeroLab::take_forbidden();
		$this->assertSame(
			array_map( static fn( $c ) => $c[0] . ' ' . $c[1], $calls ),
			array_map( static fn( $c ) => $c['method'] . ' ' . $c['path'], $taken )
		);
		$this->assertStringContainsString( __FUNCTION__, $taken[0]['test'] );
		$this->assertSame( array(), XeroLab::take_forbidden() );
	}

	public function test_normal_calls_are_not_forbidden(): void {
		$headers = array( 'Authorization' => 'Bearer x' );
		foreach ( array( 'Invoices', 'CreditNotes', 'Contacts' ) as $collection ) {
			$post = array(
				'headers' => $headers,
				'body'    => '{"' . $collection . '":[{"Reference":"a"}]}',
			);
			wp_safe_remote_post( self::API . "/api.xro/2.0/{$collection}", $post );
			wp_safe_remote_get( self::API . "/api.xro/2.0/{$collection}", array( 'headers' => $headers ) );
		}
		wp_safe_remote_get( self::API . '/api.xro/2.0/Invoices?IDs=a,b', array( 'headers' => $headers ) );
		wp_safe_remote_get( self::API . '/api.xro/2.0/CreditNotes/abc-123', array( 'headers' => $headers ) );
		wp_safe_remote_post( 'https://identity.xero.com/connect/revocation', array( 'body' => array( 'token' => 'x' ) ) );
		$this->assertSame( array(), XeroLab::take_forbidden() );
	}
}
