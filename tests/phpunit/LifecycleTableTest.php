<?php
/**
 * The two tables: columns, indexes and the unique guard (SPEC §9, Must never 1).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Lifecycle;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests inspect our own tables.

/**
 * Covers Lifecycle::install().
 */
class LifecycleTableTest extends WP_UnitTestCase {

	/**
	 * Tables are created outside the test transaction (DDL commits), so start from a clean slate.
	 */
	public function set_up() {
		parent::set_up();
		// The suite makes CREATE TABLE temporary; these tests need the real tables.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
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

	/**
	 * Column names.
	 *
	 * @param string $table Table.
	 * @return string[]
	 */
	private function columns( string $table ): array {
		global $wpdb;
		return $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
	}

	/**
	 * Index name => columns.
	 *
	 * @param string $table Table.
	 * @return array<string,string[]> Index name => columns.
	 */
	private function indexes( string $table ): array {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( "SHOW INDEX FROM `{$table}`" ) as $row ) {
			$out[ $row->Key_name ][] = $row->Column_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		}
		return $out;
	}

	public function test_install_creates_both_tables_and_the_version() {
		$this->assertSame( '', Lifecycle::install() );
		$this->assertSame( 1, (int) get_option( 'perfacct_db_version' ) );
		$this->assertArrayHasKey( 'perfacct_db_version', wp_load_alloptions( true ) );

		$this->assertSame(
			array( 'id', 'tenant_id', 'doc_type', 'doc_id', 'order_id', 'doc_number', 'doc_date', 'wc_total', 'currency', 'reference', 'status', 'reason', 'message', 'attempt', 'lookup_first', 'label_checked', 'lookup_fails', 'contact_fails', 'version', 'xero_id', 'xero_number', 'xero_total', 'xero_status', 'xero_contact_id', 'wc_change', 'resolved_at', 'resolved_by', 'handled_by', 'created_at', 'updated_at', 'sent_at' ),
			$this->columns( Lifecycle::records_table() )
		);
		$this->assertSame( array( 'id', 'tenant_id', 'email_hash', 'xero_contact_id', 'created_by_us', 'created_at' ), $this->columns( Lifecycle::contacts_table() ) );

		$this->assertSame(
			array(
				'PRIMARY'     => array( 'id' ),
				'doc'         => array( 'tenant_id', 'doc_type', 'doc_id' ),
				'list_status' => array( 'tenant_id', 'status', 'doc_date' ),
				'order_hook'  => array( 'tenant_id', 'order_id', 'doc_type' ),
				'order_id'    => array( 'order_id' ),
				'recovery'    => array( 'status', 'sent_at' ),
				'wc_change'   => array( 'wc_change' ),
				'doc_date'    => array( 'doc_date' ),
			),
			$this->indexes( Lifecycle::records_table() )
		);
		$this->assertSame(
			array(
				'PRIMARY' => array( 'id' ),
				'contact' => array( 'tenant_id', 'email_hash' ),
			),
			$this->indexes( Lifecycle::contacts_table() )
		);
	}

	public function test_a_second_run_changes_nothing() {
		Lifecycle::install();
		$before = array( $this->indexes( Lifecycle::records_table() ), $this->columns( Lifecycle::records_table() ) );
		$this->assertSame( '', Lifecycle::install() );
		$this->assertSame( $before, array( $this->indexes( Lifecycle::records_table() ), $this->columns( Lifecycle::records_table() ) ) );
	}

	public function test_the_same_document_cannot_be_recorded_twice() {
		global $wpdb;
		Lifecycle::install();
		$row = array(
			'tenant_id'  => 't',
			'doc_type'   => 'order',
			'doc_id'     => 5,
			'order_id'   => 5,
			'doc_number' => '5',
			'doc_date'   => '2026-01-01 00:00:00',
			'wc_total'   => '1.0000',
			'currency'   => 'USD',
			'reference'  => 'r',
			'created_at' => '2026-01-01 00:00:00',
			'updated_at' => '2026-01-01 00:00:00',
		);
		$wpdb->suppress_errors( true );
		$this->assertSame( 1, $wpdb->insert( Lifecycle::records_table(), $row ) );
		$this->assertFalse( $wpdb->insert( Lifecycle::records_table(), $row ) );
		$wpdb->suppress_errors( false );
	}
}
