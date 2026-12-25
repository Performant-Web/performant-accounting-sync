<?php
/**
 * Lifecycle on a network (SPEC §11, §14).
 *
 * @group ms-required
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Admin\Screen;
use Performant\AccountingSync\Cli;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Jobs\SyncJob;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\OAuth;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/xero/XeroLab.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests inspect our own tables.

/**
 * Covers the multisite hooks and uninstall_all().
 *
 * @group ms-required
 */
class LifecycleMultisiteTest extends WP_UnitTestCase {

	/**
	 * Sites created once for the 101-site uninstall.
	 *
	 * @var int[]
	 */
	private static $many = array();

	/**
	 * Paths of the requests seen.
	 *
	 * @var string[]
	 */
	private $watched = array();

	public static function wpSetUpBeforeClass( $factory ) {
		if ( is_multisite() ) {
			self::$many = $factory->blog->create_many( 101 );
		}
	}

	public static function wpTearDownAfterClass() {
		foreach ( self::$many as $id ) {
			wpmu_delete_blog( (int) $id, true );
		}
		self::$many = array();
	}

	public function set_up() {
		parent::set_up();
		// The suite makes CREATE TABLE temporary; these tests need the real tables.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	private function exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	public function test_a_new_site_gets_its_tables_and_deleting_it_drops_them() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$id = self::factory()->blog->create();
		switch_to_blog( $id );
		$records  = Lifecycle::records_table();
		$contacts = Lifecycle::contacts_table();
		restore_current_blog();
		$this->assertTrue( $this->exists( $records ) );
		$this->assertTrue( $this->exists( $contacts ) );

		wp_delete_site( $id );
		$this->assertFalse( $this->exists( $records ) );
		$this->assertFalse( $this->exists( $contacts ) );
	}

