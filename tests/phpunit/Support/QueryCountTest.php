<?php
/**
 * Proves QueryCount counts what SPEC §10 counts: queries of ours, not WooCommerce's own.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Support;

use Performant\AccountingSync\Eligibility;
use Performant\AccountingSync\Vault;
use WP_UnitTestCase;

/**
 * Self-check of the per-caller query count the budget tests rely on.
 */
final class QueryCountTest extends WP_UnitTestCase {

	public function test_an_option_of_ours_read_by_our_code_counts_once(): void {
		Vault::save_tokens( array( 'access_token' => 'a' ) ); // Stored with autoload off, so reading it is a query.
		QueryCount::start();
		Vault::has_tokens();
		$ours = QueryCount::ours();
		$this->assertCount( 1, $ours, implode( "\n", array_column( $ours, 0 ) ) );
		$this->assertStringContainsString( Vault::TOKENS, $ours[0][0] );
	}

	public function test_an_order_loaded_by_woocommerce_for_our_code_counts_nothing(): void {
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$order = new \WC_Order();
		$order->save();
		QueryCount::start();
		Eligibility::order( $order->get_id() );
		global $wpdb;
		$all = array_column( (array) $wpdb->queries, 0 );
		$this->assertNotEmpty( preg_grep( '/(posts|wc_orders)/', $all ), 'The order should have been loaded from the database.' );
		foreach ( array_column( QueryCount::ours(), 0 ) as $sql ) {
			$this->assertDoesNotMatchRegularExpression( '/(posts|wc_orders|postmeta)/', $sql, 'WooCommerce\'s own order load must not count.' );
		}
	}

	public function test_start_hides_only_what_wordpress_loads_before_our_code(): void {
		$current = self::factory()->user->create();
		$other   = self::factory()->user->create();
		wp_set_current_user( $current );
		QueryCount::start();
		$this->assertSame( array(), QueryCount::ours(), 'Nothing of ours has run yet.' );
		get_user_meta( $current ); // Primed by start(): WordPress loads it before the route runs.
		$this->assertCount( 0, QueryCount::ours() );
		get_user_meta( $other ); // Not primed: a read of ours that still counts.
		$ours = QueryCount::ours();
		$this->assertCount( 1, $ours, implode( "\n", array_column( $ours, 0 ) ) );
	}
}
