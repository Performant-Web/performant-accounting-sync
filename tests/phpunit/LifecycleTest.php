<?php
/**
 * Lifecycle: ensure, activation, deactivation, uninstall (SPEC §14).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\OAuth;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/fixtures/xero/XeroLab.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests inspect our own tables.

/**
 * Covers the non-table behaviour of Lifecycle.
 */
class LifecycleTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// The suite makes CREATE TABLE temporary; these tests need the real tables.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->wipe();
	}

	public function tear_down() {
		Vault::forget();
		XeroLab::stop();
		$this->wipe();
		parent::tear_down();
	}

	private function wipe(): void {
		remove_all_filters( 'query' );
		delete_option( 'perfacct_keep_data' );
		Lifecycle::uninstall();
		wp_clear_scheduled_hook( 'perfacct_sync' );
	}

	private function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	public function test_ensure_makes_no_queries_on_a_current_site() {
		Lifecycle::install();
		wp_load_alloptions();
		$queries = 0;
		$count   = static function ( $sql ) use ( &$queries ) {
			++$queries;
			return $sql;
		};
		add_filter( 'query', $count );
		$this->assertSame( '', Lifecycle::ensure() );
		remove_filter( 'query', $count );
		$this->assertSame( 0, $queries );
	}

	public function test_ensure_creates_the_tables_when_the_version_is_missing() {
		$this->assertFalse( $this->table_exists( Lifecycle::records_table() ) );
		$this->assertSame( '', Lifecycle::ensure() );
		$this->assertTrue( $this->table_exists( Lifecycle::records_table() ) );
		$this->assertTrue( $this->table_exists( Lifecycle::contacts_table() ) );
	}

	public function test_a_rejected_create_returns_an_error_and_writes_no_version() {
		$logged  = 0;
		$handler = static function () use ( &$logged ) {
			++$logged;
			return true;
		};
		set_error_handler( $handler ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Counts anything PHP would log.
		add_filter(
			'query',
			static function ( $sql ) {
				return 0 === stripos( ltrim( $sql ), 'CREATE TABLE' ) ? '' : $sql;
			}
		);
		$error = Lifecycle::install();
		restore_error_handler();
		$this->assertNotSame( '', $error );
		$this->assertFalse( get_option( 'perfacct_db_version', false ) );
		$this->assertSame( 0, $logged );
	}

	public function test_activation_sets_the_site_key_once() {
		Lifecycle::activate();
		$key  = get_option( 'perfacct_site_key' );
		$time = get_option( 'perfacct_installed_at' );
		$this->assertSame( substr( hash( 'sha256', get_option( 'siteurl' ) ), 0, 8 ), $key );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $time );
		$this->assertSame( 0, (int) get_option( 'perfacct_sync_on' ) );

		update_option( 'perfacct_installed_at', '2020-01-01 00:00:00' );
		Lifecycle::activate();
		$this->assertSame( $key, get_option( 'perfacct_site_key' ) );
		$this->assertSame( '2020-01-01 00:00:00', get_option( 'perfacct_installed_at' ) );
	}

	public function test_uninstall_then_activation_keeps_the_key_and_renews_the_time() {
		Lifecycle::activate();
		$key = get_option( 'perfacct_site_key' );
		update_option( 'perfacct_installed_at', '2020-01-01 00:00:00' );
		Lifecycle::uninstall();
		$this->assertFalse( get_option( 'perfacct_site_key', false ) );
		Lifecycle::activate();
		$this->assertSame( $key, get_option( 'perfacct_site_key' ) );
		$this->assertNotSame( '2020-01-01 00:00:00', get_option( 'perfacct_installed_at' ) );
	}

	public function test_deactivation_unschedules_and_keeps_data() {
		Lifecycle::activate();
		update_option( 'perfacct_settings', array( 'a' => 1 ), false );
		wp_schedule_event( time() + 60, 'hourly', 'perfacct_sync' );
		Lifecycle::deactivate();
		$this->assertFalse( wp_next_scheduled( 'perfacct_sync' ) );
		$this->assertSame( array( 'a' => 1 ), get_option( 'perfacct_settings' ) );
		$this->assertSame( 1, (int) get_option( 'perfacct_db_version' ) );
		$this->assertTrue( $this->table_exists( Lifecycle::records_table() ) );
	}

	public function test_reactivation_kicks_a_sync_run_and_first_activation_does_not() {
		$this->assertGreaterThan( 0, did_action( 'action_scheduler_init' ), 'Action Scheduler is loaded in the suite' );
		$next = static function () {
			return as_next_scheduled_action( Runner::SYNC_HOOK, array(), Runner::GROUP );
		};

		Lifecycle::activate_site();
		$this->assertFalse( $next(), 'a first activation has no records to pick up' );

		// Reactivation (SPEC §14): the run that was waiting before must be kicked again.
		as_unschedule_all_actions( Runner::SYNC_HOOK, array(), Runner::GROUP );
		Lifecycle::activate_site();
		$this->assertNotFalse( $next(), 'a reactivation kicks a sync run' );
	}

	/**
	 * Fill every option and transient SPEC §9 lists.
	 */
	private function fill(): void {
		Lifecycle::activate();
		foreach ( array( 'perfacct_credentials', 'perfacct_tokens', 'perfacct_cache', 'perfacct_state', 'perfacct_settings', 'perfacct_log', 'perfacct_lock_sync' ) as $name ) {
			update_option( $name, 'x', false );
		}
		set_transient( 'perfacct_oauth_1', 'x', 600 );
		set_transient( 'perfacct_orgs_1', 'x', 600 );
		wp_schedule_event( time() + 60, 'hourly', 'perfacct_sync' );
	}

	public function test_uninstall_removes_everything() {
		$this->fill();
		Lifecycle::uninstall();
		global $wpdb;
		$left = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%perfacct%' AND option_name NOT LIKE 'perfacct\\_test%'" );
		$this->assertSame( array(), array_values( array_filter( $left, static fn( $n ) => false === strpos( $n, 'cron' ) ) ) );
		$this->assertFalse( $this->table_exists( Lifecycle::records_table() ) );
		$this->assertFalse( $this->table_exists( Lifecycle::contacts_table() ) );
		$this->assertFalse( wp_next_scheduled( 'perfacct_sync' ) );
	}

	/**
	 * Ids of every action in a group, whatever its status.
	 *
	 * @param string $group Group slug.
	 * @return int[]
	 */
	private function action_ids( string $group ): array {
		$args = array(
			'group'    => $group,
			'per_page' => -1,
			'status'   => '',
		);
		return array_map( 'intval', as_get_scheduled_actions( $args, 'ids' ) );
	}

	public function test_uninstall_deletes_our_scheduled_actions_and_the_group() {
		global $wpdb;
		$this->fill();
		as_schedule_single_action( time() + 600, 'perfacct_sync', array(), 'perfacct' );
		$cancelled = as_schedule_single_action( time() + 700, 'perfacct_reevaluate', array(), 'perfacct' );
		as_unschedule_action( 'perfacct_reevaluate', array(), 'perfacct' );
		$other = as_schedule_single_action( time() + 600, 'other_plugin_hook', array(), 'other-group' );
		$this->assertNotSame( 0, $cancelled );

		Lifecycle::uninstall();

		$this->assertSame( array(), $this->action_ids( 'perfacct' ) );
		$this->assertSame( array(), $wpdb->get_col( "SELECT slug FROM {$wpdb->prefix}actionscheduler_groups WHERE slug LIKE '%perfacct%'" ) );
		$this->assertContains( $other, $this->action_ids( 'other-group' ), 'another group is left alone' );
		\ActionScheduler::store()->delete_action( (string) $other );
	}

	public function test_uninstall_with_keep_data_keeps_the_data_but_not_the_secrets() {
		$this->fill();
		update_option( 'perfacct_keep_data', 1, false );
		Lifecycle::uninstall();
		$this->assertTrue( $this->table_exists( Lifecycle::records_table() ) );
		$this->assertTrue( $this->table_exists( Lifecycle::contacts_table() ) );
		foreach ( array( 'perfacct_settings', 'perfacct_log', 'perfacct_db_version', 'perfacct_site_key', 'perfacct_installed_at' ) as $name ) {
			$this->assertNotFalse( get_option( $name, false ), $name );
		}
		$this->assertFalse( get_option( 'perfacct_credentials', false ) );
		$this->assertFalse( get_option( 'perfacct_tokens', false ) );
		$this->assertFalse( get_transient( 'perfacct_oauth_1' ) );
	}
	/**
	 * Requests seen by watch().
	 *
	 * @var array<int, array{path:string,timeout:mixed}>
	 */
	private array $watched = array();

	/**
	 * Connect through the lab, then note the path and timeout of every later request.
	 */
	private function connect_and_watch(): void {
		XeroLab::start();
		Lifecycle::activate();
		OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
		OAuth::authorize_url( 1 );
		OAuth::callback( array( 'state' => (string) get_transient( 'perfacct_oauth_1' ) ), 1 );
		$this->assertTrue( OAuth::is_connected() );
		$this->watched = array();
		add_filter( 'pre_http_request', array( $this, 'watch' ), 0, 3 );
	}

	/**
	 * Note a request; let the lab answer it.
	 *
	 * @param mixed  $preempt Earlier answer.
	 * @param array  $args    Request arguments.
	 * @param string $url     Request URL.
	 * @return mixed
	 */
	public function watch( $preempt, $args, $url ) {
		$this->watched[] = array(
			'path'    => (string) wp_parse_url( $url, PHP_URL_PATH ),
			'timeout' => $args['timeout'] ?? null,
		);
		return $preempt;
	}

	public function test_uninstall_while_connected_revokes_once_with_a_5_second_timeout() {
		$this->connect_and_watch();
		Lifecycle::uninstall();
		XeroLab::stop();
		$this->assertSame(
			array(
				array(
					'path'    => '/connect/revocation',
					'timeout' => 5,
				),
			),
			$this->watched
		);
		$this->assertFalse( get_option( Vault::TOKENS, false ) );
	}

	public function test_uninstall_goes_on_when_the_revoke_times_out() {
		$this->connect_and_watch();
		XeroLab::queue( 'revoke', array( 'timeout' ) );
		Lifecycle::uninstall();
		XeroLab::stop();
		$this->assertCount( 1, $this->watched );
		global $wpdb;
		$left = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%perfacct%' AND option_name NOT LIKE 'perfacct\\_test%'" );
		$this->assertSame( array(), array_values( array_filter( $left, static fn( $n ) => false === strpos( $n, 'cron' ) ) ) );
		$this->assertFalse( $this->table_exists( Lifecycle::records_table() ) );
		$this->assertFalse( OAuth::is_connected() );
		$this->assertSame( array(), Settings::state() );
	}

	public function test_uninstall_with_unreadable_tokens_makes_no_request() {
		$this->connect_and_watch();
		update_option( Vault::TOKENS, 'v1:not-decryptable', false );
		Lifecycle::uninstall();
		XeroLab::stop();
		$this->assertSame( array(), $this->watched );
		$this->assertFalse( get_option( Vault::TOKENS, false ) );
	}

	public function test_the_deactivation_hook_is_registered_for_lifecycle_deactivate() {
		// Core's deactivate_plugins() (wp-admin/includes/plugin.php:832) passes $network_deactivating to this action.
		$this->assertNotFalse( has_action( 'deactivate_' . plugin_basename( PERFACCT_FILE ), array( Lifecycle::class, 'deactivate' ) ) );
	}
}
