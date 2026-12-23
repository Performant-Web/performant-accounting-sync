<?php
/**
 * Status tests: the header's connection lines (SPEC F5 lines 1 to 4, 9 and 10).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Status;
use Performant\AccountingSync\Vault;
use WP_UnitTestCase;

/**
 * Covers Status::header().
 */
final class StatusTest extends WP_UnitTestCase {

	private const TENANT = '11111111-1111-4111-8111-111111111111';

	public function set_up(): void {
		parent::set_up();
		Vault::forget();
		delete_option( Settings::STATE );
		delete_option( Settings::CACHE );
		Settings::set_sync_on( false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		Vault::forget();
		Clock::reset();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Connected to the lab's organisation, with the lists read or not.
	 *
	 * @param bool $lists Whether the lists were read.
	 */
	private function connect( bool $lists = true ): void {
		Vault::save_tokens(
			array(
				'access_token'  => 'a',
				'refresh_token' => 'r',
				'expires_at'    => time() + 1800,
			)
		);
		Settings::update_state(
			array(
				'tenant_id'   => self::TENANT,
				'tenant_name' => 'Lab Store Ltd',
				'siteurl'     => get_option( 'siteurl' ),
			)
		);
		if ( $lists ) {
			Settings::update_cache(
				array(
					'lists' => array(
						'tenant_id' => self::TENANT,
						'read_at'   => '2026-12-01 10:00:00',
					),
				)
			);
		}
	}

	/**
	 * Assert the line, colour and text.
	 *
	 * @param int                                       $line   Expected line.
	 * @param string                                    $colour Expected colour.
	 * @param string                                    $text   Expected text, or its start.
	 * @param array{line:int,colour:string,text:string} $header The header.
	 */
	private function assertLine( int $line, string $colour, string $text, array $header ): void {
		$this->assertSame( $line, $header['line'] );
		$this->assertSame( $colour, $header['colour'] );
		$this->assertStringStartsWith( $text, $header['text'] );
	}

	public function test_line_1_table_missing(): void {
		$this->assertLine( 1, 'red', "The plugin's table could not be created: Disk full", Status::header( 'Disk full' ) );
	}

	public function test_line_2_connection_refused(): void {
		$this->connect();
		Settings::update_state( array( 'connection_error' => 'Xero refused to renew the connection' ) );
		$this->assertLine( 2, 'red', "Xero no longer accepts this site's connection (Xero refused to renew the connection). Disconnect, then connect again.", Status::header() );
	}

	public function test_line_3_address_changed_notes_the_time_once(): void {
		$this->connect();
		Settings::update_state( array( 'siteurl' => 'https://old.example' ) );
		$this->assertLine( 3, 'red', "This site's address changed since it connected to Xero.", Status::header() );
		$noticed = (int) Settings::state()['address_changed_at'];
		$this->assertGreaterThan( 0, $noticed );
		Settings::update_state( array( 'address_changed_at' => 1000 ) );
		$this->assertStringContainsString( (string) wp_date( get_option( 'date_format' ), 1000 ), Status::header()['text'] );
	}

	/**
	 * SyncJob writes address_changed_at as a UTC MySQL string; line 3 must show that date, not 1970.
	 */
	public function test_line_3_reads_the_mysql_time_sync_job_writes(): void {
		$this->connect();
		Settings::update_state(
			array(
				'siteurl'            => 'https://old.example',
				'address_changed_at' => '2026-12-01 10:00:00',
			)
		);
		$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( '2026-12-01 10:00:00 UTC' ) );
		$text = Status::header()['text'];
		$this->assertStringContainsString( (string) $when, $text );
		$this->assertStringNotContainsString( '1970', $text );
	}

	/**
	 * A change noticed now is stored as the MySQL string, once; later visits keep the first time.
	 */
	public function test_line_3_stores_the_noticed_time_as_mysql_once(): void {
		$this->connect();
		Settings::update_state( array( 'siteurl' => 'https://old.example' ) );
		Clock::set_offset( 0 );
		$before = Clock::mysql();
		Status::header();
		$after  = Clock::mysql();
		$stored = (string) Settings::state()['address_changed_at'];
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $stored );
		$this->assertGreaterThanOrEqual( 0, strcmp( $stored, $before ) );
		$this->assertLessThanOrEqual( 0, strcmp( $stored, $after ) );
		Clock::set_offset( 3600 );
		Status::header();
		$this->assertSame( $stored, Settings::state()['address_changed_at'] );
	}

	public function test_line_4_secrets_unreadable(): void {
		Settings::update_state( array( 'secrets_unreadable' => true ) );
		$this->assertLine( 4, 'red', 'The saved Xero details can no longer be read on this site. Enter the client id and secret again, then Connect.', Status::header() );
	}

	public function test_line_9_not_connected(): void {
		$this->assertLine( 9, 'grey', 'Not connected. Connect your Xero app to start.', Status::header() );
	}

	public function test_line_9_choice_pending(): void {
		set_transient( 'perfacct_orgs_' . get_current_user_id(), array( self::TENANT => array( 'name' => 'Lab Store Ltd', 'connection' => 'c' ) ), 600 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertLine( 9, 'grey', 'Choose an organisation on the Connection tab.', Status::header() );
	}

	public function test_line_9_lists_unread(): void {
		$this->connect( false );
		$this->assertLine( 9, 'grey', "Couldn't read from Xero. Press Refresh from Xero.", Status::header() );
	}

	public function test_line_10_connected_sync_off(): void {
		$this->connect();
		$this->assertLine( 10, 'grey', 'Connected to Lab Store Ltd. Syncing is off: map, preview and switch it on.', Status::header() );
	}

	public function test_the_higher_line_wins(): void {
		$this->connect();
		Settings::update_state(
			array(
				'connection_error'   => 'refused',
				'siteurl'            => 'https://old.example',
				'secrets_unreadable' => true,
			)
		);
		$this->assertSame( 1, Status::header( 'error' )['line'], '1 over 2' );
		$this->assertSame( 2, Status::header()['line'], '2 over 3' );
		Settings::update_state( array( 'connection_error' => '' ) );
		$this->assertSame( 3, Status::header()['line'], '3 over 4' );
		Settings::update_state( array( 'siteurl' => get_option( 'siteurl' ) ) );
		Vault::delete_tokens();
		$this->assertSame( 4, Status::header()['line'], '4 over 9' );
	}
}
