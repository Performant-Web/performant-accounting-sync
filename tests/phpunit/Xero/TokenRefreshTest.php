<?php
/**
 * Token refresh under the lock (SPEC F1 Tokens), against the lab.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Xero;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Lock;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Tests\XeroLab;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\OAuth;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/xero/XeroLab.php';

/**
 * Covers OAuth::access_token() and the Client's 401 renewal.
 */
final class TokenRefreshTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		XeroLab::start();
		Vault::forget();
		delete_option( Settings::STATE );
		delete_option( Settings::CACHE );
		delete_option( Settings::OPTION );
		Lock::release( 'token' );
		OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
		OAuth::authorize_url( 1 );
		$result = OAuth::callback( array( 'state' => (string) get_transient( 'perfacct_oauth_1' ) ), 1 );
		$this->assertSame( 'connected', $result['outcome'] );
	}

	public function tear_down(): void {
		Lock::release( 'token' );
		XeroLab::stop();
		Vault::forget();
		parent::tear_down();
	}

	/**
	 * Move the clock so the stored access token expires in $seconds.
	 *
	 * @param int $seconds Seconds left.
	 */
	private function expires_in( int $seconds ): void {
		Clock::set_offset( (int) Vault::tokens()['expires_at'] - time() - $seconds );
	}

	private function refreshes(): int {
		return count( array_filter( XeroLab::requests(), static fn( $r ) => 'refresh_token' === $r['grant_type'] ) );
	}

	public function test_a_token_expiring_in_30_seconds_is_refreshed_once(): void {
		$this->expires_in( 30 );
		$this->assertSame( 'lab-access-2', OAuth::access_token() );
		$this->assertSame( 1, $this->refreshes() );
		$tokens = Vault::tokens();
		$this->assertSame( 'lab-refresh-2', $tokens['refresh_token'] );
		$this->assertSame( Clock::now() + 1800, $tokens['expires_at'] );
		$this->assertFalse( Lock::held( 'token' ) );

		// The second caller uses the first one's token: exactly one refresh call.
		$this->assertSame( 'lab-access-2', OAuth::access_token() );
		$this->assertSame( 1, $this->refreshes() );
	}

	public function test_a_token_expiring_in_120_seconds_makes_no_call(): void {
		$this->expires_in( 120 );
		$before = count( XeroLab::requests() );
		$this->assertSame( 'lab-access-1', OAuth::access_token() );
		$this->assertCount( $before, XeroLab::requests() );
	}

	public function test_a_waiting_process_uses_the_token_another_process_stored(): void {
		$this->expires_in( 30 );
		$this->assertTrue( Lock::acquire( 'token', 60 ) );
		$sleeps            = 0;
		Clock::$fake_sleep = true;
		Clock::$on_sleep   = static function () use ( &$sleeps ) {
			if ( 3 === ++$sleeps ) {
				$tokens                 = Vault::tokens();
				$tokens['access_token'] = 'other-process-access';
				$tokens['expires_at']   = Clock::now() + 1800;
				Vault::save_tokens( $tokens );
			}
		};
		$this->assertSame( 'other-process-access', OAuth::access_token() );
		$this->assertSame( 3, $sleeps );
		$this->assertSame( 0, $this->refreshes() );
	}

	public function test_a_waiting_process_gives_up_after_ten_seconds(): void {
		$this->expires_in( 30 );
		$this->assertTrue( Lock::acquire( 'token', 60 ) );
		$sleeps            = 0;
		Clock::$fake_sleep = true;
		Clock::$on_sleep   = static function () use ( &$sleeps ) {
			++$sleeps;
		};
		$this->assertSame( 'perfacct_token_no_answer', OAuth::access_token()->get_error_code() );
		$this->assertSame( 10, $sleeps );
		$this->assertSame( 0, $this->refreshes() );
	}

	public function test_a_refresh_that_times_out_changes_nothing_and_the_next_call_refreshes(): void {
		$this->expires_in( 30 );
		$before = get_option( Vault::TOKENS );
		XeroLab::queue( 'refresh', array( 'timeout' ) );
		$this->assertSame( 'perfacct_token_no_answer', OAuth::access_token()->get_error_code() );
		$this->assertEmpty( Settings::state()['connection_error'] ?? '' );
		$this->assertSame( $before, get_option( Vault::TOKENS ) );
		$this->assertFalse( Lock::held( 'token' ) );

		$this->assertSame( 'lab-access-2', OAuth::access_token() );
		$this->assertSame( 2, $this->refreshes() );
	}

	/**
	 * 429 and 500 are "no answer" too.
	 *
	 * @dataProvider busy
	 * @param string $answer The queued answer.
	 */
	public function test_busy_answers_are_no_answer( string $answer ): void {
		$this->expires_in( 30 );
		XeroLab::queue( 'refresh', array( $answer ) );
		$this->assertSame( 'perfacct_token_no_answer', OAuth::access_token()->get_error_code() );
		$this->assertEmpty( Settings::state()['connection_error'] ?? '' );
		$this->assertSame( 'lab-refresh-1', Vault::tokens()['refresh_token'] );
	}

	public static function busy(): array {
		return array(
			'429'        => array( '429' ),
			'500'        => array( '500' ),
			'unreadable' => array( 'unreadable' ),
		);
	}

	public function test_a_400_marks_the_connection_broken(): void {
		$this->expires_in( 30 );
		XeroLab::queue( 'refresh', array( '400' ) );
		$this->assertSame( 'perfacct_token_refused', OAuth::access_token()->get_error_code() );
		$this->assertSame( 'Xero refused to renew the connection', Settings::state()['connection_error'] );
		$this->assertFalse( Lock::held( 'token' ) );
	}

	public function test_no_tokens_is_refused_without_a_request(): void {
		Vault::delete_tokens();
		$before = count( XeroLab::requests() );
		$this->assertSame( 'perfacct_token_refused', OAuth::access_token()->get_error_code() );
		$this->assertCount( $before, XeroLab::requests() );
	}

	public function test_a_client_refreshes_once_on_a_401_and_succeeds(): void {
		XeroLab::queue( 'organisation', array( '401' ) );
		$result = OAuth::client()->get( '/api.xro/2.0/Organisation' );
		$this->assertSame( 'ok', $result['kind'] );
		$this->assertSame( 1, $this->refreshes() );
		$this->assertSame( 'lab-access-2', Vault::tokens()['access_token'] );
	}
}
