<?php
/**
 * Settings tests.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Settings;
use WP_UnitTestCase;

/**
 * Covers the option schema.
 */
class SettingsTest extends WP_UnitTestCase {

	public function test_fresh_site_returns_defaults() {
		$this->assertSame( Settings::DEFAULTS, Settings::get() );
	}

	public function test_update_sanitises() {
		$out = Settings::update(
			array(
				'trigger_status'      => 'on-hold',
				'shared_contact_name' => str_repeat( 'a', 150 ),
				'bogus'               => 1,
			)
		);
		$this->assertSame( 'completed', $out['trigger_status'] );
		$this->assertSame( 100, strlen( $out['shared_contact_name'] ) );
		$this->assertArrayNotHasKey( 'bogus', $out );
		$this->assertArrayNotHasKey( 'bogus', Settings::get() );
	}

	public function test_dates_and_hash() {
		$out = Settings::update(
			array(
				'start_date'     => '2026-02-30',
				'removed_before' => '2026-03-01',
				'confirmed_hash' => 'xyz',
			)
		);
		$this->assertSame( '', $out['start_date'] );
		$this->assertSame( '2026-03-01', $out['removed_before'] );
		$this->assertSame( '', $out['confirmed_hash'] );
	}

	public function test_tax_map_keys() {
		$map = array(
			'5+6' => 'OUTPUT',
			'5,6' => 'X',
		);
		$out = Settings::update( array( 'tax_map' => $map ) );
		$this->assertSame( array( '5+6' => 'OUTPUT' ), $out['tax_map'] );
	}

	public function test_clear_mapping() {
		Settings::update(
			array(
				'account_sales' => '200',
				'tax_none'      => 'NONE',
				'tax_map'       => array( '5' => 'OUTPUT' ),
				'contact_mode'  => 'per_customer',
				'confirmed_at'  => '2026-01-01 10:00:00',
			)
		);
		Settings::clear_mapping( 'B' );
		$s = Settings::get();
		$this->assertSame( '', $s['account_sales'] );
		$this->assertSame( '', $s['tax_none'] );
		$this->assertSame( array(), $s['tax_map'] );
		$this->assertSame( '', $s['confirmed_at'] );
		$this->assertSame( 'B', $s['mapping_tenant'] );
		$this->assertSame( 'per_customer', $s['contact_mode'] );
	}

	public function test_autoload() {
		Settings::set_sync_on( true );
		Settings::update( array( 'start_date' => '' ) );
		$this->assertTrue( Settings::sync_on() );
		$on = array( 'yes', 'on', 'auto-on' );
		$this->assertContains( $this->autoload_of( 'perfacct_sync_on' ), $on );
		$this->assertNotContains( $this->autoload_of( 'perfacct_settings' ), $on );
	}

	/**
	 * The autoload column of an option.
	 *
	 * @param string $name Option name.
	 */
	private function autoload_of( string $name ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_state_null_deletes() {
		Settings::update_state(
			array(
				'tenant_id'     => 'A',
				'day_remaining' => 5,
			)
		);
		Settings::update_state( array( 'tenant_id' => null ) );
		$this->assertSame( array( 'day_remaining' => 5 ), Settings::state() );
	}

	public function test_backfill_window() {
		$day   = DAY_IN_SECONDS;
		$now   = \Performant\AccountingSync\Core\Clock::now();
		$cases = array(
			'empty' => array( '', 30 ),
			'far'   => array( gmdate( 'Y-m-d', $now - 40 * $day ), 30 ),
			'near'  => array( gmdate( 'Y-m-d', $now - 10 * $day ), 10 ),
		);
		foreach ( $cases as $name => $case ) {
			Settings::update( array( 'start_date' => $case[0] ) );
			$from = strtotime( Settings::backfill_window()['from'] . ' UTC' );
			// Midnight of the day, so within one day (plus a time-zone offset) of the target.
			$this->assertEqualsWithDelta( $now - $case[1] * $day, $from, 2 * $day, $name );
			$this->assertLessThanOrEqual( $now - ( $case[1] - 1 ) * $day + $day, $from + 2 * $day, $name );
		}
		Settings::update( array( 'start_date' => '' ) );
		$this->assertSame( \Performant\AccountingSync\Core\Clock::mysql( $now ), Settings::backfill_window()['to'] );
	}
}
