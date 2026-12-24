<?php
/**
 * The job runner the three jobs share (CORE C5), on Action Scheduler.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Jobs;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Settings;

/**
 * Schedules actions in the perfacct group and keeps each job's progress in perfacct_state['jobs'].
 * WooCommerce (a required plugin) always loads Action Scheduler, so there is no WP-Cron fallback.
 */
final class Runner {

	public const GROUP     = 'perfacct';
	public const SYNC_HOOK = 'perfacct_sync';

	/**
	 * Schedule one action unless one is pending.
	 *
	 * @param string $hook  Action hook.
	 * @param int    $delay Seconds from now.
	 * @return int The new action's id; 0 when one was already pending or none was stored.
	 */
	public static function schedule( string $hook, int $delay ): int {
		if ( self::pending( $hook ) ) {
			return 0;
		}
		return (int) as_schedule_single_action( Clock::now() + $delay, $hook, array(), self::GROUP );
	}

	/**
	 * Delete every action in our group, with its log and the group's own row (uninstall, SPEC §14).
	 *
	 * Unscheduling only cancels: Action Scheduler keeps the rows, and its groups table keeps the
	 * slug, so the leftover scan finds `perfacct` there. Three statements, however many actions.
	 */
	public static function delete_all(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Action Scheduler has no call that deletes a group; the table names are its own.
		$groups = $wpdb->prefix . 'actionscheduler_groups';
		if ( $groups !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $groups ) ) ) ) {
			return;
		}
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$logs    = $wpdb->prefix . 'actionscheduler_logs';
		$wpdb->query( $wpdb->prepare( "DELETE l FROM `{$logs}` l INNER JOIN `{$actions}` a ON a.action_id = l.action_id INNER JOIN `{$groups}` g ON g.group_id = a.group_id WHERE g.slug = %s", self::GROUP ) );
		$wpdb->query( $wpdb->prepare( "DELETE a FROM `{$actions}` a INNER JOIN `{$groups}` g ON g.group_id = a.group_id WHERE g.slug = %s", self::GROUP ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$groups}` WHERE slug = %s", self::GROUP ) );
		// phpcs:enable
	}

	/**
	 * Is an action for the hook waiting to run?
	 *
	 * Not as_has_scheduled_action(): that also counts an action that is running now, so a batch
	 * could never schedule its own successor (SPEC F4 Scheduling).
	 *
	 * @param string $hook Action hook.
	 */
	public static function pending( string $hook ): bool {
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		return array() !== $ids;
	}

	/**
	 * A job's stored progress; empty when it has none.
	 *
	 * @param string $job Job name, e.g. scan.
	 * @return array<string, mixed>
	 */
	public static function progress( string $job ): array {
		$jobs = Settings::state()['jobs'] ?? array();
		$p    = is_array( $jobs ) ? ( $jobs[ $job ] ?? array() ) : array();
		return is_array( $p ) ? $p : array();
	}

	/**
	 * Store a job's progress; null removes it.
	 *
	 * @param string                    $job Job name.
	 * @param array<string, mixed>|null $p   Progress.
	 */
	public static function set_progress( string $job, ?array $p ): void {
		$jobs = Settings::state()['jobs'] ?? array();
		$jobs = is_array( $jobs ) ? $jobs : array();
		if ( null === $p ) {
			unset( $jobs[ $job ] );
		} else {
			$jobs[ $job ] = $p;
		}
		Settings::update_state( array( 'jobs' => $jobs ) );
	}

	/**
	 * Have the seconds passed since the batch started?
	 *
	 * @param int $started Unix time the batch started.
	 * @param int $seconds Budget.
	 */
	public static function out_of_time( int $started, int $seconds ): bool {
		return Clock::now() - $started >= $seconds;
	}
}
