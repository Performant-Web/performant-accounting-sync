<?php
/**
 * The Accounting box on the order screen (SPEC F5).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Admin\OrderBox;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Vault;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own table.

/**
 * Covers Admin\OrderBox.
 */
final class OrderBoxTest extends WP_UnitTestCase {

	private const TENANT = 't1';

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop();
		Lifecycle::install();
		delete_option( Settings::STATE );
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
				'orgs_seen'   => array( self::TENANT => 'Lab Store Ltd' ),
			)
		);
		unset( $GLOBALS['wp_meta_boxes'] );
	}

	public function tear_down(): void {
		$this->drop();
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

	private function user( string $role, bool $cap = true ): void {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		if ( $cap ) {
			get_user_by( 'id', $id )->add_cap( 'manage_woocommerce' );
		}
				wp_set_current_user( $id );
	}

	/**
	 * Insert a record for order 77.
	 *
	 * @param string               $status Status.
	 * @param array<string, mixed> $extra  Other columns.
	 */
	private function record( string $status, array $extra = array() ): void {
		global $wpdb;
		$wpdb->insert(
			Lifecycle::records_table(),
			$extra + array(
				'tenant_id'  => self::TENANT,
				'doc_type'   => 'order',
				'doc_id'     => 77,
				'order_id'   => 77,
				'doc_number' => '77',
				'doc_date'   => gmdate( 'Y-m-d H:i:s' ),
				'wc_total'   => '10.0000',
				'currency'   => 'CAD',
				'reference'  => 'ref-77',
				'status'     => $status,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	private function html(): string {
		ob_start();
		OrderBox::render( (object) array( 'ID' => 77 ) );
		return (string) ob_get_clean();
	}

	/**
	 * Whether the box is registered for a storage mode.
	 *
	 * @param string $screen Screen id.
	 */
	private function registered( string $screen ): bool {
		unset( $GLOBALS['wp_meta_boxes'] );
		OrderBox::add();
		$boxes = $GLOBALS['wp_meta_boxes'] ?? array();
		// Multisite's network admin suffixes the screen id, so look for the box under the screen's id, with or without it.
		return isset( $boxes[ $screen ]['side']['default'][ OrderBox::ID ] ) || isset( $boxes[ $screen . '-network' ]['side']['default'][ OrderBox::ID ] );
	}

	/**
	 * Both storage modes.
	 *
	 * @return array<string, array{0:string}>
	 */
	public static function storage(): array {
		return array(
			'hpos'  => array( 'yes' ),
			'posts' => array( 'no' ),
		);
	}

	/**
	 * Registered for the right users on each storage mode.
	 *
	 * @dataProvider storage
	 * @param string $hpos Whether HPOS is on.
	 */
	public function test_registered_for_the_right_screen_and_users( string $hpos ): void {
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos );
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		$this->user( 'administrator' );
		$this->assertTrue( $this->registered( $screen ) );
		$this->user( 'shop_manager' );
		$this->assertTrue( $this->registered( $screen ) );
		$this->user( 'subscriber', false );
		$this->assertFalse( $this->registered( $screen ) );
		$this->user( 'administrator' );
		add_filter( 'perfacct_capability', static fn() => 'does_not_exist' );
		$this->assertFalse( $this->registered( $screen ) );
	}

	public function test_created_failed_and_needs_check_texts(): void {
		$uuid = '123e4567-e89b-12d3-a456-426614174000';
		$this->record(
			'created',
			array(
				'xero_number' => 'INV-0042',
				'xero_id'     => $uuid,
			)
		);
		$html = $this->html();
		$this->assertStringContainsString( 'In Xero (draft)', $html );
		$this->assertStringContainsString( '>INV-0042</a>', $html );
		$this->assertStringContainsString( $uuid, $html );
		$this->drop();
		Lifecycle::install();
		$this->record( 'failed', array( 'message' => 'Account code 999 is not valid' ) );
		$this->assertStringContainsString( 'Failed', $this->html() );
		$this->assertStringContainsString( 'Account code 999 is not valid', $this->html() );
		$this->drop();
		Lifecycle::install();
		$this->record( 'needs_check' );
		$this->assertStringContainsString( 'Look in Xero for ref-77.', $this->html() );
	}

	public function test_empty_state(): void {
		$this->assertStringContainsString( 'Not sent to Xero. Orders are recorded when they reach', $this->html() );
		Vault::forget();
		$this->assertStringContainsString( 'Not connected to Xero.', $this->html() );
	}

	public function test_one_query_of_ours_and_no_assets(): void {
		$this->record( 'failed', array( 'message' => 'x' ) );
		$this->html(); // Warm the caches.
		$count  = 0;
		$filter = static function ( $query ) use ( &$count ) {
			if ( false !== strpos( (string) $query, Lifecycle::records_table() ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $filter );
		$this->html();
		remove_filter( 'query', $filter );
		$this->assertSame( 1, $count );
		$this->assertSame( array(), wp_scripts()->queue );
		$this->assertSame( array(), wp_styles()->queue );
	}
}
