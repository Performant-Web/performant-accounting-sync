<?php
/**
 * Admin\Screen tests: the Connection tab and GET /status (SPEC F1, F5, §10).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Admin\Screen;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\OAuth;
use WP_REST_Request;
use WP_UnitTestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/xero/XeroLab.php';

/**
 * Covers Admin\Screen and Rest::status().
 */
final class ScreenTest extends WP_UnitTestCase {

	/**
	 * The administrator's id.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up(): void {
		parent::set_up();
		XeroLab::start();
		Vault::forget();
		delete_option( Settings::STATE );
		delete_option( Settings::CACHE );
		// The test suite's temporary tables can't be verified; Lifecycle's own tests cover line 1.
		update_option( 'perfacct_db_version', Lifecycle::DB_VERSION );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $this->admin )->add_cap( 'manage_woocommerce' );
		if ( is_multisite() ) {
			grant_super_admin( $this->admin );
		}
		wp_set_current_user( $this->admin );
		$_GET['tab'] = 'connection';
	}

	public function tear_down(): void {
		XeroLab::stop();
		Vault::forget();
		unset( $_GET['perfacct_oauth'], $_GET['state'], $_GET['code'], $_GET['tab'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The page's HTML after a visit.
	 */
	private function page(): string {
		Screen::prepare();
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	/**
	 * Save the lab's credentials and connect through the callback, as the browser would.
	 */
	private function connect(): void {
		OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
		XeroLab::set_connections( 'one' );
		OAuth::authorize_url( $this->admin );
		$_GET['perfacct_oauth'] = 'callback';
		$_GET['state']          = (string) get_transient( 'perfacct_oauth_' . $this->admin );
		$_GET['code']           = 'lab-code';
		$this->assertStringEndsWith( 'admin.php?page=performant-accounting&tab=connection', (string) Screen::prepare() );
		unset( $_GET['perfacct_oauth'], $_GET['state'], $_GET['code'] );
	}

	public function test_fresh_install_shows_the_redirect_uri_and_sends_nothing(): void {
		$html = $this->page();
		$this->assertStringContainsString( esc_html( admin_url( 'admin.php?page=performant-accounting&perfacct_oauth=callback' ) ), $html );
		$this->assertStringContainsString( 'Not connected. Connect your Xero app to start.', $html );
		$this->assertSame( array(), XeroLab::requests() );
	}

	public function test_saved_credentials_show_saved_and_neither_the_secret_nor_the_id(): void {
		OAuth::save_credentials( 'abcdef-client-id-9876', XeroLab::CLIENT_SECRET );
		$html = $this->page();
		$this->assertStringContainsString( 'Saved', $html );
		$this->assertStringContainsString( '9876', $html );
		$this->assertStringNotContainsString( 'abcdef-client-id-9876', $html );
		$this->assertStringNotContainsString( XeroLab::CLIENT_SECRET, $html );
		$this->assertStringContainsString( 'Connect to Xero', $html );
	}

	public function test_callback_connects_and_shows_the_message_once(): void {
		$this->connect();
		$html = $this->page();
		$this->assertStringContainsString( 'data-perfacct-notice', $html );
		$this->assertStringContainsString( 'Connected to Lab Store Ltd. Base currency: CAD.', $html );
		$this->assertStringContainsString( 'Connected to Lab Store Ltd. Syncing is off: map, preview and switch it on.', $html );
		$this->assertStringNotContainsString( 'Connect to Xero', $html );
		$this->assertStringNotContainsString( 'data-perfacct-notice', $this->page() );
	}

	public function test_status_holds_no_secret_token_or_ids(): void {
		$this->connect();
		$response = rest_do_request( new WP_REST_Request( 'GET', '/performant-accounting/v1/status' ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['connected'] );
		$this->assertSame( 'CAD', $data['organisation']['base_currency'] );
		$this->assertSame( 10, $data['header']['line'] );
		$body = (string) wp_json_encode( $data );
		foreach ( array( 'lab-access-', 'lab-refresh-', XeroLab::CLIENT_SECRET, XeroLab::CLIENT_ID, XeroLab::TENANT_ONE ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $body );
		}
	}

	public function test_the_tab_makes_at_most_10_queries_of_ours(): void {
		global $wpdb;
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own switch.
		}
		$this->connect();
		$this->page(); // The callback's one-time message is shown and gone.
		wp_cache_flush();
		$wpdb->queries = array();
		$this->page();
		$ours = array_filter( (array) $wpdb->queries, static fn( $query ) => str_contains( (string) ( $query[2] ?? '' ), 'Performant\\AccountingSync\\' ) );
		$this->assertLessThanOrEqual( 10, count( $ours ), implode( "\n", array_column( $ours, 0 ) ) );
		$this->assertNotEmpty( $wpdb->queries, 'SAVEQUERIES records queries' );
	}
}
