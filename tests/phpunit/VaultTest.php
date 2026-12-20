<?php
/**
 * Vault tests.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Vault;
use WP_UnitTestCase;

/**
 * Covers Must never 8 storage.
 */
class VaultTest extends WP_UnitTestCase {

	public function tear_down() {
		Events::clear();
		Vault::forget();
		parent::tear_down();
	}

	public function test_round_trip_and_nothing_in_clear() {
		$this->assertNull( Vault::credentials() );
		$this->assertFalse( Vault::has_credentials() );
		Vault::save_credentials( 'id-1', 'secret-xyz' );
		$this->assertSame(
			array(
				'client_id'     => 'id-1',
				'client_secret' => 'secret-xyz',
			),
			Vault::credentials()
		);
		$this->assertTrue( Vault::has_credentials() );
		$stored = get_option( 'perfacct_credentials' );
		$this->assertStringNotContainsString( 'id-1', $stored );
		$this->assertStringNotContainsString( 'secret-xyz', $stored );
	}

	public function test_fresh_nonce_each_save() {
		Vault::save_credentials( 'id-1', 'secret-xyz' );
		$a = get_option( 'perfacct_credentials' );
		Vault::save_credentials( 'id-1', 'secret-xyz' );
		$this->assertNotSame( $a, get_option( 'perfacct_credentials' ) );
	}

	public function test_changed_salt_makes_secrets_unreadable() {
		Settings::set_sync_on( true );
		Vault::save_credentials( 'id-1', 'secret-xyz' );
		Vault::save_tokens(
			array(
				'access_token'  => 'tok-abc',
				'refresh_token' => 'ref',
				'expires_at'    => 1,
				'connection_id' => 'c',
			)
		);
		$filter = static fn() => 'a-new-salt-value';
		add_filter( 'salt', $filter );
		$this->assertFalse( Vault::tokens() );
		remove_filter( 'salt', $filter );
		$this->assertFalse( get_option( 'perfacct_credentials' ) );
		$this->assertFalse( get_option( 'perfacct_tokens' ) );
		$this->assertFalse( Settings::sync_on() );
		$this->assertTrue( Settings::state()['secrets_unreadable'] );
		$log = wp_json_encode( Events::lines() );
		$this->assertStringContainsString( 'could not be decrypted', $log );
		$this->assertStringNotContainsString( 'tok-abc', $log );
		$this->assertStringNotContainsString( 'secret-xyz', $log );
	}

	public function test_only_oauth_and_client_read_secrets() {
		$allowed = array( 'Vault.php', 'Xero/OAuth.php', 'Xero/Client.php' );
		$root    = dirname( __DIR__, 2 ) . '/src';
		$files   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			$rel = substr( $file->getPathname(), strlen( $root ) + 1 );
			if ( '.php' !== substr( $rel, -4 ) || in_array( $rel, $allowed, true ) ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/\b(credentials|tokens)\(/', file_get_contents( $file->getPathname() ), $rel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
	}
}
