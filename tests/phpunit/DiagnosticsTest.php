<?php
/**
 * Diagnostics tests: Copy diagnostics and Site Health (SPEC F7, CORE C8, Must never 8).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Status;
use Performant\AccountingSync\Vault;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own table.

/**
 * Covers Status::diagnostics() and Status::site_health().
 */
final class DiagnosticsTest extends WP_UnitTestCase {

	private const TENANT = '22222222-2222-4222-8222-222222222222';

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		Lifecycle::install();
		Vault::forget();
		Events::clear();
		delete_option( Settings::OPTION );
		delete_option( Settings::STATE );
		delete_option( Settings::CACHE );
	}

	public function tear_down(): void {
		$this->drop();
		Vault::forget();
		Events::clear();
		Clock::reset();
		parent::tear_down();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
	}

	private function connect(): void {
		Vault::save_tokens(
			array(
				'access_token'  => 'SECRET-ACCESS-TOKEN',
				'refresh_token' => 'SECRET-REFRESH-TOKEN',
				'expires_at'    => time() + 1800,
			)
		);
		Settings::update_state(
			array(
				'tenant_id'   => self::TENANT,
				'tenant_name' => 'Lab Store Ltd',
				'siteurl'     => get_option( 'siteurl' ),
			)
		);
		Vault::save_credentials( 'SECRET-CLIENT-ID', 'SECRET-CLIENT-SECRET' );
		Settings::update_cache(
			array(
				'lists' => array(
					'accounts'     => array(
						array(
							'code' => '200',
							'name' => 'Sales',
							'type' => 'REVENUE',
						),
					),
					'tax_rates'    => array(
						array(
							'tax_type' => 'NONE',
							'name'     => 'No tax',
						),
					),
					'tenant_id'    => self::TENANT,
					'read_at'      => '2026-12-01 10:00:00',
					'organisation' => array(
						'name'          => 'Lab Store Ltd',
						'base_currency' => 'GBP',
						'short_code'    => '!ABC12',
					),
				),
			)
		);
	}

	private function record( int $id, string $status ): void {
		Ledger::insert(
			array(
				'tenant_id'  => self::TENANT,
				'doc_type'   => 'order',
				'doc_id'     => $id,
				'order_id'   => $id,
				'doc_number' => (string) $id,
				'doc_date'   => '2026-12-01 00:00:00',
				'wc_total'   => '1.00',
				'currency'   => 'GBP',
				'reference'  => 'WC-SECRETREF-' . $id,
				'status'     => $status,
			)
		);
	}

	public function test_connected_block_has_every_line_in_order_and_nothing_secret(): void {
		$this->connect();
		$this->record( 1, 'waiting' );
		$this->record( 2, 'created' );
		$this->record( 3, 'created' );
		$this->record( 4, 'failed' );
		Events::record(
			'http',
			array(
				'host'   => 'api.xero.com',
				'path'   => '/api.xro/2.0/Invoices',
				'status' => 200,
				'query'  => 'where=x',
			)
		);
		Events::record(
			'http',
			array(
				'host'   => 'api.xero.com',
				'path'   => '/api.xro/2.0/Contacts',
				'status' => 429,
			)
		);
		Events::failure( 'sync', 'Xero said: Contact Jane Doe is invalid' );

		Settings::update(
			array(
				'account_sales' => '200',
				'tax_none'      => 'NONE',
			)
		);
		$parts  = wp_parse_url( home_url() );
		$home   = $parts['scheme'] . '://' . $parts['host'];
		$theme  = wp_get_theme()->get( 'Name' ) . ' ' . wp_get_theme()->get( 'Version' );
		$text   = Status::diagnostics();
		$labels = array( 'Plugin version', 'WooCommerce version', 'HPOS', 'WordPress', 'PHP', 'Database', 'Web server', 'Home URL: ' . $home, 'Connected: yes', 'Base currency: GBP', 'Mapping complete', 'Switched on', 'Confirmed', 'Records: waiting: 1, waiting_order: 0', 'Active plugins', 'Theme: ' . $theme, 'Last 20 log lines' );
		$offset = 0;
		foreach ( $labels as $label ) {
			$at = strpos( $text, $label, $offset );
			$this->assertNotFalse( $at, $label );
			$offset = $at;
		}
		$this->assertStringContainsString( 'Mapping complete: yes', $text );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d api\.xero\.com \/api\.xro\/2\.0\/Contacts 429$/m', $text );
		$this->assertStringContainsString( 'created: 2', $text );
		$this->assertStringContainsString( 'failed: 1', $text );
		$this->assertMatchesRegularExpression( '/api\.xero\.com \/api\.xro\/2\.0\/Invoices 200$/m', $text );
		foreach ( array( 'SECRET-CLIENT-ID', 'SECRET-CLIENT-SECRET', 'SECRET-ACCESS-TOKEN', 'SECRET-REFRESH-TOKEN', self::TENANT, 'SECRETREF', 'Lab Store', 'where=x', 'Jane Doe', 'Xero said' ) as $never ) {
			$this->assertStringNotContainsString( $never, $text );
		}
	}

	public function test_mapping_complete_is_no_when_the_mapping_is_incomplete(): void {
		$this->connect();
		$this->assertStringContainsString( 'Mapping complete: no', Status::diagnostics() );
	}

	public function test_not_connected_and_no_table_does_not_error(): void {
		$this->drop();
		$text = Status::diagnostics();
		$this->assertStringContainsString( 'Connected: no', $text );
		$this->assertStringContainsString( 'Records: table missing', $text );
		$this->assertStringContainsString( 'Last 20 log lines: none', $text );
	}

	public function test_site_health_section_has_the_same_fields(): void {
		$this->connect();
		$info = apply_filters( 'debug_information', array() );  // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$this->assertArrayHasKey( 'performant-accounting-sync', $info );
		$fields = $info['performant-accounting-sync']['fields'];
		$this->assertSame( 'yes', $fields['connected']['value'] );
		$this->assertSame( 'GBP', $fields['base_currency']['value'] );
		$this->assertArrayHasKey( 'records', $fields );
		$this->assertStringNotContainsString( 'SECRET', wp_json_encode( $info['performant-accounting-sync'] ) );
		$this->assertStringNotContainsString( 'SECRET', Status::diagnostics() );
	}
}
