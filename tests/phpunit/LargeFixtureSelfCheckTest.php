<?php
/**
 * Proves the large-fixture budget checks of LargeFixtureTest can fail (QUALITY §8.1).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Admin\Screen;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Tests\Support\QueryCount;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own table.

require_once __DIR__ . '/../fixtures/xero/XeroLab.php';
require_once __DIR__ . '/../fixtures/orders/LargeLedger.php';
require_once __DIR__ . '/LargeFixtureTest.php';

/**
 * Each check is shown to bite: one extra query of ours moves the count by one, the failed filter
 * changes the expected list, and the class's teardown leaves no seeded row or order behind.
 */
final class LargeFixtureSelfCheckTest extends WP_UnitTestCase {

	public static function wpSetUpBeforeClass(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
		Lifecycle::install();
		LargeLedger::seed_records( XeroLab::TENANT_ONE );
	}

	public static function wpTearDownAfterClass(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
	}

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		// As LargeFixtureTest does: the drops must really drop the tables.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		$_GET = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The queries of ours one step makes.
	 *
	 * @param callable $step What to run.
	 */
	private function ours_during( callable $step ): int {
		QueryCount::start();
		$step();
		return count( QueryCount::ours() );
	}

	private function reconciliation_tab(): void {
		$_GET['tab'] = 'reconciliation';
		ob_start();
		Screen::render();
		ob_end_clean();
	}

	/**
	 * The first 50 record ids the tab's default period would list, with an optional condition.
	 *
	 * @param string $where Extra condition.
	 * @return int[]
	 */
	private function first_page( string $where ): array {
		global $wpdb;
		$from = gmdate( 'Y-m-d H:i:s', Clock::now() - 31 * 86400 );
		$sql  = 'SELECT id FROM `' . Lifecycle::records_table() . "` WHERE tenant_id = %s AND doc_date >= %s {$where} ORDER BY doc_date DESC, id DESC LIMIT 50";
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, XeroLab::TENANT_ONE, $from ) ) );
	}

	public function test_one_extra_query_of_ours_moves_the_count_by_exactly_one(): void {
		global $wpdb;
		$plain = $this->ours_during( fn() => $this->reconciliation_tab() );
		$extra = $this->ours_during(
			function () use ( $wpdb ) {
				$this->reconciliation_tab();
				$wpdb->get_var( 'SELECT 1' );
			}
		);
		$this->assertGreaterThan( 0, $plain, 'No query of ours was counted.' );
		$this->assertSame( $plain + 1, $extra );
	}

	public function test_the_failed_filter_changes_the_first_page_so_the_ordered_check_cannot_pass_trivially(): void {
		$unfiltered = $this->first_page( '' );
		$failed     = $this->first_page( "AND status = 'failed'" );
		$this->assertCount( 50, $unfiltered );
		$this->assertCount( 50, $failed );
		$this->assertNotSame( $unfiltered, $failed );
	}

	private function completed_orders(): int {
		$ids = wc_get_orders(
			array(
				'status' => 'completed',
				'limit'  => -1,
				'return' => 'ids',
			)
		);
		return count( $ids );
	}

	public function test_teardown_leaves_no_seeded_record_or_order(): void {
		global $wpdb;
		$orders_before = $this->completed_orders();

		LargeFixtureTest::wpSetUpBeforeClass();
		LargeFixtureTest::wpTearDownAfterClass();

		// The table itself is gone after the teardown, which leaves no seeded row either.
		$table = Lifecycle::records_table();
		$left  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) )
			? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE reference LIKE %s", 'perfacct-seed-%' ) )
			: 0;
		$this->assertSame( 0, $left, 'Seeded records remain after the teardown.' );
		$this->assertSame( $orders_before, $this->completed_orders(), 'Seeded orders remain after the teardown.' );

		// The other tests of this class need the seed back.
		self::wpSetUpBeforeClass();
	}
}
