<?php
/**
 * Xero\Lists tests, against the lab's one-organisation set.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Xero;

use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Tests\XeroLab;
use Performant\AccountingSync\Xero\Client;
use Performant\AccountingSync\Xero\Lists;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/xero/XeroLab.php';

/**
 * Covers Xero\Lists.
 */
final class ListsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		XeroLab::start();
		Events::clear();
		delete_option( 'perfacct_cache' );
		Settings::update_state( array( 'lists_error' => null ) );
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

	private function client(): Client {
		return new Client( XeroLab::TENANT_ONE, static fn() => 'lab-access-1' );
	}

	private function api_paths(): array {
		$paths = array();
		foreach ( XeroLab::requests() as $r ) {
			if ( 'api.xero.com' === $r['host'] ) {
				$paths[] = $r['path'];
			}
		}
		return $paths;
	}

	public function test_refresh_reads_three_lists_in_order(): void {
		$this->assertTrue( Lists::refresh( $this->client(), XeroLab::TENANT_ONE ) );
		$this->assertSame(
			array( '/api.xro/2.0/Organisation', '/api.xro/2.0/Accounts', '/api.xro/2.0/TaxRates' ),
			$this->api_paths()
		);
		$this->assertSame(
			array(
				'name'          => 'Lab Store Ltd',
				'base_currency' => 'CAD',
				'short_code'    => '',
			),
			Lists::organisation()
		);
		$this->assertSame( array( '200', '260', '400' ), array_column( Lists::accounts(), 'code' ) );
		$this->assertEqualsCanonicalizing( array( 'OUTPUT', 'NONE', 'EXEMPTOUTPUT' ), array_column( Lists::tax_rates(), 'tax_type' ) );
		$this->assertTrue( Lists::has_account( '200' ) );
		$this->assertFalse( Lists::has_account( '210' ) );
		$this->assertTrue( Lists::has_tax_rate( 'NONE' ) );
		$this->assertFalse( Lists::has_tax_rate( 'TAX001' ) );
		$this->assertTrue( Lists::ready( XeroLab::TENANT_ONE ) );
		$this->assertFalse( Lists::ready( XeroLab::TENANT_TWO ) );
		$this->assertFalse( Settings::state()['lists_error'] );
	}

	public function test_failure_keeps_the_previous_lists(): void {
		Lists::refresh( $this->client(), XeroLab::TENANT_ONE );
		$before = count( $this->api_paths() );
		XeroLab::queue( 'accounts', array( '500' ) );
		$this->assertFalse( Lists::refresh( $this->client(), XeroLab::TENANT_ONE ) );
		$this->assertSame( 2, count( $this->api_paths() ) - $before );
		$this->assertTrue( Settings::state()['lists_error'] );
		$this->assertFalse( Lists::ready( XeroLab::TENANT_ONE ) );
		$this->assertSame( array( '200', '260', '400' ), array_column( Lists::accounts(), 'code' ) );
		$this->assertSame( 'lists', Events::lines( 1 )[0]['type'] );
	}

	public function test_tax_sets_are_untouched(): void {
		Settings::update_cache( array( 'tax_sets' => array( 'a' => 1 ) ) );
		Lists::refresh( $this->client(), XeroLab::TENANT_ONE );
		$this->assertSame( array( 'a' => 1 ), Settings::cache()['tax_sets'] );
	}
}
