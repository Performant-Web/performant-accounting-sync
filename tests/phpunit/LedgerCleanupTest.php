<?php
/**
 * Remove old records (SPEC F7).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Tests\Builder\BuilderCase;
use Performant\AccountingSync\Watcher;

require_once __DIR__ . '/Builder/BuilderCase.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tests use our own table.

/**
 * Covers Ledger::remove_old().
 */
final class LedgerCleanupTest extends BuilderCase {

	private const TENANT = 'tenant-1';

	/**
	 * Next document id.
	 *
	 * @var int
	 */
	private int $next = 1;

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		$this->drop();
		Lifecycle::install();
		// Test writes run in a transaction that tear_down() rolls back, so orders made here do not leak.
		$wpdb->query( 'START TRANSACTION' );
		delete_option( Settings::OPTION );
		Clock::reset();
		Clock::set_offset( (int) strtotime( '2026-12-24 12:00:00 UTC' ) - time() );
	}

	public function tear_down(): void {
		parent::tear_down();
		$this->drop();
		Clock::reset();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
	}

	private function add( string $status, string $date, string $type = 'order', ?int $order = null, string $tenant = self::TENANT ): int {
		$n = $this->next++;
		$r = Ledger::insert(
			array(
				'tenant_id'  => $tenant,
				'doc_type'   => $type,
				'doc_id'     => $n,
				'order_id'   => $order ?? $n,
				'doc_number' => (string) $n,
				'doc_date'   => $date,
				'wc_total'   => '10.00',
				'currency'   => 'GBP',
				'reference'  => 'WC-' . $n,
				'status'     => $status,
			)
		);
		return (int) $r['id'];
	}

	private function left(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::records_table() . '`' );
	}

	public function test_cutoff_is_13_months_back(): void {
		$this->assertSame( '2025-11-24', Ledger::cutoff() );
	}

	public function test_removes_only_old_finished_records_and_moves_the_dates(): void {
		Settings::update( array( 'start_date' => '2024-12-24' ) );
		$this->add( 'created', '2025-10-24 10:00:00' );
		$this->add( 'created', '2025-10-24 10:00:00' );
		$failed = $this->add( 'failed', '2025-10-24 10:00:00' );
		$answer = Ledger::remove_old( self::TENANT, false );
		$this->assertSame( 2, $answer['count'] );
		$this->assertTrue( $answer['removed'] );
		$this->assertSame( 1, $this->left() );
		$this->assertNotNull( Ledger::get( $failed ) );
		$this->assertSame( '2025-11-24', Settings::get()['start_date'] );
		$this->assertSame( '2025-11-24', Settings::get()['removed_before'] );
	}

	public function test_boundary_other_tenant_dry_run_and_empty_change_nothing(): void {
		Settings::update( array( 'start_date' => '2024-12-24' ) );
		$this->add( 'created', '2025-11-24 00:00:00' );
		$this->add( 'created', '2025-01-01 00:00:00', 'order', null, 'other' );
		$this->assertSame( 0, Ledger::remove_old( self::TENANT, false )['count'] );
		$this->assertSame( '', Settings::get()['removed_before'] );
		$this->assertSame( '2024-12-24', Settings::get()['start_date'] );
		$this->add( 'handled', '2025-01-01 00:00:00' );
		$dry = Ledger::remove_old( self::TENANT, true );
		$this->assertSame( 1, $dry['count'] );
		$this->assertFalse( $dry['removed'] );
		$this->assertSame( 3, $this->left() );
		$this->assertSame( '', Settings::get()['removed_before'] );
	}

	public function test_an_empty_start_date_stays_empty(): void {
		$this->add( 'skipped', '2025-01-01 00:00:00' );
		Ledger::remove_old( self::TENANT, false );
		$this->assertSame( '', Settings::get()['start_date'] );
		$this->assertSame( '2025-11-24', Settings::get()['removed_before'] );
	}

	public function test_an_order_stays_while_a_refund_is_unfinished(): void {
		$this->add( 'created', '2025-01-01 00:00:00', 'order', 500 );
		$this->add( 'waiting', '2025-01-02 00:00:00', 'refund', 500 );
		$this->assertSame( 0, Ledger::remove_old( self::TENANT, false )['count'] );
		$this->assertSame( 2, $this->left() );
		$this->add( 'created', '2025-01-01 00:00:00', 'order', 600 );
		$this->add( 'created', '2025-01-02 00:00:00', 'refund', 600 );
		$this->assertSame( 2, Ledger::remove_old( self::TENANT, false )['count'] );
		$this->assertSame( 2, $this->left() );
	}

	public function test_more_than_1000_records_take_two_rounds(): void {
		global $wpdb;
		$table = Lifecycle::records_table();
		for ( $i = 0; $i < 1001; $i++ ) {
			$n = $this->next++;
			$wpdb->query( $wpdb->prepare( "INSERT INTO `{$table}` (tenant_id, doc_type, doc_id, order_id, doc_number, doc_date, wc_total, currency, reference, status, created_at, updated_at) VALUES (%s,'order',%d,%d,%s,'2025-01-01 00:00:00','1.00','GBP',%s,'created',NOW(),NOW())", self::TENANT, $n, $n, (string) $n, 'WC-' . $n ) );
		}
		$deletes = 0;
		$count   = static function ( $sql ) use ( &$deletes ) {
			if ( 0 === strpos( $sql, 'DELETE FROM' ) ) {
				++$deletes;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		$answer = Ledger::remove_old( self::TENANT, false );
		remove_filter( 'query', $count );
		$this->assertSame( 1001, $answer['count'] );
		$this->assertSame( 0, $this->left() );
		$this->assertSame( 2, $deletes );
	}

	/**
	 * A refund made after the order's record was removed (SPEC F4 row 3a, F7).
	 */
	public function test_row_3a_refund_after_the_order_record_was_removed_needs_manual(): void {
		$tenant = 't1';
		Settings::update( array( 'start_date' => '2024-12-24' ) );
		Settings::update_state(
			array(
				'tenant_id'   => $tenant,
				'siteurl'     => get_option( 'siteurl' ),
				'lists_error' => '',
			)
		);
		// Sync is off while the order is made, so Watcher does not record it: the test sets up its record directly.
		Settings::set_sync_on( false );
		$item  = $this->product_item( 'Blue Mug', 3, '36', array( 4 => '4.68' ) );
		$order = $this->order( array( $item ), '4.68', '40.68' );
		$order->set_date_created( '2025-10-24 10:00:00' );
		$order->set_status( 'completed' );
		$order->save();
		Watcher::forget_new();
		Ledger::insert(
			array(
				'tenant_id'  => $tenant,
				'doc_type'   => 'order',
				'doc_id'     => $order->get_id(),
				'order_id'   => $order->get_id(),
				'doc_number' => (string) $order->get_id(),
				'doc_date'   => '2025-10-24 10:00:00',
				'wc_total'   => '40.68',
				'currency'   => 'CAD',
				'reference'  => 'WC-' . $order->get_id(),
				'status'     => 'created',
			)
		);
		Settings::set_sync_on( true );
		$this->assertSame( 1, Ledger::remove_old( $tenant, false )['count'] );
		$this->assertNull( Ledger::find( $tenant, 'order', $order->get_id() ) );

		$item_id = (int) array_key_first( $order->get_items() );
		$refund  = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '40.68',
				'line_items' => array(
					$item_id => array(
						'qty'          => 3,
						'refund_total' => '36.00',
						'refund_tax'   => array( 4 => '4.68' ),
					),
				),
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$row = Ledger::find( $tenant, 'refund', $refund->get_id() );
		$this->assertSame( array( 'needs_manual', 'order_removed' ), array( $row['status'], $row['reason'] ) );
		$this->assertSame( 1, Ledger::count_status( $tenant, 'needs_manual' ) );
	}
}
