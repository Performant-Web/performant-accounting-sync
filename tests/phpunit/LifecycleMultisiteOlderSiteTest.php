<?php
/**
 * Lifecycle on a network: sites that had the plugin before the tables existed (SPEC §11, §14).
 *
 * @group ms-required
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Admin\Screen;
use Performant\AccountingSync\Cli;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Tests\Support\MultisiteSite;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests inspect our own tables.

/**
 * Covers the older-site paths of ensure().
 *
 * @group ms-required
 */
class LifecycleMultisiteOlderSiteTest extends WP_UnitTestCase {

	use MultisiteSite;

	public function set_up() {
		parent::set_up();
		// The suite makes CREATE TABLE temporary; these tests need the real tables.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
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
}
