<?php
/**
 * The Mapping and preview tab, mapping half (SPEC F2).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Admin\Screen;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Jobs\ScanJob;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\OAuth;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/xero/XeroLab.php';

/**
 * Covers Admin\MappingTab through Screen::render().
 */
final class MappingTabTest extends WP_UnitTestCase {

	/**
	 * The administrator's id.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		XeroLab::start();
		Vault::forget();
		delete_option( Settings::STATE );
		delete_option( Settings::CACHE );
		delete_option( Settings::OPTION );
		update_option( 'perfacct_db_version', Lifecycle::DB_VERSION );
		as_unschedule_all_actions( ScanJob::HOOK, null, 'perfacct' );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $this->admin )->add_cap( 'manage_woocommerce' );
		if ( is_multisite() ) {
			grant_super_admin( $this->admin );
		}
		wp_set_current_user( $this->admin );
		$_GET['tab'] = 'mapping';
	}

	public function tear_down(): void {
		XeroLab::stop();
		Vault::forget();
		Clock::reset();
		unset( $_GET['tab'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function connect(): void {
		OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
		XeroLab::set_connections( 'one' );
		OAuth::authorize_url( $this->admin );
		$state = (string) get_transient( 'perfacct_oauth_' . $this->admin );
		OAuth::callback( array( 'state' => $state ), $this->admin );
	}

	private function page(): string {
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	private function fresh_scan( array $sets ): void {
		Settings::update_cache(
			array(
				'tax_sets'   => $sets,
				'scanned_at' => gmdate( 'Y-m-d H:i:s', Clock::now() - 600 ),
			)
		);
	}

	private function entry( array $names, int $orders ): array {
		$rates = array();
		foreach ( $names as $id => $name ) {
			$rates[] = array(
				'id'      => $id,
				'name'    => $name,
				'percent' => '5',
			);
		}
		return array(
			'rates'  => $rates,
			'orders' => $orders,
		);
	}

	public function test_not_connected_shows_only_the_way_to_the_connection_tab(): void {
		$html = $this->page();
		$this->assertStringContainsString( 'Connect your Xero app on the Connection tab first.', $html );
		$this->assertStringContainsString( 'tab=connection', $html );
		$this->assertStringNotContainsString( '<select', $html );
	}

	public function test_it_offers_active_accounts_and_tax_rates_and_lists_the_scanned_sets(): void {
		$this->connect();
		$this->fresh_scan(
			array(
				'4'   => $this->entry( array( 4 => 'HST' ), 3 ),
				'5+6' => $this->entry(
					array(
						5 => 'GST',
						6 => 'PST',
					),
					2
				),
				''    => $this->entry( array(), 1 ),
			)
		);
		$html = $this->page();
		foreach ( array( '200 –', '260 –', '400 –', 'HST on Sales', 'No Tax', 'Exempt Sales', '4: HST 5% (3 orders)', '5+6: GST 5% + PST 5% (2 orders)', 'Lines with no tax: 1 orders', 'Mapping and preview' ) as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
		$this->assertStringNotContainsString( 'value="210"', $html );
		$this->assertStringNotContainsString( 'Old GST', $html );
	}

	public function test_a_saved_value_no_longer_offered_stays_selected_with_a_note(): void {
		$this->connect();
		$this->fresh_scan( array() );
		Settings::update( array( 'account_sales' => '999' ) );
		$html = $this->page();
		$this->assertStringContainsString( '999 – no longer active in Xero', $html );
		$this->assertStringContainsString( 'Choose again: this is no longer active in Xero.', $html );
	}

	public function test_the_empty_state_still_offers_accounts_and_no_tax(): void {
		$this->connect();
		$this->fresh_scan( array() );
		$html = $this->page();
		$this->assertStringContainsString( 'No orders to map yet. Tax sets appear here as orders reach', $html );
		$this->assertStringContainsString( 'name="account_sales"', $html );
		$this->assertStringContainsString( 'name="tax_none"', $html );
	}

	public function test_a_stale_scan_is_started_once_and_a_recent_one_is_not(): void {
		$this->connect();
		Settings::update_cache(
			array(
				'tax_sets'   => array(),
				'scanned_at' => gmdate( 'Y-m-d H:i:s', Clock::now() - 7200 ),
			)
		);
		$html = $this->page();
		$this->assertStringContainsString( 'Scanned 0 of', $html );
		$this->assertSame( 'running', Runner::progress( 'scan' )['status'] );
		$this->assertTrue( Runner::pending( ScanJob::HOOK ) );
		as_unschedule_all_actions( ScanJob::HOOK, null, 'perfacct' );
		Settings::update_state( array( 'jobs' => null ) );
		$this->fresh_scan( array() );
		$this->page();
		$this->assertFalse( Runner::pending( ScanJob::HOOK ) );
	}

	public function test_the_tab_makes_at_most_17_queries_of_ours_with_1000_orders(): void {
		global $wpdb;
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own switch.
		}
		$this->connect();
		$ids = array();
		for ( $i = 0; $i < 1000; $i++ ) {
			$order = new \WC_Order();
			$order->set_status( 'completed' );
			$ids[] = $order->save();
		}
		$this->assertCount( 1000, $ids );
		$this->fresh_scan( array( '4' => $this->entry( array( 4 => 'HST' ), 1000 ) ) );
		wp_cache_flush();
		wp_load_alloptions(); // WordPress loads these before any of our code runs.
		$wpdb->queries = array();
		$this->page();
		$ours = array_filter( (array) $wpdb->queries, static fn( $query ) => str_contains( (string) ( $query[2] ?? '' ), 'Performant\\AccountingSync\\' ) );
		$this->assertLessThanOrEqual( 17, count( $ours ), implode( "\n", array_column( $ours, 0 ) ) );
	}
}