	public function test_uninstall_all_removes_every_sites_tables() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$ids    = array( self::factory()->blog->create(), self::factory()->blog->create() );
		$tables = array();
		foreach ( $ids as $id ) {
			switch_to_blog( $id );
			$tables[] = Lifecycle::records_table();
			restore_current_blog();
		}
		Lifecycle::uninstall_all();
		foreach ( $tables as $table ) {
			$this->assertFalse( $this->exists( $table ) );
		}
	}

	/**
	 * Run a callback on a site.
	 *
	 * @param int      $id Site id.
	 * @param callable $callback Callback.
	 * @return mixed
	 */
	private function on( int $id, callable $callback ) {
		switch_to_blog( $id );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	private function connect_here(): void {
		OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
		OAuth::authorize_url( 1 );
		OAuth::callback( array( 'state' => (string) get_transient( 'perfacct_oauth_1' ) ), 1 );
	}

	private function log_line(): array {
		return array(
			'ts'      => time(),
			'time'    => gmdate( 'Y-m-d H:i:s' ),
			'type'    => 'kept',
			'level'   => 'info',
			'message' => '',
			'context' => array(),
		);
	}

	private function revokes(): int {
		return count( array_filter( $this->watched, static fn( $path ) => '/connect/revocation' === $path ) );
	}

	/**
	 * Note a request's path; let the lab answer it.
	 *
	 * @param mixed  $preempt Earlier answer.
	 * @param array  $args    Request arguments.
	 * @param string $url     Request URL.
	 * @return mixed
	 */
	public function watch( $preempt, $args, $url ) {
		unset( $args );
		$this->watched[] = (string) wp_parse_url( $url, PHP_URL_PATH );
		return $preempt;
	}

	private function schedule_sync_here(): void {
		wp_schedule_single_event( time() + 600, 'perfacct_sync' );
	}

	private function pending_here(): bool {
		return false !== wp_next_scheduled( 'perfacct_sync' );
	}

	private function our_leftovers_here(): array {
		global $wpdb;
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfacct' ) . '%' ) );
		$names  = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%perfacct%'" );
		return array_merge( $tables, array_values( array_filter( $names, static fn( $n ) => false === strpos( $n, 'cron' ) ) ) );
	}

	public function test_sites_are_separate_and_a_run_on_one_sends_only_its_records() {
		if ( ! is_multisite() || ! class_exists( 'WC_Order' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'Multisite with WooCommerce only.' );
		}
		$a = get_current_blog_id();
		$b = self::factory()->blog->create();
		Lifecycle::activate_site(); // An earlier test may have uninstalled this site.
		$GLOBALS['wpdb']->query( 'START TRANSACTION' ); // DDL committed the test's transaction.
		XeroLab::start();
		$this->connect_here();
		Settings::update(
			array(
				'trigger_status'   => 'completed',
				'account_sales'    => '200',
				'account_shipping' => '260',
				'account_fees'     => '400',
				'tax_none'         => 'NONE',
			)
		);
		Settings::update( array( 'confirmed_hash' => Mapping::hash() ) );
		Settings::set_sync_on( true );
		Settings::update( array( 'tax_map' => array( '4' => 'OUTPUT' ) ) );
		Settings::update( array( 'confirmed_hash' => Mapping::hash() ) );
		Clock::$fake_sleep = true;
		$line              = new \WC_Order_Item_Product();
		$line->set_name( 'Blue Mug' );
		$line->set_quantity( 3 );
		$line->set_subtotal( '36' );
		$line->set_total( '36' );
		$line->set_taxes(
			array(
				'total'    => array( 4 => '4.68' ),
				'subtotal' => array( 4 => '4.68' ),
			)
		);
		$line->set_total_tax( '4.68' );
		$order = new \WC_Order();
		$order->set_currency( 'CAD' );
		$order->add_item( $line );
		$order->set_cart_tax( '4.68' );
		$order->set_total( '40.68' );
		$order->set_status( 'completed' );
		$order->save();
		remove_all_actions( 'woocommerce_order_status_changed' );
		Ledger::insert(
			array(
				'tenant_id'  => XeroLab::TENANT_ONE,
				'doc_type'   => 'order',
				'doc_id'     => $order->get_id(),
				'order_id'   => $order->get_id(),
				'doc_number' => (string) $order->get_order_number(),
				'doc_date'   => '2026-01-01 00:00:00',
				'wc_total'   => '40.6800',
				'currency'   => 'CAD',
				'reference'  => Ledger::reference( $order ),
				'status'     => 'waiting',
				'reason'     => null,
			)
		);

		$b_state = $this->on(
			$b,
			static fn() => array(
				OAuth::is_connected(),
				(int) get_option( 'perfacct_sync_on' ),
				(int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::records_table() ),
				false === get_option( Vault::TOKENS, false ),
			)
		);
		$this->assertSame( array( false, 0, 0, true ), $b_state );

		SyncJob::batch( 20 );
		$creates = array_filter( XeroLab::requests(), static fn( $r ) => 'POST' === $r['method'] && '/api.xro/2.0/Invoices' === $r['path'] );
		$this->assertCount( 1, $creates, wp_json_encode( XeroLab::requests() ) );
		$this->assertSame( 0, $this->on( $b, static fn() => (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::records_table() ) ) );

		$key_a = get_option( 'perfacct_site_key' );
		$key_b = $this->on( $b, static fn() => get_option( 'perfacct_site_key' ) );
		$this->assertSame( substr( hash( 'sha256', (string) get_option( 'siteurl' ) ), 0, 8 ), $key_a );
		$this->assertNotSame( $key_a, $key_b );
		$this->assertSame( $a, get_current_blog_id() );
		XeroLab::stop();
		Clock::reset();
	}

	private function make_older_site(): int {
		$id = self::factory()->blog->create();
		$this->on(
			$id,
			static function () {
				global $wpdb;
				$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
				$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
				delete_option( 'perfacct_db_version' );
			}
		);
		return $id;
	}

	public function test_an_older_site_gets_its_tables_from_our_screen_but_not_from_the_front_end() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$id = $this->make_older_site();
		switch_to_blog( $id );
		$this->go_to( home_url() );
		$this->assertFalse( $this->exists( Lifecycle::records_table() ) );
		$this->assertFalse( get_option( 'perfacct_db_version', false ) );

		Screen::prepare();
		$this->assertTrue( $this->exists( Lifecycle::records_table() ) );
		$this->assertTrue( $this->exists( Lifecycle::contacts_table() ) );
		$this->assertSame( 1, (int) get_option( 'perfacct_db_version' ) );
		restore_current_blog();
	}

	public function test_a_cli_command_on_an_older_site_creates_the_tables_or_exits_1_with_the_error() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$id = $this->make_older_site();
		switch_to_blog( $id );
		$filter = static fn( $sql ) => 0 === stripos( ltrim( $sql ), 'CREATE TABLE' ) ? '' : $sql;
		add_filter( 'query', $filter );
		$result = Cli::status_result();
		remove_filter( 'query', $filter );
		$this->assertSame( 1, $result[0] );
		$this->assertNotSame( array(), $result[1] );
		$this->assertFalse( $this->exists( Lifecycle::records_table() ) );

		$result = Cli::status_result();
		$this->assertSame( 0, $result[0] );
		$this->assertTrue( $this->exists( Lifecycle::records_table() ) );
		$this->assertSame( 1, (int) get_option( 'perfacct_db_version' ) );
		restore_current_blog();
	}

	public function test_network_deactivation_unschedules_every_site_and_keeps_their_data() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$ids = array( get_current_blog_id(), self::factory()->blog->create(), self::factory()->blog->create() );
		foreach ( $ids as $id ) {
			$this->on( $id, array( Lifecycle::class, 'activate_site' ) );
			$this->on( $id, fn() => $this->schedule_sync_here() );
			$this->assertTrue( $this->on( $id, fn() => $this->pending_here() ) );
		}
		Lifecycle::deactivate( true );
		foreach ( $ids as $id ) {
			$this->assertFalse( $this->on( $id, fn() => $this->pending_here() ) );
			$this->assertTrue( $this->on( $id, fn() => $this->exists( Lifecycle::records_table() ) && $this->exists( Lifecycle::contacts_table() ) ) );
			$this->assertSame( 1, $this->on( $id, static fn() => (int) get_option( 'perfacct_db_version' ) ) );
		}
	}

	public function test_uninstall_all_reaches_all_101_sites() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->assertCount( 101, self::$many );
		foreach ( self::$many as $id ) {
			$this->on( $id, array( Lifecycle::class, 'activate_site' ) ); // An earlier test may have uninstalled them.
		}
		$last = end( self::$many );
		$this->assertNotSame( array(), $this->on( $last, fn() => $this->our_leftovers_here() ), 'The sites start with our tables' );
		Lifecycle::uninstall_all();
		foreach ( self::$many as $id ) {
			$this->assertSame( array(), $this->on( $id, fn() => $this->our_leftovers_here() ), "Site {$id}" );
		}
		$this->assertSame( array(), $this->on( end( self::$many ), fn() => $this->our_leftovers_here() ) );
	}

	public function test_keep_data_is_decided_per_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$a = self::factory()->blog->create();
		$b = self::factory()->blog->create();
		XeroLab::start();
		add_filter( 'pre_http_request', array( $this, 'watch' ), 0, 3 );
		$this->on(
			$a,
			function () {
				$this->connect_here();
				$this->assertTrue( OAuth::is_connected() );
				update_option( 'perfacct_keep_data', 1 );
				update_option( 'perfacct_settings', array( 'x' => 1 ), false );
				update_option( 'perfacct_log', array( $this->log_line() ), false );
			}
		);
		Lifecycle::uninstall_all();
		$kept = $this->on(
			$a,
			function () {
				return array(
					$this->exists( Lifecycle::records_table() ) && $this->exists( Lifecycle::contacts_table() ),
					array( 'x' => 1 ) === get_option( 'perfacct_settings' ),
					'kept' === ( get_option( 'perfacct_log' )[0]['type'] ?? '' ),
					1 === (int) get_option( 'perfacct_db_version' ),
					false !== get_option( 'perfacct_site_key', false ),
					false !== get_option( 'perfacct_installed_at', false ),
					false === get_option( Vault::TOKENS, false ) && false === get_option( Vault::CREDENTIALS, false ),
				);
			}
		);
		$this->assertSame( array( true, true, true, true, true, true, true ), $kept );
		$this->assertSame( array(), $this->on( $b, fn() => $this->our_leftovers_here() ) );
		$this->assertSame( 1, $this->revokes() );
		XeroLab::stop();
	}
}
