<?php
/**
 * Watcher tests: recording, re-evaluation, wc_change and the site-address stop.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Watcher;
use Performant\AccountingSync\Tests\Builder\BuilderCase;

require_once __DIR__ . '/Builder/BuilderCase.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own table.

/**
 * Covers Watcher through real order saves, with the lab lists cached (base currency CAD).
 */
class WatcherTest extends BuilderCase {

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		// DDL commits the test transaction, which would leak orders: create the table only when it is missing.
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Lifecycle::records_table() ) ) ) {
			Lifecycle::install();
			$wpdb->query( 'START TRANSACTION' );
		}
		// A fresh install on posts storage has no HPOS tables; the HPOS cases need them.
		$sync = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class );
		if ( ! $sync->check_orders_table_exists() ) {
			$sync->create_database_tables();
			// DDL commits the test transaction: start a new one so parent::tear_down() rolls the test's rows back.
			$wpdb->query( 'START TRANSACTION' );
		}
		$wpdb->query( 'DELETE FROM `' . Lifecycle::records_table() . '`' );
		// Items left committed by earlier DDL would join a new order that reuses their id.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_order_items" );
		$lists                 = (array) Settings::cache()['lists'];
		$lists['organisation'] = array(
			'name'          => 'Lab Co',
			'base_currency' => 'CAD',
		);
		Settings::update_cache( array( 'lists' => $lists ) );
		Settings::update_state(
			array(
				'tenant_id' => 't1',
				'siteurl'   => get_option( 'siteurl' ),
			)
		);
		Settings::set_sync_on( true );
		as_unschedule_all_actions( Runner::SYNC_HOOK, null, Runner::GROUP );
	}

	/**
	 * Order #1001 of the Eligibility tests: a mug line and taxed shipping, totals equal.
	 *
	 * @param string $status   Status.
	 * @param string $currency Currency.
	 */
	private function make( string $status = 'completed', string $currency = 'CAD' ): \WC_Order {
		$ship = new \WC_Order_Item_Shipping();
		$ship->set_method_title( 'Flat rate' );
		$ship->set_total( '10.00' );
		$ship->set_taxes( array( 'total' => array( 4 => '1.30' ) ) );
		$order = $this->order( array( $this->product_item( 'Blue Mug', 3, '36', array( 4 => '4.68' ) ), $ship ), '4.68', '51.98' );
		$order->set_shipping_tax( '1.30' );
		$order->set_currency( $currency );
		$order->set_status( $status );
		$order->save();
		Watcher::forget_new();
		return $order;
	}

	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'count_query' ) );
		parent::tear_down();
	}

	/**
	 * Order storage: HPOS on and off (SPEC §11).
	 *
	 * @return array<string, array{bool}>
	 */
	public static function storage(): array {
		return array(
			'hpos'  => array( true ),
			'posts' => array( false ),
		);
	}

	private function use_hpos( bool $on ): void {
		// A filter, not update_option: WooCommerce's handlers for that option would commit the test transaction.
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', static fn() => $on ? 'yes' : 'no' );
		add_filter( 'pre_option_woocommerce_custom_orders_table_data_sync_enabled', static fn() => 'no' );
		add_filter( 'pre_option_woocommerce_custom_orders_table_created', static fn() => 'yes' );
		$this->assertSame( $on, \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	/**
	 * Queries whose caller (the frame that called $wpdb) is in the plugin's src/.
	 *
	 * @var int
	 */
	private int $ours = 0;

	/**
	 * The query filter: count the query when our code called $wpdb.
	 *
	 * @param string $query SQL.
	 */
	public function count_query( $query ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- The per-caller query counter.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$file = $frame['file'] ?? '';
			if ( '' === $file || str_ends_with( $file, 'class-wpdb.php' ) || str_contains( $file, '/wp-includes/class-wp-hook.php' ) || str_contains( $file, '/wp-includes/plugin.php' ) || __FILE__ === $file ) {
				continue;
			}
			if ( str_starts_with( $file, dirname( PERFACCT_FILE ) . '/src/' ) ) {
				++$this->ours;
			}
			break;
		}
		return $query;
	}

	private function count_ours(): void {
		$this->ours = 0;
		add_filter( 'query', array( $this, 'count_query' ) );
	}

	private function counted(): int {
		remove_filter( 'query', array( $this, 'count_query' ) );
		return $this->ours;
	}

	private function trash( \WC_Order $order ): void {
		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$id = $order->get_id();
			$order->delete( false );
			// WC_Order::delete() sets the object's id to 0, even for the trash.
			$order->set_id( $id );
		} else {
			// The classic order list's path: wp_trash_post alone, without woocommerce_trash_order.
			wp_trash_post( $order->get_id() );
		}
	}

	private function untrash( \WC_Order $order ): void {
		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			wc_get_order( $order->get_id() )->untrash();
		} else {
			wp_untrash_post( $order->get_id() );
		}
	}

	private function outbound(): \Closure {
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$calls ) {
				++$calls;
				return $pre;
			}
		);
		return static function () use ( &$calls ): int {
			return $calls;
		};
	}

	private function row( int $order_id, string $tenant = 't1' ): ?array {
		return Ledger::find( $tenant, 'order', $order_id );
	}

	private function pending(): int {
		$args = array(
			'hook'     => Runner::SYNC_HOOK,
			'group'    => Runner::GROUP,
			'status'   => \ActionScheduler_Store::STATUS_PENDING,
			'per_page' => -1,
		);
		return count( as_get_scheduled_actions( $args, 'ids' ) );
	}

	/**
	 * Insert a record of Xero's, as a send would leave it.
	 *
	 * @param int    $order_id Order id.
	 * @param string $tenant   Tenant id.
	 */
	private function created_row( int $order_id, string $tenant = 't1' ): int {
		$res = Ledger::insert(
			array(
				'tenant_id'  => $tenant,
				'doc_type'   => 'order',
				'doc_id'     => $order_id,
				'order_id'   => $order_id,
				'doc_number' => (string) $order_id,
				'doc_date'   => '2026-01-01 00:00:00',
				'wc_total'   => '51.9800',
				'currency'   => 'CAD',
				'reference'  => 'WC-' . $order_id,
				'status'     => 'waiting',
				'reason'     => null,
			)
		);
		$set = array(
			'status'      => 'created',
			'xero_total'  => '51.9800',
			'wc_change'   => 'status',
			'resolved_at' => '2026-01-02 00:00:00',
			'resolved_by' => 1,
		);
		Ledger::write( $res['id'], 0, $set );
		return $res['id'];
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_completed_order_is_recorded_once_and_one_action_scheduled( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order = $this->make( 'processing' );
		$http  = $this->outbound();
		$this->count_ours();
		$before = time();
		$order->set_status( 'completed' );
		$order->save();
		$this->assertLessThanOrEqual( 8, $this->counted() );
		$this->assertSame( 0, $http() );
		$row = $this->row( $order->get_id() );
		$this->assertSame( 'waiting', $row['status'] );
		$next = as_next_scheduled_action( Runner::SYNC_HOOK, null, Runner::GROUP );
		$this->assertGreaterThanOrEqual( $before + 60, $next );
		$this->assertLessThanOrEqual( time() + 60, $next );
		$this->assertSame( Ledger::reference( $order ), $row['reference'] );
		$this->assertSame( 1, $this->pending() );
		$order->set_status( 'processing' );
		$order->save();
		$order->set_status( 'completed' );
		$order->save();
		$this->assertCount( 1, Ledger::for_order( $order->get_id() ) );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_three_orders_three_records_one_action( bool $hpos ): void {
		$this->use_hpos( $hpos );
		foreach ( range( 1, 3 ) as $i ) {
			$this->assertSame( 'waiting', $this->row( $this->make()->get_id() )['status'] );
		}
		$this->assertSame( 1, $this->pending() );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_nothing_recorded_when_not_connected_or_off( bool $hpos ): void {
		$this->use_hpos( $hpos );
		Settings::set_sync_on( false );
		$this->assertNull( $this->row( $this->make()->get_id() ) );
		Settings::set_sync_on( true );
		Settings::update_state( array( 'tenant_id' => '' ) );
		$this->assertNull( $this->row( $this->make()->get_id() ) );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_site_address_change_stops_syncing_once( bool $hpos ): void {
		$this->use_hpos( $hpos );
		Settings::update_state( array( 'siteurl' => 'https://old.example' ) );
		$this->assertNull( $this->row( $this->make()->get_id() ) );
		$this->assertFalse( Settings::sync_on() );
		$at = Settings::state()['address_changed_at'];
		$this->assertNotEmpty( $at );
		Settings::set_sync_on( true );
		\Performant\AccountingSync\Core\Clock::set_offset( 100 );
		$this->assertNull( $this->row( $this->make()->get_id() ) );
		$this->assertSame( $at, Settings::state()['address_changed_at'] );
		\Performant\AccountingSync\Core\Clock::reset();
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_foreign_currency_is_skipped_and_not_scheduled( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$row = $this->row( $this->make( 'completed', 'USD' )->get_id() );
		$this->assertSame( array( 'skipped', 'currency' ), array( $row['status'], $row['reason'] ) );
		$this->assertSame( 0, $this->pending() );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_skipped_record_returns_to_waiting_when_order_completes_again( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order = $this->make();
		$row   = $this->row( $order->get_id() );
		$skip  = array(
			'status' => 'skipped',
			'reason' => 'status_changed',
		);
		Ledger::write( (int) $row['id'], (int) $row['version'], $skip );
		as_unschedule_all_actions( Runner::SYNC_HOOK, null, Runner::GROUP );
		$order->set_status( 'on-hold' );
		$order->save();
		$order->set_status( 'completed' );
		$order->save();
		$this->assertSame( 'waiting', $this->row( $order->get_id() )['status'] );
		$this->assertSame( 1, $this->pending() );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_deleted_skip_returns_to_waiting_on_untrash( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order = $this->make();
		$row   = $this->row( $order->get_id() );
		$skip  = array(
			'status' => 'skipped',
			'reason' => 'deleted',
		);
		Ledger::write( (int) $row['id'], (int) $row['version'], $skip );
		as_unschedule_all_actions( Runner::SYNC_HOOK, null, Runner::GROUP );
		$this->trash( $order );
		$this->untrash( $order );
		$this->assertSame( 'completed', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 'waiting', $this->row( $order->get_id() )['status'] );
		$this->assertSame( 1, $this->pending() );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_total_edit_sets_wc_change_and_edit_back_clears_it( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order = $this->make();
		$id    = $this->created_row( $order->get_id() );
		$http  = $this->outbound();
		$this->count_ours();
		$order->set_total( '45.00' );
		$order->save();
		$this->assertLessThanOrEqual( 2, $this->counted() );
		$this->assertSame( 0, $http() );
		$row = Ledger::get( $id );
		$this->assertSame( 'total', $row['wc_change'] );
		$this->assertNull( $row['resolved_at'] );
		$order->set_total( '51.98' );
		$order->save();
		$this->assertSame( 'none', Ledger::get( $id )['wc_change'] );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_trash_and_cancel_set_wc_change( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order = $this->make();
		$id    = $this->created_row( $order->get_id() );
		$this->trash( $order );
		$this->assertSame( 'trashed', Ledger::get( $id )['wc_change'] );
		Ledger::write( $id, (int) Ledger::get( $id )['version'], array( 'resolved_at' => '2026-01-03 00:00:00' ) );
		$this->untrash( $order );
		$row = Ledger::get( $id );
		$this->assertSame( 'trashed', $row['wc_change'] );
		$this->assertNull( $row['resolved_at'] );
		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'cancelled' );
		$order->save();
		$this->assertSame( 'cancelled', Ledger::get( $id )['wc_change'] );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_other_tenant_record_still_gets_wc_change( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order = $this->make();
		$id    = $this->created_row( $order->get_id(), 'other' );
		Settings::set_sync_on( false );
		$order->set_status( 'on-hold' );
		$order->save();
		$this->assertSame( 'status', Ledger::get( $id )['wc_change'] );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_waiting_record_is_not_changed_when_order_moves_to_processing( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order = $this->make();
		$order->set_status( 'processing' );
		$order->save();
		$this->assertSame( 'waiting', $this->row( $order->get_id() )['status'] );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_checkout_with_syncing_off_makes_no_queries_of_ours( bool $hpos ): void {
		$this->use_hpos( $hpos );
		Settings::set_sync_on( false );
		$this->count_ours();
		$order = $this->order( array( $this->product_item( 'Blue Mug', 1, '12', array( 4 => '1.56' ) ) ), '1.56', '13.56' );
		$order->set_currency( 'CAD' );
		$order->save();
		$order->set_status( 'processing' );
		$order->save();
		$this->assertSame( 0, $this->counted() );
	}

	/**
	 * A refund of the mug line (36.00 and 4.68 tax), made through wc_create_refund().
	 *
	 * @param \WC_Order $order Order.
	 */
	private function refund( \WC_Order $order ): \WC_Order_Refund {
		$lines = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$lines[ $item_id ] = array(
				'qty'          => 3,
				'refund_total' => '36.00',
				'refund_tax'   => array( 4 => '4.68' ),
			);
			break;
		}
		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '40.68',
				'line_items' => $lines,
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		return $refund;
	}

	private function refund_row( int $refund_id, string $tenant = 't1' ): ?array {
		return Ledger::find( $tenant, 'refund', $refund_id );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_refund_waits_for_its_order_then_follows_it( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order  = $this->make( 'processing' );
		$refund = $this->refund( $order );
		$this->assertNull( $this->row( $order->get_id() ) );
		$this->assertSame( 'waiting_order', $this->refund_row( $refund->get_id() )['status'] );
		$order->set_status( 'completed' );
		$order->save();
		$this->assertSame( 'waiting', $this->row( $order->get_id() )['status'] );
		$this->assertSame( 'waiting_order', $this->refund_row( $refund->get_id() )['status'] );
		$row = $this->row( $order->get_id() );
		as_unschedule_all_actions( Runner::SYNC_HOOK, null, Runner::GROUP );
		Ledger::write( (int) $row['id'], (int) $row['version'], array( 'status' => 'created' ) );
		$this->assertSame( 'waiting', $this->refund_row( $refund->get_id() )['status'] );
		$this->assertSame( 1, $this->pending() );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_refund_of_a_skipped_order_is_skipped( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order = $this->make( 'completed' );
		$id    = $this->created_row( $order->get_id() );
		$skip  = array(
			'status' => 'skipped',
			'reason' => 'before_start',
		);
		Ledger::write( $id, (int) Ledger::get( $id )['version'], $skip );
		$refund = $this->refund( $order );
		$row    = $this->refund_row( $refund->get_id() );
		$this->assertSame( array( 'skipped', 'order_skipped' ), array( $row['status'], $row['reason'] ) );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_refund_of_a_handled_order_needs_manual( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order  = $this->make( 'completed' );
		$id     = $this->created_row( $order->get_id() );
		$refund = $this->refund( $order );
		Ledger::write( $id, (int) Ledger::get( $id )['version'], array( 'status' => 'handled' ) );
		$row = $this->refund_row( $refund->get_id() );
		$this->assertSame( array( 'needs_manual', 'order_handled' ), array( $row['status'], $row['reason'] ) );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_order_completed_while_off_is_recorded_before_its_refund( bool $hpos ): void {
		$this->use_hpos( $hpos );
		Settings::set_sync_on( false );
		$order = $this->make( 'processing' );
		$order->set_status( 'completed' );
		$order->save();
		Settings::set_sync_on( true );
		$refund = $this->refund( $order );
		$this->assertLessThan( (int) $this->refund_row( $refund->get_id() )['id'], (int) $this->row( $order->get_id() )['id'] );
		$this->assertSame( 'waiting_order', $this->refund_row( $refund->get_id() )['status'] );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_refund_created_twice_has_one_record( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order  = $this->make( 'processing' );
		$refund = $this->refund( $order );
		Watcher::on_refund_created( $refund->get_id() );
		$this->assertCount( 1, array_filter( Ledger::for_order( $order->get_id() ), fn( $r ) => 'refund' === $r['doc_type'] ) );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_deleted_waiting_refund_is_skipped_as_deleted( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order     = $this->make( 'processing' );
		$refund    = $this->refund( $order );
		$refund_id = $refund->get_id();
		$refund->delete( true );
		Watcher::on_refund_deleted( $refund_id, $order->get_id() );
		$gone = $this->refund_row( $refund_id );
		$this->assertSame( array( 'skipped', 'deleted' ), array( $gone['status'], $gone['reason'] ) );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_refund_made_with_syncing_off_is_not_recorded( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order = $this->make( 'processing' );
		Settings::set_sync_on( false );
		$this->assertNull( $this->refund_row( $this->refund( $order )->get_id() ) );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_refund_made_when_not_connected_is_not_recorded( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order = $this->make( 'processing' );
		Settings::update_state( array( 'tenant_id' => '' ) );
		$this->assertNull( $this->refund_row( $this->refund( $order )->get_id() ) );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_refund_made_after_site_address_changed_is_not_recorded( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order = $this->make( 'processing' );
		Settings::update_state( array( 'siteurl' => 'https://old.example' ) );
		$refund = $this->refund( $order );
		$this->assertNull( $this->refund_row( $refund->get_id() ) );
		$this->assertFalse( Settings::sync_on() );
		$this->assertNotEmpty( Settings::state()['address_changed_at'] );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_order_hook_leaves_other_tenants_and_other_statuses_alone( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order  = $this->make( 'completed' );
		$oid    = $order->get_id();
		$refund = $this->refund( $order );
		$rid    = $refund->get_id();
		$this->assertSame( 'waiting_order', $this->refund_row( $rid )['status'] );
		// The order is created for both tenants, so a touched refund would move on to waiting.
		global $wpdb;
		$table = Lifecycle::records_table();
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET status = 'created' WHERE doc_type = 'order' AND order_id = %d", $oid ) );
		$this->created_row( $oid, 't2' );
		$this->put_refund( 't2', $rid, $oid, 'waiting_order' );
		$others = array(
			$this->put_refund( 't1', 9001, $oid, 'created' ),
			$this->put_refund( 't1', 9002, $oid, 'failed' ),
			$this->put_refund( 't1', 9003, $oid, 'needs_check' ),
		);
		$before = array_map( fn( $id ) => Ledger::get( $id ), array_merge( $others, array( $this->refund_row( $rid, 't2' )['id'] ) ) );
		Ledger::order_hook( 't1', $oid );
		$this->assertSame( 'waiting', $this->refund_row( $rid )['status'] );
		foreach ( $before as $was ) {
			$this->assertSame( $was, Ledger::get( (int) $was['id'] ), 'Row ' . $was['tenant_id'] . '/' . $was['status'] );
		}
	}

	/**
	 * Insert a refund record in a given status.
	 *
	 * @param string $tenant   Tenant id.
	 * @param int    $doc_id   Refund id.
	 * @param int    $order_id Order id.
	 * @param string $status   Status.
	 */
	private function put_refund( string $tenant, int $doc_id, int $order_id, string $status ): int {
		$res = Ledger::insert(
			array(
				'tenant_id'  => $tenant,
				'doc_type'   => 'refund',
				'doc_id'     => $doc_id,
				'order_id'   => $order_id,
				'doc_number' => 'R' . $doc_id,
				'doc_date'   => '2026-01-01 00:00:00',
				'wc_total'   => '40.6800',
				'currency'   => 'CAD',
				'reference'  => 'WC-R' . $doc_id,
				'status'     => $status,
				'reason'     => null,
			)
		);
		return (int) $res['id'];
	}

	/**
	 * A refund that moves to sending between the hook's read and its write stays sending.
	 *
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_refund_that_starts_sending_during_the_hook_stays_sending( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order  = $this->make( 'completed' );
		$refund = $this->refund( $order );
		$rid    = (int) $this->refund_row( $refund->get_id() )['id'];
		global $wpdb;
		$table = Lifecycle::records_table();
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET status = 'created' WHERE doc_type = 'order' AND order_id = %d", $order->get_id() ) );
		$version = (int) Ledger::get( $rid )['version'];
		$fired   = false;
		$bump    = function ( $query ) use ( &$fired, $table, $rid, $version ) {
			if ( ! $fired && str_starts_with( $query, "UPDATE `{$table}`" ) ) {
				$fired = true;
				Ledger::write( $rid, $version, array( 'status' => 'sending' ) );
			}
			return $query;
		};
		add_filter( 'query', $bump );
		Ledger::order_hook( 't1', $order->get_id() );
		remove_filter( 'query', $bump );
		$this->assertTrue( $fired, 'The hook tried to write.' );
		$this->assertSame( 'sending', Ledger::get( $rid )['status'] );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_deleted_refund_in_xero_gets_trashed_and_hook_leaves_others( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order  = $this->make( 'completed' );
		$refund = $this->refund( $order );
		$rid    = (int) $this->refund_row( $refund->get_id() )['id'];
		Ledger::write( $rid, (int) Ledger::get( $rid )['version'], array( 'status' => 'sending' ) );
		$order_row = $this->row( $order->get_id() );
		Ledger::write( (int) $order_row['id'], (int) $order_row['version'], array( 'status' => 'created' ) );
		$this->assertSame( 'sending', Ledger::get( $rid )['status'] );
		$done = array(
			'status'      => 'created',
			'resolved_at' => '2026-01-02 00:00:00',
		);
		Ledger::write( $rid, (int) Ledger::get( $rid )['version'], $done );
		Settings::set_sync_on( false );
		$refund_id = $refund->get_id();
		$refund->delete( true );
		Watcher::on_refund_deleted( $refund_id, $order->get_id() );
		$row = Ledger::get( $rid );
		$this->assertSame( 'trashed', $row['wc_change'] );
		$this->assertNull( $row['resolved_at'] );
	}

	/**
	 * With HPOS on and off.
	 *
	 * @dataProvider storage
	 * @param bool $hpos Whether HPOS is on.
	 */
	public function test_refund_creation_budget( bool $hpos ): void {
		$this->use_hpos( $hpos );
		$order = $this->make( 'completed' );
		$this->created_row( $order->get_id() );
		$http = $this->outbound();
		$this->count_ours();
		$refund = $this->refund( $order );
		$this->assertLessThanOrEqual( 8, $this->counted() );
		$this->assertSame( 0, $http() );
		$this->assertNotNull( $this->refund_row( $refund->get_id() ) );
	}
}
