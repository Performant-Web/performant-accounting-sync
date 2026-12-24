<?php
/**
 * Runner tests: an action that is running must not block the next one.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Jobs;

use Performant\AccountingSync\Jobs\Runner;
use WP_UnitTestCase;

/**
 * Covers Runner::pending() and Runner::schedule() against Action Scheduler's real queue.
 */
class RunnerTest extends WP_UnitTestCase {

	private const HOOK = 'perfacct_runner_test';

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded.' );
		}
		as_unschedule_all_actions( self::HOOK, null, Runner::GROUP );
	}

	public function tear_down(): void {
		remove_all_actions( self::HOOK );
		parent::tear_down();
	}

	/**
	 * Action ids for the test hook with the given status.
	 *
	 * @param string $status Action Scheduler status.
	 * @return array<int, int>
	 */
	private function ids( string $status ): array {
		return as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'group'    => Runner::GROUP,
				'status'   => $status,
				'per_page' => -1,
			),
			'ids'
		);
	}

	public function test_action_running_now_is_not_pending_and_next_can_be_scheduled(): void {
		$seen = null;
		add_action(
			self::HOOK,
			static function () use ( &$seen ): void {
				$seen = Runner::pending( self::HOOK );
				Runner::schedule( self::HOOK, 0 );
			}
		);
		Runner::schedule( self::HOOK, 0 );
		$ids = $this->ids( \ActionScheduler_Store::STATUS_PENDING );
		$this->assertCount( 1, $ids );
		\ActionScheduler::runner()->process_action( (int) reset( $ids ), 'test' );

		$this->assertNotNull( $seen, 'the action did not run' );
		$this->assertFalse( $seen, 'A running action must not count as pending.' );
		$this->assertCount( 1, $this->ids( \ActionScheduler_Store::STATUS_PENDING ) );
	}

	public function test_pending_action_blocks_a_second_schedule(): void {
		Runner::schedule( self::HOOK, 0 );
		$this->assertTrue( Runner::pending( self::HOOK ) );
		Runner::schedule( self::HOOK, 0 );
		$this->assertCount( 1, $this->ids( \ActionScheduler_Store::STATUS_PENDING ) );
	}

	public function test_schedule_answers_the_new_id_and_zero_when_pending(): void {
		$id = Runner::schedule( self::HOOK, 0 );
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( array( $id ), array_map( 'intval', $this->ids( \ActionScheduler_Store::STATUS_PENDING ) ) );
		$this->assertSame( 0, Runner::schedule( self::HOOK, 0 ) );
	}
}
