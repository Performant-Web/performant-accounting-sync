<?php
/**
 * Lock tests.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Core;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Core\Lock;
use WP_UnitTestCase;

/**
 * Covers the lock.
 */
class LockTest extends WP_UnitTestCase {

	public function tear_down() {
		Clock::reset();
		Lock::release( 'token' );
		parent::tear_down();
	}

	public function test_second_acquire_fails_until_expiry() {
		$this->assertTrue( Lock::acquire( 'token', 60 ) );
		$this->assertTrue( Lock::held( 'token' ) );
		$this->assertFalse( Lock::acquire( 'token', 60 ) );
		Clock::set_offset( 61 );
		$this->assertFalse( Lock::held( 'token' ) );
		$this->assertTrue( Lock::acquire( 'token', 60 ) );
	}

	public function test_only_one_takeover_of_an_expired_value_wins() {
		Lock::acquire( 'token', 60 );
		Clock::set_offset( 61 );
		$this->assertTrue( Lock::acquire( 'token', 60 ) );
		$this->assertFalse( Lock::acquire( 'token', 60 ) );
	}

	public function test_release_frees_it() {
		Lock::acquire( 'token', 60 );
		Lock::release( 'token' );
		$this->assertFalse( Lock::held( 'token' ) );
		$this->assertTrue( Lock::acquire( 'token', 60 ) );
	}
}
