<?php
/**
 * Lifecycle on a network (SPEC §11, §14).
 *
 * @group ms-required
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Lifecycle;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests inspect our own tables.

/**
 * Covers the multisite hooks and uninstall_all().
 *
 * @group ms-required
 */
class LifecycleMultisiteTest extends WP_UnitTestCase {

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
}
