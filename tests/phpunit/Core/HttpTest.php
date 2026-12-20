<?php
/**
 * Safe HTTP tests.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Core;

use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Core\Http;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers C7.
 */
class HttpTest extends WP_UnitTestCase {

	/**
	 * Args seen by the filter.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $seen = array();

	public function set_up() {
		parent::set_up();
		$this->seen = array();
		Events::clear();
	}

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		Events::clear();
		parent::tear_down();
	}

	private function answer( $answer ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args ) use ( $answer ) {
				$this->seen[] = $args;
				return $answer;
			},
			10,
			2
		);
	}

	public function test_get_is_logged_without_secrets() {
		$reply = array(
			'headers'  => array( 'X-DayLimit-Remaining' => '4000' ),
			'body'     => 'ok',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
		$this->answer( $reply );
		$result = Http::request( 'GET', 'https://api.xero.com/api.xro/2.0/Accounts?where=x', array( 'headers' => array( 'Authorization' => 'Bearer abc123' ) ) );

		$this->assertSame( 200, $result['code'] );
		$this->assertSame( '4000', $result['headers']['x-daylimit-remaining'] );
		$line = Events::lines()[0];
		$this->assertSame( 'api.xero.com', $line['context']['host'] );
		$this->assertSame( '/api.xro/2.0/Accounts', $line['context']['path'] );
		$this->assertSame( 200, $line['context']['status'] );
		$this->assertArrayHasKey( 'ms', $line['context'] );
		$stored = wp_json_encode( get_option( 'perfacct_log' ) );
		$this->assertStringNotContainsString( 'abc123', $stored );
		$this->assertStringNotContainsString( 'where', $stored );
		$this->assertSame( 30, $this->seen[0]['timeout'] );
		$this->assertSame( 0, $this->seen[0]['redirection'] );
		$this->assertSame( 1048576, $this->seen[0]['limit_response_size'] );
	}

	public function test_other_hosts_are_refused_without_a_request() {
		$this->answer( array() );
		$result = Http::request( 'GET', 'https://example.com/' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfacct_host_refused', $result->get_error_code() );
		$this->assertSame( array(), $this->seen );
	}

	public function test_wp_error_logs_status_zero_and_is_returned() {
		$error = new WP_Error( 'boom', 'x' );
		$this->answer( $error );
		$this->assertSame( $error, Http::request( 'POST', 'https://identity.xero.com/connect/token' ) );
		$this->assertSame( 0, Events::lines()[0]['context']['status'] );
	}
}
