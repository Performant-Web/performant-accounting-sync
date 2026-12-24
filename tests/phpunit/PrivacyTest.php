<?php
/**
 * Privacy tests: the contacts-map exporter and eraser, and the policy text (SPEC §13, CORE C13).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Contacts;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Privacy;
use Performant\AccountingSync\Settings;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Our own tables; core hook names.

/**
 * Covers Privacy and Contacts::email_hash().
 */
final class PrivacyTest extends WP_UnitTestCase {

	private const ORG_A = 'a0000000-0000-4000-8000-000000000001';
	private const ORG_B = 'b0000000-0000-4000-8000-000000000002';

	/**
	 * Outbound requests seen.
	 *
	 * @var int
	 */
	private int $requests = 0;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		Lifecycle::install();
		delete_option( Settings::STATE );
		$this->requests = 0;
		add_filter( 'pre_http_request', array( $this, 'count_request' ) );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'count_request' ) );
		$this->assertSame( 0, $this->requests, 'No outbound request' );
		delete_option( Settings::STATE );
		$this->drop();
		parent::tear_down();
	}

	/**
	 * Count and block an outbound request.
	 *
	 * @return \WP_Error
	 */
	public function count_request() {
		++$this->requests;
		return new \WP_Error( 'blocked', 'blocked' );
	}

	private function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::records_table() . '`' );
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		delete_option( 'perfacct_db_version' );
	}

	private function add_row( string $tenant, string $hash, string $contact, int $by_us = 1 ): void {
		global $wpdb;
		$wpdb->insert(
			Lifecycle::contacts_table(),
			array(
				'tenant_id'       => $tenant,
				'email_hash'      => $hash,
				'xero_contact_id' => $contact,
				'created_by_us'   => $by_us,
				'created_at'      => '2026-03-04 05:06:07',
			)
		);
	}

	private function count_rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::contacts_table() . '`' );
	}

	private function seed(): void {
		$ann   = Contacts::email_hash( 'Ann@Example.com ' );
		$other = Contacts::email_hash( 'bob@example.com' );
		$this->add_row( self::ORG_A, $ann, 'c1000000-0000-4000-8000-000000000001', 1 );
		$this->add_row( self::ORG_B, $ann, 'c2000000-0000-4000-8000-000000000002', 0 );
		$this->add_row( self::ORG_A, $other, 'c3000000-0000-4000-8000-000000000003' );
		$this->add_row( self::ORG_A, '', 'c4000000-0000-4000-8000-000000000004' );
		Settings::update_state( array( 'orgs_seen' => array( self::ORG_A => 'Ann Org Ltd' ) ) );
	}

	/**
	 * A data item's value by name.
	 *
	 * @param array<string, mixed> $item Exported item.
	 * @param string               $name Field name.
	 */
	private function field( array $item, string $name ): string {
		foreach ( $item['data'] as $pair ) {
			if ( $name === $pair['name'] ) {
				return (string) $pair['value'];
			}
		}
		return '';
	}

	public function test_email_hash_trims_and_lowercases(): void {
		$this->assertSame( hash( 'sha256', 'ann@example.com' ), Contacts::email_hash( ' Ann@Example.COM' ) );
	}

	public function test_registers_exporter_and_eraser(): void {
		Privacy::register();
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$this->assertSame( 'Accounting Sync: Xero contacts', $exporters[ Privacy::ID ]['exporter_friendly_name'] );
		$this->assertSame( 'Accounting Sync: Xero contacts', $erasers[ Privacy::ID ]['eraser_friendly_name'] );
		$this->assertNotFalse( has_action( 'admin_init', array( Privacy::class, 'policy_content' ) ) );
	}

	public function test_exporter_returns_the_email_rows_only(): void {
		$this->seed();
		$result = Privacy::export( 'ann@example.com', 1 );
		$this->assertTrue( $result['done'] );
		$this->assertCount( 2, $result['data'] );
		$first = $result['data'][0];
		$this->assertSame( 'perfacct-contacts', $first['group_id'] );
		$this->assertSame( 'Xero contacts linked to this email', $first['group_label'] );
		$this->assertMatchesRegularExpression( '/^perfacct-contact-\d+$/', $first['item_id'] );
		$this->assertSame( 'Ann Org Ltd', $this->field( $first, 'Xero organisation' ) );
		$this->assertSame( 'c1000000-0000-4000-8000-000000000001', $this->field( $first, 'Xero contact id' ) );
		$this->assertSame( 'Yes', $this->field( $first, 'Created in Xero by this plugin' ) );
		$this->assertSame( mysql2date( get_option( 'date_format' ), '2026-03-04 05:06:07' ), $this->field( $first, 'Linked on' ) );
		$second = $result['data'][1];
		$this->assertSame( self::ORG_B, $this->field( $second, 'Xero organisation' ) );
		$this->assertSame( 'No', $this->field( $second, 'Created in Xero by this plugin' ) );
	}

	public function test_exporter_pages_by_100(): void {
		$hash = Contacts::email_hash( 'ann@example.com' );
		for ( $i = 1; $i <= 101; $i++ ) {
			$this->add_row( sprintf( 'a0000000-0000-4000-8000-%012d', $i ), $hash, 'c1000000-0000-4000-8000-000000000001' );
		}
		$page1 = Privacy::export( 'ann@example.com', 1 );
		$this->assertCount( 100, $page1['data'] );
		$this->assertFalse( $page1['done'] );
		$page2 = Privacy::export( 'ann@example.com', 2 );
		$this->assertCount( 1, $page2['data'] );
		$this->assertTrue( $page2['done'] );
		$this->assertSame( sprintf( 'a0000000-0000-4000-8000-%012d', 101 ), $this->field( $page2['data'][0], 'Xero organisation' ) );
	}

	public function test_eraser_deletes_only_the_email_rows(): void {
		$this->seed();
		$result = Privacy::erase( 'ann@example.com', 1 );
		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertSame( array( "Accounting Sync never deletes anything in Xero. Erase this person's contact in Xero itself." ), $result['messages'] );
		$this->assertTrue( $result['done'] );
		$this->assertSame( 2, $this->count_rows() );
		$this->assertNotSame( '', Contacts::shared_mapped( self::ORG_A ) );

		$again = Privacy::erase( 'ann@example.com', 1 );
		$this->assertFalse( $again['items_removed'] );
		$this->assertSame( array(), $again['messages'] );
		$this->assertTrue( $again['done'] );
	}

	public function test_invalid_email_gives_nothing(): void {
		$this->seed();
		$this->assertSame( array(), Privacy::export( '', 1 )['data'] );
		$this->assertFalse( Privacy::erase( 'not-an-email', 1 )['items_removed'] );
		$this->assertSame( 4, $this->count_rows() );
	}

	public function test_missing_table_is_quiet(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::contacts_table() . '`' );
		$notices = array();
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function ( $errno, $message ) use ( &$notices ) {
				$notices[] = $message;
				return true;
			}
		);
		$suppress = $wpdb->suppress_errors( false );
		$show     = $wpdb->show_errors( false );
		$before   = $wpdb->last_error;
		try {
			$export = Privacy::export( 'ann@example.com', 1 );
			$erase  = Privacy::erase( 'ann@example.com', 1 );
		} finally {
			restore_error_handler();
			$wpdb->suppress_errors( $suppress );
			$wpdb->show_errors( $show );
		}
		$this->assertSame( array(), $export['data'] );
		$this->assertTrue( $export['done'] );
		$this->assertFalse( $erase['items_removed'] );
		$this->assertTrue( $erase['done'] );
		$this->assertSame( array(), $notices );
		$this->assertSame( $before, $wpdb->last_error, 'No query ran against the missing table' );
	}

	public function test_policy_text_is_suggested(): void {
		if ( ! class_exists( 'WP_Privacy_Policy_Content' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		}
		set_current_screen( 'dashboard' );
		// Run as WordPress would, during admin_init, without firing every other admin_init callback.
		$GLOBALS['wp_current_filter'][] = 'admin_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
		try {
			Privacy::policy_content();
		} finally {
			array_pop( $GLOBALS['wp_current_filter'] );
			set_current_screen( 'front' );
		}
		$found = '';
		foreach ( \WP_Privacy_Policy_Content::get_suggested_policy_text() as $entry ) {
			if ( 'Performant Accounting Sync for WooCommerce' === $entry['plugin_name'] ) {
				$found = $entry['policy_text'];
			}
		}
		$this->assertStringContainsString( 'Xero', $found );
		$this->assertStringContainsString( 'never deletes anything there', $found );
	}
}
