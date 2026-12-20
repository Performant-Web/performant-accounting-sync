<?php
/**
 * Event log tests.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Core;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Events;
use WP_UnitTestCase;

/**
 * Covers C6.
 */
class EventsTest extends WP_UnitTestCase {

	public function tear_down() {
		Clock::reset();
		Events::clear();
		parent::tear_down();
	}

	public function test_cap_keeps_the_newest_2000() {
		for ( $i = 1; $i <= 2005; $i++ ) {
			Events::record( 't', array( 'n' => $i ) );
		}
		$all = Events::lines( 5000 );
		$this->assertCount( 2000, $all );
		$this->assertSame( 2005, $all[0]['context']['n'] );
		$this->assertSame( 6, $all[1999]['context']['n'] );
	}

	public function test_old_lines_are_dropped_on_the_next_write() {
		Events::record( 'old' );
		Clock::set_offset( 31 * DAY_IN_SECONDS );
		Events::record( 'new' );
		$all = Events::lines();
		$this->assertCount( 1, $all );
		$this->assertSame( 'new', $all[0]['type'] );
	}

	public function test_secret_keys_are_dropped() {
		$context = array(
			'token' => 'x',
			'email' => 'a@b.c',
			'host'  => 'h',
		);
		Events::record( 't', $context );
		$this->assertSame( array( 'host' => 'h' ), Events::lines()[0]['context'] );
	}

	public function test_failure_sets_level_and_option_is_not_autoloaded() {
		Events::failure( 't', 'bad' );
		$this->assertSame( 'error', Events::lines()[0]['level'] );
		global $wpdb;
		$autoload = $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = 'perfacct_log'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, array( 'off', 'no', 'auto-off' ) );
	}
}
