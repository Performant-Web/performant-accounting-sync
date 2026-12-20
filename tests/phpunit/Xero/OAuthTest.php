<?php
/**
 * Xero\OAuth tests, against the lab.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Xero;

use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Tests\XeroLab;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\OAuth;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/xero/XeroLab.php';

/**
 * Covers the connect half of Xero\OAuth.
 */
final class OAuthTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		XeroLab::start();
		Vault::forget();
		delete_option( Settings::STATE );
		delete_option( Settings::CACHE );
		delete_option( Settings::OPTION );
		OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
	}

	public function tear_down(): void {
		XeroLab::stop();
		Vault::forget();
		parent::tear_down();
	}

	private function begin( int $user = 1 ): string {
		$url = OAuth::authorize_url( $user );
		$this->assertIsString( $url );
		return (string) get_transient( 'perfacct_oauth_' . $user );
	}

	private function paths( string $host ): array {
		$paths = array();
		foreach ( XeroLab::requests() as $r ) {
			if ( $host === $r['host'] ) {
				$paths[] = $r['path'];
			}
		}
		return $paths;
	}

	public function test_authorize_url_needs_credentials(): void {
		Vault::forget();
		$this->assertSame( 'perfacct_no_credentials', OAuth::authorize_url( 1 )->get_error_code() );
	}

	public function test_authorize_url_carries_state_and_makes_no_request(): void {
		$url   = OAuth::authorize_url( 1 );
		$state = get_transient( 'perfacct_oauth_1' );
		$this->assertStringStartsWith( 'https://login.xero.com/', $url );
		$this->assertSame( 32, strlen( $state ) );
		$this->assertStringContainsString( 'state=' . $state, $url );
		$this->assertStringContainsString( 'client_id=' . XeroLab::CLIENT_ID, $url );
		$this->assertStringContainsString( 'redirect_uri=' . rawurlencode( OAuth::redirect_uri() ), $url );
		$this->assertStringContainsString( 'scope=' . rawurlencode( OAuth::SCOPES ), $url );
		$this->assertSame( array(), XeroLab::requests() );
	}

	public function test_connects_with_one_organisation(): void {
		$state  = $this->begin();
		$result = OAuth::callback( array( 'state' => $state ), 1 );
		$this->assertSame( 'connected', $result['outcome'] );
		$this->assertSame(
			array( '/connect/token', '/connections', '/api.xro/2.0/Organisation', '/api.xro/2.0/Accounts', '/api.xro/2.0/TaxRates' ),
			array_column( XeroLab::requests(), 'path' )
		);
		$s = Settings::state();
		$this->assertSame( XeroLab::TENANT_ONE, $s['tenant_id'] );
		$this->assertSame( 'Lab Store Ltd', $s['tenant_name'] );
		$this->assertSame( get_option( 'siteurl' ), $s['siteurl'] );
		$this->assertStringNotContainsString( 'lab-access-', (string) get_option( Vault::TOKENS ) );
		$this->assertTrue( OAuth::is_connected() );
		$this->assertSame( 'Lab Store Ltd', OAuth::tenant()['name'] );
	}

	public function test_state_is_single_use(): void {
		$state = $this->begin();
		OAuth::callback( array( 'state' => $state ), 1 );
		$count = count( XeroLab::requests() );
		$again = OAuth::callback( array( 'state' => $state ), 1 );
		$this->assertSame( 'error', $again['outcome'] );
		$this->assertStringContainsString( 'expired', $again['message'] );
		$this->assertCount( $count, XeroLab::requests() );
	}

	public function test_state_of_another_user_is_refused(): void {
		$state  = $this->begin( 1 );
		$result = OAuth::callback( array( 'state' => $state ), 2 );
		$this->assertSame( 'error', $result['outcome'] );
		$this->assertStringContainsString( 'expired', $result['message'] );
		$this->assertSame( array(), XeroLab::requests() );
	}

	public function test_two_organisations_ask_for_a_choice(): void {
		XeroLab::set_connections( 'two' );
		$result = OAuth::callback( array( 'state' => $this->begin() ), 1 );
		$this->assertSame( 'choose', $result['outcome'] );
		$this->assertSame( array( '/connections' ), $this->paths( 'api.xero.com' ) );
		$this->assertSame( 'perfacct_invalid', OAuth::choose_organisation( 'not-in-list', 1 )->get_error_code() );
		$this->assertTrue( OAuth::choose_organisation( XeroLab::TENANT_TWO, 1 ) );
		$this->assertCount( 4, $this->paths( 'api.xero.com' ) );
		$this->assertSame( 'Second Lab Co', Settings::state()['tenant_name'] );
	}

	/**
	 * Every failed token call says what happened and stores nothing.
	 *
	 * @dataProvider failures
	 * @param string $answer The queued answer.
	 * @param string $text   Part of the message.
	 */
	public function test_token_failures( string $answer, string $text ): void {
		XeroLab::queue( 'token', array( $answer ) );
		$result = OAuth::callback( array( 'state' => $this->begin() ), 1 );
		$this->assertSame( 'error', $result['outcome'] );
		$this->assertStringContainsString( $text, $result['message'] );
		$this->assertFalse( Vault::has_tokens() );
	}

	public static function failures(): array {
		return array(
			array( '400', 'refused the client id or secret' ),
			array( 'timeout', "Xero didn't answer. Try again in a minute." ),
			array( '500', "Xero didn't answer. Try again in a minute." ),
			array( '429', "Xero didn't answer. Try again in a minute." ),
		);
	}

	public function test_access_denied_makes_no_token_request(): void {
		$result = OAuth::callback(
			array(
				'state' => $this->begin(),
				'error' => 'access_denied',
			),
			1
		);
		$this->assertStringContainsString( 'not granted', $result['message'] );
		$this->assertSame( array(), XeroLab::requests() );
	}

	public function test_no_organisation_stores_no_tokens(): void {
		XeroLab::set_connections( 'none' );
		$result = OAuth::callback( array( 'state' => $this->begin() ), 1 );
		$this->assertStringContainsString( 'no organisation connected', $result['message'] );
		$this->assertFalse( Vault::has_tokens() );
	}

	public function test_connections_failure_deletes_tokens(): void {
		XeroLab::queue( 'connections', array( '500' ) );
		$result = OAuth::callback( array( 'state' => $this->begin() ), 1 );
		$this->assertSame( 'error', $result['outcome'] );
		$this->assertFalse( Vault::has_tokens() );
	}

	public function test_another_organisation_clears_the_mapping(): void {
		Settings::update(
			array(
				'mapping_tenant' => XeroLab::TENANT_TWO,
				'account_sales'  => '200',
				'confirmed_hash' => 'abc',
				'tax_map'        => array( 'standard' => 'OUTPUT' ),
			)
		);
		OAuth::callback( array( 'state' => $this->begin() ), 1 );
		$settings = Settings::get();
		$this->assertSame( '', $settings['account_sales'] );
		$this->assertSame( '', $settings['confirmed_hash'] );
		$this->assertSame( array(), $settings['tax_map'] );
	}

	public function test_stale_choice_deletes_tokens(): void {
		Vault::save_tokens(
			array(
				'access_token'  => 'a',
				'refresh_token' => 'r',
				'expires_at'    => 1,
				'connection_id' => '',
			)
		);
		OAuth::expire_stale_choice( 1 );
		$this->assertFalse( Vault::has_tokens() );
	}
}
