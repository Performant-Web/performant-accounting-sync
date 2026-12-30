<?php
/**
 * Xero client tests: every cell of the F4 answer table, against the lab.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Xero;

use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Tests\XeroLab;
use Performant\AccountingSync\Xero\Client;
use WP_Error;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/xero/XeroLab.php';

/**
 * Covers Xero\Client.
 */
final class ClientTest extends WP_UnitTestCase {

	private const ACCOUNTS = '/api.xro/2.0/Accounts';

	/**
	 * Values the token callable was asked for.
	 *
	 * @var array<int, bool>
	 */
	private array $asked = array();

	public function set_up(): void {
		parent::set_up();
		XeroLab::start();
		Events::clear();
		Settings::update_state(
			array(
				'connection_error' => null,
				'day_remaining'    => null,
			)
		);
		$this->asked = array();
		// The lab issues lab-access-1 on the first exchange and lab-access-2 on the next.
		$auth = 'Basic ' . base64_encode( XeroLab::CLIENT_ID . ':' . XeroLab::CLIENT_SECRET ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		wp_remote_post(
			'https://identity.xero.com/connect/token',
			array(
				'headers' => array( 'Authorization' => $auth ),
				'body'    => array( 'grant_type' => 'authorization_code' ),
			)
		);
	}

	public function tear_down(): void {
		XeroLab::stop();
		Events::clear();
		parent::tear_down();
	}

	/**
	 * A client whose token callable returns the lab's first token (or the same one on renewal).
	 */
	private function client(): Client {
		return new Client(
			XeroLab::TENANT_ONE,
			function ( bool $renew ) {
				$this->asked[] = $renew;
				return 'lab-access-1';
			}
		);
	}

	private function api_requests(): array {
		return array_values( array_filter( XeroLab::requests(), static fn( $r ) => 'api.xero.com' === $r['host'] ) );
	}

	public function test_get_ok_sends_tenant_and_no_idempotency_key(): void {
		$res = $this->client()->get( '/api.xro/2.0/Organisation' );
		$this->assertSame( 'ok', $res['kind'] );
		$this->assertSame( 'CAD', $res['data']['Organisations'][0]['BaseCurrency'] );
		$reqs = $this->api_requests();
		$this->assertCount( 1, $reqs );
		$this->assertSame( 'GET', $reqs[0]['method'] );
		$this->assertSame( XeroLab::TENANT_ONE, $reqs[0]['tenant'] );
		$this->assertSame( '', $reqs[0]['idempotency_key'] );
	}

	public function test_connections_sends_no_tenant(): void {
		$res = $this->client()->connections();
		$this->assertSame( 'ok', $res['kind'] );
		$this->assertSame( '', $this->api_requests()[0]['tenant'] );
	}

	public function test_post_sends_idempotency_key_and_an_unknown_route_is_no_answer(): void {
		$res = $this->client()->post( '/api.xro/2.0/Items', array( 'Items' => array() ), array( 'unitdp' => 4 ), array( 'idempotency_key' => 'k-1' ) );
		$this->assertSame( 'no_answer', $res['kind'] );
		$this->assertSame( 405, $res['code'] );
		$this->assertCount( 1, XeroLab::take_forbidden() ); // The lab refuses a route it does not know.
		$reqs = $this->api_requests();
		$this->assertSame( 'POST', $reqs[0]['method'] );
		$this->assertSame( 'k-1', $reqs[0]['idempotency_key'] );
	}

	public function test_400_is_invalid_with_the_message(): void {
		XeroLab::queue( 'accounts', array( '400' ) );
		$res = $this->client()->get( self::ACCOUNTS );
		$this->assertSame( 'invalid', $res['kind'] );
		$this->assertSame( array( 'The lab says this is not valid' ), $res['messages'] );
	}

	public function test_401_once_renews_and_repeats(): void {
		XeroLab::queue( 'accounts', array( '401' ) );
		$res = $this->client()->get( self::ACCOUNTS );
		$this->assertSame( 'ok', $res['kind'] );
		$this->assertSame( array( false, true ), $this->asked );
		$this->assertCount( 2, $this->api_requests() );
	}

	public function test_401_twice_is_unauthorized_and_sets_the_state(): void {
		XeroLab::queue( 'accounts', array( '401', '401' ) );
		$res = $this->client()->get( self::ACCOUNTS );
		$this->assertSame( 'unauthorized', $res['kind'] );
		$this->assertNotEmpty( Settings::state()['connection_error'] );
		$this->assertStringNotContainsString( 'lab-access-', (string) wp_json_encode( Events::lines( 50 ) ) );
	}

	public function test_403_is_forbidden_and_sets_the_state(): void {
		XeroLab::queue( 'accounts', array( '403' ) );
		$this->assertSame( 'forbidden', $this->client()->get( self::ACCOUNTS )['kind'] );
		$this->assertNotEmpty( Settings::state()['connection_error'] );
	}

	public function test_429_minute_and_day(): void {
		XeroLab::queue( 'accounts', array( '429', '429-day' ) );
		$minute = $this->client()->get( self::ACCOUNTS );
		$this->assertSame( 'rate_limited', $minute['kind'] );
		$this->assertSame( 30, $minute['retry_after'] );
		$this->assertSame( 'minute', $minute['limit'] );
		$this->assertSame( 'day', $this->client()->get( self::ACCOUNTS )['limit'] );
	}

	public function test_429_without_retry_after_waits_the_fallback(): void {
		$bare_429 = static fn() => array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 429,
				'message' => 'Too Many Requests',
			),
			'cookies'  => array(),
		);
		add_filter( 'pre_http_request', $bare_429, 2 );
		$answer   = $this->client()->get( self::ACCOUNTS );
		remove_filter( 'pre_http_request', $bare_429, 2 );
		$this->assertSame( 'rate_limited', $answer['kind'] );
		$this->assertSame( 60, $answer['retry_after'] );
		$this->assertSame( 60, ( new \ReflectionClassConstant( Client::class, 'RETRY_AFTER_FALLBACK' ) )->getValue() );
	}

	public function test_server_trouble_is_no_answer(): void {
		XeroLab::queue( 'accounts', array( '500', 'timeout', 'unreadable' ) );
		foreach ( array( 500, 0, 200 ) as $code ) {
			$res = $this->client()->get( self::ACCOUNTS );
			$this->assertSame( 'no_answer', $res['kind'] );
			$this->assertSame( $code, $res['code'] );
		}
	}

	public function test_token_no_answer_makes_no_request(): void {
		$before = count( XeroLab::requests() );
		$client = new Client( XeroLab::TENANT_ONE, static fn() => new WP_Error( 'perfacct_token_no_answer', 'x' ) );
		$this->assertSame( 'no_answer', $client->get( self::ACCOUNTS )['kind'] );
		$this->assertCount( $before, XeroLab::requests() );
	}

	public function test_token_refused_is_unauthorized(): void {
		foreach ( array( 'perfacct_token_refused', 'perfacct_secrets_unreadable' ) as $code ) {
			$client = new Client( XeroLab::TENANT_ONE, static fn() => new WP_Error( $code, 'x' ) );
			$this->assertSame( 'unauthorized', $client->get( self::ACCOUNTS )['kind'] );
		}
	}

	public function test_day_remaining_is_stored(): void {
		XeroLab::day_remaining( 50 );
		$this->client()->get( self::ACCOUNTS );
		$this->assertSame( 50, Settings::state()['day_remaining'] );
	}

	public function test_full_urls_are_refused_and_surface_is_small(): void {
		$before = count( XeroLab::requests() );
		$res    = $this->client()->get( 'https://example.com/x' );
		$this->assertSame( 'invalid', $res['kind'] );
		$this->assertSame( 0, $res['code'] );
		$this->assertCount( $before, XeroLab::requests() );

		$methods = array_map( static fn( $m ) => $m->getName(), ( new \ReflectionClass( Client::class ) )->getMethods( \ReflectionMethod::IS_PUBLIC ) );
		sort( $methods );
		$this->assertSame( array( '__construct', 'connections', 'get', 'post' ), $methods );
	}
}
