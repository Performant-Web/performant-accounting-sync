<?php
/**
 * Status tests: the header's connection lines (SPEC F5 lines 1 to 4, 9 and 10).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Admin\RecordView;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Status;
use Performant\AccountingSync\Vault;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own table.

/**
 * Covers Status::header().
 */
final class StatusTest extends WP_UnitTestCase {

	private const TENANT = '11111111-1111-4111-8111-111111111111';

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		Lifecycle::install();
		Vault::forget();
		delete_option( Settings::STATE );
		delete_option( Settings::CACHE );
		Settings::set_sync_on( false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
	}

	public function tear_down(): void {
		$this->drop();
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

	public function test_line_5_daily_limit(): void {
		$this->connect();
		Settings::update_state(
			array(
				'pause_until'  => Clock::mysql( Clock::now() + 3600 ),
				'pause_reason' => 'day',
			)
		);
		$this->assertLine( 5, 'amber', "Xero's daily limit for this connection is used up. Sending resumes at ", Status::header() );
		Settings::update_state( array( 'pause_reason' => '' ) );
		$this->assertNotSame( 5, Status::header()['line'] );
	}

	public function test_line_6_ledger_full_with_and_without_unrecorded_since(): void {
		$this->connect();
		add_filter( 'perfacct_max_records', static fn() => 0 );
		$this->assertLine( 6, 'amber', 'The ledger is full (0 records). Sending has stopped. Remove old records on the Settings tab.', Status::header() );
		$this->assertStringNotContainsString( 'not being recorded', Status::header()['text'] );
		Settings::update_state( array( 'unrecorded_since' => '2026-12-01 10:00:00' ) );
		$this->assertStringContainsString( 'are not being recorded; after Remove old records, press Find past orders and refunds.', Status::header()['text'] );
		remove_all_filters( 'perfacct_max_records' );
	}

	public function test_line_5_wins_over_6_and_6_over_8(): void {
		$this->connect();
		add_filter( 'perfacct_max_records', static fn() => 0 );
		$this->insert( 'failed' );
		$this->assertSame( 6, Status::header()['line'] );
		Settings::update_state(
			array(
				'pause_until'  => Clock::mysql( Clock::now() + 3600 ),
				'pause_reason' => 'day',
			)
		);
		$this->assertSame( 5, Status::header()['line'] );
		remove_all_filters( 'perfacct_max_records' );
	}

	public function test_line_8_each_kind_and_the_contacts_cap(): void {
		$this->connect();
		$this->insert( 'failed' );
		$this->insert( 'needs_mapping' );
		$this->insert( 'needs_check' );
		$this->insert( 'needs_manual' );
		$this->insert( 'created', array( 'wc_change' => 'total' ) );
		Settings::update_state( array( 'contacts_capped' => 2 ) );
		$this->assertLine( 8, 'amber', '5 need attention: 1 Failed, 1 Needs mapping, 1 Needs checking, 1 Needs a hand entry, 1 changed after sending, 2 orders used the shared contact (contacts list full, or no billing email)', Status::header() );
	}

	public function test_line_8_counts_a_failed_record_with_a_change_once(): void {
		global $wpdb;
		$this->connect();
		$this->insert( 'failed', array( 'wc_change' => 'total' ) );
		$this->insert( 'created', array( 'wc_change' => 'total' ) );
		$before = $wpdb->num_queries;
		$line   = Status::header();
		$this->assertLessThanOrEqual( 2, $wpdb->num_queries - $before );
		$this->assertLine( 8, 'amber', '2 need attention: 1 Failed, 2 changed after sending', $line );
	}

	public function test_xero_url_uses_the_short_code_when_there_is_one(): void {
		$id     = '11111111-2222-4333-8444-555555555555';
		$direct = RecordView::xero_url( $this->row( 'created', array( 'xero_id' => $id ) ) );
		$this->assertSame( 'https://go.xero.com/AccountsReceivable/View.aspx?InvoiceID=' . $id, $direct );
		Settings::update_cache( array( 'lists' => array( 'organisation' => array( 'short_code' => '!ABC12' ) ) ) );
		$invoice = RecordView::xero_url( $this->row( 'created', array( 'xero_id' => $id ) ) );
		$credit  = RecordView::xero_url(
			$this->row(
				'created',
				array(
					'xero_id'  => $id,
					'doc_type' => 'refund',
				)
			)
		);
		$this->assertSame( 'https://go.xero.com/organisationlogin/default.aspx?shortcode=%21ABC12&redirecturl=' . rawurlencode( '/AccountsReceivable/View.aspx?InvoiceID=' . $id ), $invoice );
		$this->assertSame( 'https://go.xero.com/organisationlogin/default.aspx?shortcode=%21ABC12&redirecturl=' . rawurlencode( '/AccountsReceivable/ViewCreditNote.aspx?creditNoteID=' . $id ), $credit );
	}

	public function test_line_8_over_9_and_line_7_over_8(): void {
		$this->connect( false );
		$this->insert( 'failed' );
		$this->assertSame( 8, Status::header()['line'] );
		$this->connect();
		Settings::set_sync_on( true );
		$this->insert( 'waiting' );
		$this->assertSame( 7, Status::header()['line'] );
	}

	public function test_line_11_counts_and_last_run_in_at_most_two_queries(): void {
		global $wpdb;
		$this->connect();
		Settings::set_sync_on( true );
		Settings::update( array( 'confirmed_hash' => Mapping::hash() ) );
		$this->insert( 'created' );
		$this->insert( 'found_existing' );
		$this->insert( 'waiting' );
		$wpdb->queries = array();
		$header        = Status::header();
		$this->assertLine( 11, 'green', 'Sending to Lab Store Ltd as drafts. 2 in Xero, 1 waiting. Last run not yet.', $header );
		$mine = array_filter( $wpdb->queries, static fn( $q ) => false !== strpos( (string) $q[0], 'perfacct_records' ) );
		$this->assertLessThanOrEqual( 2, count( $mine ) );
	}

	public function test_record_view_gives_each_label(): void {
		$labels = array(
			'waiting'          => 'Waiting',
			'waiting_order'    => 'Waiting for the order',
			'needs_mapping'    => 'Needs mapping',
			'sending'          => 'Sending',
			'needs_check'      => 'Needs checking',
			'created'          => 'In Xero (draft)',
			'created_mismatch' => 'In Xero, total differs',
			'found_existing'   => 'Already in Xero',
			'failed'           => 'Failed',
			'needs_manual'     => 'Needs a hand entry',
			'skipped'          => 'Not sent',
			'handled'          => 'Handled outside',
		);
		foreach ( $labels as $status => $label ) {
			$this->assertSame( $label, RecordView::record_view( $this->row( $status ) )['label'] );
		}
	}

	public function test_record_view_fixes(): void {
		$this->assertSame( 'Xero says no', RecordView::record_view( $this->row( 'failed', array( 'message' => 'Xero says no' ) ) )['fix'] );
		$this->assertSame( 'Look in Xero for ref-1.', RecordView::record_view( $this->row( 'needs_check' ) )['fix'] );
		$this->assertSame( 'Xero shows 9.0000, the document is 10.0000. Correct the draft in Xero, then Mark resolved.', RecordView::record_view( $this->row( 'created_mismatch', array( 'xero_total' => '9.0000' ) ) )['fix'] );
		$this->assertSame( 'Sent after order 7 is recorded and in Xero.', RecordView::record_view( $this->row( 'waiting_order', array( 'order_id' => 7 ) ) )['fix'] );
		$this->assertSame( 'created before the start date', RecordView::record_view( $this->row( 'skipped', array( 'reason' => 'before_start' ) ) )['fix'] );
		$this->assertSame( 'Create this entry in Xero by hand, then Mark handled. (the total is 0)', RecordView::record_view( $this->row( 'needs_manual', array( 'reason' => 'zero_total' ) ) )['fix'] );
		$view = RecordView::record_view( $this->row( 'created', array( 'xero_id' => '11111111-2222-4333-8444-555555555555' ) ) );
		$this->assertSame( 'Open in Xero', $view['link']['text'] );
		$this->assertStringStartsWith( 'https://go.xero.com/', $view['link']['url'] );
	}

	/**
	 * A ledger row as an array.
	 *
	 * @param string               $status Status.
	 * @param array<string, mixed> $extra  Columns.
	 * @return array<string, mixed>
	 */
	private function row( string $status, array $extra = array() ): array {
		return $extra + array(
			'tenant_id'    => self::TENANT,
			'doc_type'     => 'order',
			'order_id'     => 1,
			'reference'    => 'ref-1',
			'status'       => $status,
			'reason'       => null,
			'message'      => null,
			'wc_total'     => '10.0000',
			'xero_total'   => null,
			'xero_id'      => null,
			'lookup_first' => 0,
			'handled_by'   => null,
			'updated_at'   => '2026-12-01 10:00:00',
		);
	}

	/**
	 * Insert a record of the connected tenant.
	 *
	 * @param string               $status Status.
	 * @param array<string, mixed> $extra  Columns.
	 */
	private function insert( string $status, array $extra = array() ): void {
		global $wpdb;
		static $n = 0;
		++$n;
		$wpdb->insert(
			Lifecycle::records_table(),
			$extra + array(
				'tenant_id'  => self::TENANT,
				'doc_type'   => 'order',
				'doc_id'     => $n,
				'order_id'   => $n,
				'doc_number' => (string) $n,
				'doc_date'   => gmdate( 'Y-m-d H:i:s' ),
				'wc_total'   => '10.0000',
				'currency'   => 'CAD',
				'reference'  => 'r' . $n . '-' . wp_rand(),
				'status'     => $status,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}
}
