<?php
/**
 * Ledger tests: reference, unique rule, cap, compare-and-set, redaction.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Settings;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own table.

/**
 * Covers Ledger.
 */
class LedgerTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		Lifecycle::install();
		update_option( 'perfacct_site_key', '9f8e7d6c' );
	}

	public function tear_down() {
		$this->drop();
		parent::tear_down();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
	}

	private function row( int $doc_id = 1001 ): array {
		return array(
			'tenant_id'  => 'tenant-1',
			'doc_type'   => 'order',
			'doc_id'     => $doc_id,
			'order_id'   => $doc_id,
			'doc_number' => (string) $doc_id,
			'doc_date'   => '2026-01-01 00:00:00',
			'wc_total'   => '10.00',
			'currency'   => 'GBP',
			'reference'  => 'WC-' . $doc_id . ' [9f8e7d6c-o' . $doc_id . ']',
			'status'     => 'waiting',
			'reason'     => null,
		);
	}

	private function refund_args( $order, int $amount ): array {
		return array(
			'order_id' => $order->get_id(),
			'amount'   => $amount,
		);
	}

	public function test_reference_for_order_and_refund() {
		$order  = wc_create_order();
		$refund = wc_create_refund( $this->refund_args( $order, 0 ) );
		if ( is_wp_error( $refund ) ) {
			$order->set_total( 10 );
			$order->save();
			$refund = wc_create_refund( $this->refund_args( $order, 1 ) );
		}
		$n = $order->get_order_number();
		$this->assertSame( sprintf( 'WC-%s [9f8e7d6c-o%d]', $n, $order->get_id() ), Ledger::reference( $order ) );
		$this->assertSame( sprintf( 'WC-%s R [9f8e7d6c-r%d]', $n, $refund->get_id() ), Ledger::reference( $refund ) );
	}

	public function test_label_filter_is_cut_to_30() {
		$order = wc_create_order();
		add_filter( 'perfacct_reference_label', fn() => str_repeat( 'x', 40 ) );
		$this->assertSame( str_repeat( 'x', 30 ) . ' [9f8e7d6c-o' . $order->get_id() . ']', Ledger::reference( $order ) );
	}

	public function test_duplicate_insert_returns_the_first_row() {
		$first  = Ledger::insert( $this->row() );
		$second = Ledger::insert( $this->row() );
		$this->assertTrue( $first['inserted'] );
		$this->assertFalse( $second['inserted'] );
		$this->assertSame( $first['id'], $second['id'] );
		$this->assertCount( 1, Ledger::for_order( 1001 ) );
	}

	public function test_write_is_compare_and_set() {
		$id      = Ledger::insert( $this->row() )['id'];
		$changes = array(
			'status'  => 'sending',
			'message' => null,
		);
		$this->assertTrue( Ledger::write( $id, 0, $changes ) );
		$this->assertSame( '1', (string) Ledger::get( $id )['version'] );
		$this->assertFalse( Ledger::write( $id, 0, array( 'status' => 'failed' ) ) );
		$this->assertSame( 'sending', Ledger::get( $id )['status'] );
		$this->assertTrue( Ledger::write( $id, 1, array( 'status' => 'sending' ) ) );
		$this->assertSame( '2', (string) Ledger::get( $id )['version'] );
	}

	public function test_write_rejects_fixed_columns() {
		$id = Ledger::insert( $this->row() )['id'];
		$this->expectException( \InvalidArgumentException::class );
		Ledger::write( $id, 0, array( 'reference' => 'x' ) );
	}

	public function test_cap_and_ceiling() {
		add_filter( 'perfacct_max_records', fn() => 10 );
		for ( $i = 1; $i <= 10; $i++ ) {
			$this->assertTrue( Ledger::insert( $this->row( $i ) )['inserted'] );
		}
		$this->assertTrue( Ledger::at_cap() );
		$this->assertTrue( Ledger::insert( $this->row( 11 ) )['inserted'] );
		$full = Ledger::insert( $this->row( 12 ) );
		$this->assertWPError( $full );
		$this->assertSame( 'perfacct_ledger_full', $full->get_error_code() );
		$this->assertNotEmpty( Settings::state()['unrecorded_since'] );
	}

	public function test_redact() {
		$this->assertSame( 'Contact [email] ([name]) is archived', Ledger::redact( 'Contact jane@example.com (Jane Doe) is archived', 'Jane Doe' ) );
		$this->assertSame( 500, strlen( Ledger::redact( str_repeat( 'a', 600 ), '' ) ) );
	}

	public function test_waiting_is_oldest_first_and_one_tenants_orders(): void {
		$a = array_merge( $this->row( 1 ), array( 'doc_date' => '2026-03-01 00:00:00' ) );
		$b = array_merge( $this->row( 2 ), array( 'doc_date' => '2026-01-01 00:00:00' ) );
		$c = array_merge( $this->row( 3 ), array( 'tenant_id' => 'tenant-2' ) );
		foreach ( array( $a, $b, $c ) as $row ) {
			Ledger::insert( $row );
		}
		$this->assertSame( array( 2, 1 ), array_map( 'intval', array_column( Ledger::waiting( 'tenant-1', 10 ), 'doc_id' ) ) );
		$this->assertCount( 1, Ledger::waiting( 'tenant-1', 1 ) );
	}

	public function test_change_for_gives_each_value(): void {
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		Settings::update( array( 'trigger_status' => 'completed' ) );
		$order = new \WC_Order();
		$order->set_total( '51.98' );
		$order->set_status( 'completed' );
		$order->save();
		$this->assertSame( 'trashed', Ledger::change_for( false, '51.98' ) );
		$this->assertSame( 'none', Ledger::change_for( $order, '51.98' ) );
		$this->assertSame( 'total', Ledger::change_for( $order, '52.00' ) );
		foreach ( array( 'cancelled', 'refunded', 'trash' ) as $status ) {
			$order->set_status( $status );
			$this->assertSame( 'trash' === $status ? 'trashed' : $status, Ledger::change_for( $order, '51.98' ) );
		}
		$order->set_status( 'on-hold' );
		$this->assertSame( 'status', Ledger::change_for( $order, '51.98' ) );
	}

	public function test_stale_sending_returns_only_this_tenants_old_sending_records_in_order(): void {
		$ids = array();
		foreach ( array( 1, 2, 3, 4, 5, 6 ) as $n ) {
			$row              = $this->row( 2000 + $n );
			$row['tenant_id'] = 6 === $n ? 'tenant-2' : 'tenant-1';
			$res              = Ledger::insert( $row );
			$ids[ $n ]        = $res['id'];
		}
		$set = static function ( int $id, string $status, string $sent_at ): void {
			global $wpdb;
			$wpdb->update(
				Lifecycle::records_table(),
				array(
					'status'  => $status,
					'sent_at' => $sent_at,
				),
				array( 'id' => $id )
			);
		};
		$set( $ids[1], 'sending', '2026-01-01 00:10:00' );
		$set( $ids[2], 'sending', '2026-01-01 00:05:00' );
		$set( $ids[3], 'sending', '2026-01-01 01:00:00' ); // Newer than the cut-off.
		$set( $ids[4], 'created', '2026-01-01 00:01:00' ); // Another status.
		$set( $ids[5], 'sending', '2026-01-01 00:05:00' ); // Same time as #2: by id.
		$set( $ids[6], 'sending', '2026-01-01 00:01:00' ); // Another tenant.
		$before = strtotime( '2026-01-01 00:30:00 UTC' );
		$found  = array_map( 'intval', array_column( Ledger::stale_sending( 'tenant-1', $before ), 'id' ) );
		$this->assertSame( array( $ids[2], $ids[5], $ids[1] ), $found );
		$this->assertCount( 2, Ledger::stale_sending( 'tenant-1', $before, 2 ) );
	}

	public function test_flag_lookup_first_changes_only_the_listed_statuses_of_the_tenant(): void {
		$statuses = array( 'waiting', 'needs_mapping', 'needs_manual', 'needs_check', 'failed', 'skipped', 'waiting_order', 'created', 'created_mismatch', 'found_existing', 'handled', 'sending' );
		$ids      = array();
		foreach ( $statuses as $i => $status ) {
			$row            = $this->row( 2000 + $i );
			$row['status']  = $status;
			$ids[ $status ] = Ledger::insert( $row )['id'];
			$this->assertTrue( Ledger::write( $ids[ $status ], 0, array( 'label_checked' => 1 ) ) );
		}
		$other              = $this->row( 3000 );
		$other['tenant_id'] = 'tenant-2';
		$other_id           = Ledger::insert( $other )['id'];

		$this->assertSame( 7, Ledger::flag_lookup_first( 'tenant-1' ) );

		foreach ( $ids as $status => $id ) {
			$row     = Ledger::get( $id );
			$flagged = ! in_array( $status, array( 'created', 'created_mismatch', 'found_existing', 'handled', 'sending' ), true );
			$this->assertSame( $flagged ? 1 : 0, (int) $row['lookup_first'], $status );
			$this->assertSame( $flagged ? 0 : 1, (int) $row['label_checked'], $status );
			$this->assertSame( $flagged ? 2 : 1, (int) $row['version'], $status );
		}
		$this->assertSame( 0, (int) Ledger::get( $other_id )['lookup_first'] );
		$this->assertSame( 0, (int) Ledger::get( $other_id )['version'] );
	}
}
