<?php
/**
 * The Reconciliation tab, its counts, filters and list (SPEC F5).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Admin\Screen;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Vault;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own table.

/**
 * Covers Admin\ReconciliationTab and Ledger's list queries.
 */
final class ReconciliationTabTest extends WP_UnitTestCase {

	private const TENANT = 't1';

	/**
	 * A counter for unique documents.
	 *
	 * @var int
	 */
	private int $next = 1;

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		Lifecycle::install();
		delete_option( Settings::STATE );
		Vault::save_tokens(
			array(
				'access_token'  => 'a',
				'refresh_token' => 'r',
				'expires_at'    => time() + 1800,
			)
		);
		Settings::update_state(
			array(
				'tenant_id'   => self::TENANT,
				'tenant_name' => 'Lab Store Ltd',
				'siteurl'     => get_option( 'siteurl' ),
				'orgs_seen'   => array(
					self::TENANT => 'Lab Store Ltd',
					'other'      => 'Other Ltd',
				),
			)
		);
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $admin )->add_cap( 'manage_woocommerce' );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$_GET['tab'] = 'reconciliation';
	}

	public function tear_down(): void {
		$this->drop();
		Vault::forget();
		Clock::reset();
		$_GET = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
	}

	/**
	 * Insert a record.
	 *
	 * @param string               $status Status.
	 * @param array<string, mixed> $extra  Other columns.
	 */
	private function record( string $status, array $extra = array() ): void {
		global $wpdb;
		$n = $this->next++;
		$wpdb->insert(
			Lifecycle::records_table(),
			$extra + array(
				'tenant_id'  => self::TENANT,
				'doc_type'   => 'order',
				'doc_id'     => 1000 + $n,
				'order_id'   => 1000 + $n,
				'doc_number' => (string) ( 1000 + $n ),
				'doc_date'   => gmdate( 'Y-m-d H:i:s', Clock::now() - $n * 60 ),
				'wc_total'   => '10.0000',
				'currency'   => 'CAD',
				'reference'  => 'ref-' . $n,
				'status'     => $status,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	private function html(): string {
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	public function test_counts_and_status_filter_with_xero_message(): void {
		foreach ( range( 1, 3 ) as $i ) {
			$this->record( 'created', array( 'xero_number' => 'INV-' . $i ) );
		}
		$this->record(
			'failed',
			array( 'message' => "Account code '999' is not a valid code" )
		);
		$this->record( 'waiting' );
		$this->record( 'waiting' );
		$html = $this->html();
		$this->assertStringContainsString( '>In Xero (draft): 3</a>', $html );
		$this->assertStringContainsString( '>Failed: 1</a>', $html );
		$this->assertStringContainsString( '>Waiting: 2</a>', $html );
		$_GET['status'] = 'failed';
		$html           = $this->html();
		$this->assertSame( 1, substr_count( $html, 'data-perfacct-record=' ) );
		$this->assertStringContainsString( 'Account code &#39;999&#39; is not a valid code', $html );
	}

	public function test_change_filter_lists_only_unresolved_changes(): void {
		$this->record( 'created', array( 'wc_change' => 'total' ) );
		$this->record(
			'created',
			array(
				'wc_change'   => 'cancelled',
				'resolved_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$this->record( 'created' );
		$this->record( 'created_mismatch' );
		$_GET['change'] = '1';
		$this->assertSame( 2, substr_count( $this->html(), 'data-perfacct-record=' ) );
	}

	public function test_another_organisation_shows_under_its_filter_without_actions(): void {
		$this->record( 'created', array( 'tenant_id' => 'other' ) );
		$this->assertSame( 0, substr_count( $this->html(), 'data-perfacct-record=' ) );
		$_GET['tenant'] = 'other';
		$html           = $this->html();
		$this->assertSame( 1, substr_count( $html, 'data-perfacct-record=' ) );
		$this->assertStringContainsString( 'data-perfacct-readonly', $html );
	}

	public function test_table_scrolls_inside_its_own_box_on_narrow_screens(): void {
		$this->record( 'created', array( 'xero_number' => 'INV-1' ) );
		$this->assertMatchesRegularExpression( '#<div class="perfacct-table-scroll"><table class="widefat striped perfacct-records"#', $this->html() );
	}

	public function test_no_records_shows_the_empty_state(): void {
		$this->assertStringContainsString( 'Nothing recorded yet. Orders appear here when they reach Completed.', $this->html() );
	}

	public function test_fifty_rows_cost_ten_queries_or_fewer(): void {
		global $wpdb;
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own switch.
		}
		foreach ( range( 1, 60 ) as $i ) {
			$this->record( 'created' );
		}
		wp_cache_flush();
		wp_load_alloptions();
		$wpdb->queries = array();
		$html          = $this->html();
		$this->assertSame( 50, substr_count( $html, 'data-perfacct-record=' ) );
		$ours = array_filter( (array) $wpdb->queries, static fn( $query ) => str_contains( (string) ( $query[2] ?? '' ), 'Performant\\AccountingSync\\' ) );
		$this->assertLessThanOrEqual( 10, count( $ours ), implode( "\n", array_column( $ours, 0 ) ) );
	}
}
