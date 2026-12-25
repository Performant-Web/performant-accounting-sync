<?php
/**
 * The Settings tab and POST /settings (SPEC F7).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Admin\Screen;
use Performant\AccountingSync\Contacts;
use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Vault;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own tables.

/**
 * Covers Admin\SettingsTab through Screen::render() and the route.
 */
final class SettingsTabTest extends WP_UnitTestCase {

	private const TENANT = 'b0000000-0000-4000-8000-000000000001';

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		Lifecycle::install();
		delete_option( Settings::OPTION );
		delete_option( Settings::KEEP_DATA );
		delete_option( Settings::STATE );
		Clock::reset();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $admin )->add_cap( 'manage_woocommerce' );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
	}

	public function tear_down() {
		$this->drop();
		Clock::reset();
		Vault::forget();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
	}

	/**
	 * POST /settings.
	 *
	 * @param array<string, mixed> $body JSON body.
	 */
	private function post( array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/performant-accounting/v1/settings' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	private function confirm(): void {
		Settings::update( array( 'confirmed_at' => '2026-01-01 00:00:00' ) );
		Settings::update( array( 'confirmed_hash' => Mapping::hash() ) );
	}

	/**
	 * A shared-contact row of the contacts map.
	 *
	 * @return array<string, mixed>
	 */
	private function shared_row(): array {
		return array(
			'tenant_id'       => self::TENANT,
			'email_hash'      => '',
			'xero_contact_id' => 'c1',
			'created_by_us'   => 1,
			'created_at'      => gmdate( 'Y-m-d H:i:s' ),
		);
	}

	private function field( WP_REST_Response $response ): string {
		return (string) ( $response->get_data()['data']['field'] ?? '' );
	}

	private function days_ago( int $days ): string {
		return wp_date( 'Y-m-d', Clock::now() - $days * DAY_IN_SECONDS );
	}

	public function test_start_date_30_days_back_saves_and_31_does_not(): void {
		$bad = $this->post( array( 'start_date' => $this->days_ago( 31 ) ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'start_date', $this->field( $bad ) );
		$this->assertSame( 200, $this->post( array( 'start_date' => $this->days_ago( 30 ) ) )->get_status() );
		$this->assertSame( $this->days_ago( 30 ), Settings::get()['start_date'] );
	}

	public function test_contact_mode_saves_and_clears_the_confirmation_and_bogus_is_refused(): void {
		$this->confirm();
		$res = $this->post( array( 'contact_mode' => 'per_customer' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'per_customer', Settings::get()['contact_mode'] );
		$this->assertSame( '', Settings::get()['confirmed_hash'] );
		$bad = $this->post( array( 'contact_mode' => 'bogus' ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'contact_mode', $this->field( $bad ) );
	}

	public function test_a_future_start_date_is_refused(): void {
		$bad = $this->post( array( 'start_date' => $this->days_ago( -1 ) ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'start_date', $this->field( $bad ) );
	}

	public function test_an_unchanged_old_date_is_not_checked_again(): void {
		$old = $this->days_ago( 90 );
		Settings::update( array( 'start_date' => $old ) );
		$body                   = array( 'start_date' => $old );
		$body['trigger_status'] = 'processing';
		$this->assertSame( 200, $this->post( $body )->get_status() );
		$this->assertSame( 'processing', Settings::get()['trigger_status'] );
	}

	public function test_a_date_before_removed_before_or_an_emptied_date_is_refused(): void {
		$day = $this->days_ago( 5 );
		Settings::update( array( 'start_date' => $day ) );
		Settings::update( array( 'removed_before' => $day ) );
		$this->assertSame( 400, $this->post( array( 'start_date' => $this->days_ago( 6 ) ) )->get_status() );
		$this->assertSame( 400, $this->post( array( 'start_date' => '' ) )->get_status() );
	}

	public function test_trigger_status_is_checked_and_does_not_clear_the_confirmation(): void {
		$this->confirm();
		$bad = $this->post( array( 'trigger_status' => 'on-hold' ) );
		$this->assertSame( 'trigger_status', $this->field( $bad ) );
		$ok = $this->post( array( 'trigger_status' => 'processing' ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertFalse( $ok->get_data()['confirmation_cleared'] );
		$this->assertTrue( Mapping::confirmed() );
	}

	public function test_a_new_shared_name_clears_the_confirmation_and_the_shared_row(): void {
		global $wpdb;
		Vault::save_tokens( array( 'access_token' => 'a' ) );
		Settings::update_state( array( 'tenant_id' => self::TENANT ) );
		$this->confirm();
		$wpdb->insert( Lifecycle::contacts_table(), $this->shared_row() );
		$rows = static fn() => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::contacts_table() . '`' );

		$same = $this->post( array( 'shared_contact_name' => Settings::get()['shared_contact_name'] ) );
		$this->assertFalse( $same->get_data()['confirmation_cleared'] );
		$this->assertTrue( Mapping::confirmed() );
		$this->assertSame( 1, $rows() );

		$new = $this->post( array( 'shared_contact_name' => 'Shop sales' ) );
		$this->assertTrue( $new->get_data()['confirmation_cleared'] );
		$this->assertFalse( Mapping::confirmed() );
		$this->assertSame( 0, $rows() );
		$this->assertSame( 'Shop sales', Settings::get()['shared_contact_name'] );
	}

	public function test_a_name_of_0_or_101_characters_is_refused(): void {
		foreach ( array( '', str_repeat( 'a', 101 ) ) as $name ) {
			$this->assertSame( 'shared_contact_name', $this->field( $this->post( array( 'shared_contact_name' => $name ) ) ) );
		}
	}

	public function test_keep_data(): void {
		$this->assertFalse( Settings::keep_data() );
		$this->post( array( 'keep_data' => true ) );
		$this->assertTrue( Settings::keep_data() );
		$this->post( array( 'keep_data' => '0' ) );
		$this->assertFalse( Settings::keep_data() );
	}

	public function test_the_route_refuses_a_subscriber_and_a_visitor(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->post( array( 'keep_data' => true ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->post( array( 'keep_data' => true ) )->get_status() );
		$this->assertFalse( Settings::keep_data() );
	}

	public function test_the_tab_shows_the_four_fields_and_what_is_sent(): void {
		$_GET['tab'] = 'settings';
		ob_start();
		Screen::render();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		foreach ( array( 'name="trigger_status"', 'type="date"', 'name="shared_contact_name"', 'name="keep_data"', 'Sent: the shared contact&#039;s name, once;' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html );
		}
	}

	public function test_the_copy_button_carries_its_translatable_copied_text(): void {
		$_GET['tab'] = 'settings';
		ob_start();
		Screen::render();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		$this->assertStringContainsString( 'data-perfacct-copied-text="Copied."', $html );
	}

	public function test_the_tab_shows_check_before_sending_and_its_help(): void {
		$_GET['tab'] = 'settings';
		ob_start();
		Screen::render();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		$this->assertStringContainsString( 'data-perfacct-action="POST /check-before-sending"', $html );
		$this->assertStringContainsString( '>Check before sending</button>', $html );
		$this->assertStringContainsString( 'After restoring a database backup, press this: every document not yet in Xero is looked up there before it is sent.', $html );
	}

	public function test_the_tab_shows_the_backfill_button_and_progress_replaces_it(): void {
		$_GET['tab'] = 'settings';
		Settings::update_state( array( 'jobs' => null ) );
		ob_start();
		Screen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'data-perfacct-action="POST /backfill"', $html );
		$this->assertStringContainsString( '>Find past orders and refunds</button>', $html );
		$this->assertStringContainsString( 'that have no record yet, for example from while the plugin was off.', $html );

		Settings::update_state(
			array(
				'jobs' => array(
					'backfill' => array(
						'status' => 'running',
						'done'   => 200,
						'total'  => 450,
					),
				),
			)
		);
		ob_start();
		Screen::render();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		$this->assertStringNotContainsString( 'data-perfacct-action="POST /backfill"', $html );
		$this->assertStringContainsString( 'Checked 200 of 450 documents', $html );
	}

	public function test_remove_old_records_shows_the_count_or_the_no_records_text(): void {
		Clock::set_offset( (int) strtotime( '2026-12-24 12:00:00 UTC' ) - time() );
		Vault::save_tokens( array( 'access_token' => 'a' ) );
		Settings::update_state( array( 'tenant_id' => self::TENANT ) );
		ob_start();
		\Performant\AccountingSync\Admin\SettingsTab::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'No records are old enough to remove.', $html );
		$this->assertStringNotContainsString( '/records/cleanup', $html );
		\Performant\AccountingSync\Ledger::insert(
			array(
				'tenant_id'  => self::TENANT,
				'doc_type'   => 'order',
				'doc_id'     => 9,
				'order_id'   => 9,
				'doc_number' => '9',
				'doc_date'   => '2025-01-01 00:00:00',
				'wc_total'   => '1.00',
				'currency'   => 'GBP',
				'reference'  => 'WC-9',
				'status'     => 'created',
			)
		);
		ob_start();
		\Performant\AccountingSync\Admin\SettingsTab::render();
		$html = (string) ob_get_clean();
		$date = wp_date( (string) get_option( 'date_format' ), (int) strtotime( \Performant\AccountingSync\Ledger::cutoff() . ' UTC' ) );
		$this->assertStringContainsString( 'data-perfacct-confirm="Remove 1 record dated before ' . esc_attr( $date ) . '?', $html );
	}
}
