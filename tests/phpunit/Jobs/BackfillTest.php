<?php
/**
 * BackfillJob tests: past orders and refunds (SPEC F4).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests\Jobs;

use Performant\AccountingSync\Core\Clock;
use Performant\AccountingSync\Jobs\BackfillJob;
use Performant\AccountingSync\Jobs\Runner;
use Performant\AccountingSync\Jobs\SyncJob;
use Performant\AccountingSync\Core\Lock;
use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Tests\XeroLab;
use Performant\AccountingSync\Vault;
use Performant\AccountingSync\Xero\OAuth;
use Performant\AccountingSync\Ledger;
use Performant\AccountingSync\Lifecycle;
use Performant\AccountingSync\Settings;
use Performant\AccountingSync\Watcher;
use Performant\AccountingSync\Tests\Builder\BuilderCase;

require_once dirname( __DIR__ ) . '/Builder/BuilderCase.php';
require_once dirname( __DIR__, 2 ) . '/fixtures/xero/XeroLab.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tests use our own table.

/**
 * Covers BackfillJob through real order saves, with the lab lists cached (base currency CAD).
 */
class BackfillTest extends BuilderCase {

	public function set_up(): void {
		parent::set_up();
		as_unschedule_all_actions( BackfillJob::HOOK, null, Runner::GROUP );
		Settings::update_state( array( 'jobs' => null ) );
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
		XeroLab::stop();
		Vault::forget();
		Clock::reset();
		Lock::release( 'sync' );
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'woocommerce_order_query_args' );
		remove_filter( 'query', array( $this, 'count_query' ) );
		parent::tear_down();
	}

	/**
	 * Batches by hand: the test clock is ahead of the runner's.
	 *
	 * @return int Batches run.
	 */
	private function run_job(): int {
		$batches = 0;
		while ( $batches < 20 && Runner::pending( BackfillJob::HOOK ) ) {
			as_unschedule_all_actions( BackfillJob::HOOK, null, Runner::GROUP );
			BackfillJob::batch();
			++$batches;
		}
		return $batches;
	}

	private function row( int $doc_id, string $type = 'order' ): ?array {
		return Ledger::find( 't1', $type, $doc_id );
	}

	private function bare_order( string $status = 'completed' ): int {
		$order = new \WC_Order();
		$order->set_status( $status );
		$order->set_currency( 'CAD' );
		$order->set_date_created( Clock::now() - DAY_IN_SECONDS );
		$id = $order->save();
		Watcher::forget_new();
		return $id;
	}

	private function drop_records(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM `' . Lifecycle::records_table() . '`' );
	}

	private function make_refund( \WC_Order $order ): \WC_Order_Refund {
		foreach ( $order->get_items() as $item_id => $item ) {
			$lines = array(
				$item_id => array(
					'qty'          => 3,
					'refund_total' => '36.00',
					'refund_tax'   => array( 4 => '4.68' ),
				),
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

	public function test_orders_without_records_get_one_each_and_the_job_calls_nothing(): void {
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$calls ) {
				++$calls;
				return $pre;
			}
		);
		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = $this->bare_order();
		}
		$this->drop_records();
		$this->assertTrue( BackfillJob::start() );
		$this->run_job();
		foreach ( $ids as $id ) {
			$this->assertNotNull( $this->row( $id ) );
		}
		$this->assertSame( 5, Runner::progress( 'backfill' )['found'] );
		$this->assertSame( 'done', Runner::progress( 'backfill' )['status'] );
		$this->run_job();
		$this->assertSame( 0, $calls, 'The job makes no call.' );
		// A second run inserts nothing: each document has one record.
		$this->assertTrue( BackfillJob::start() );
		$this->run_job();
		$this->assertSame( 0, Runner::progress( 'backfill' )['found'] );
	}

	public function test_missed_order_and_refund_are_found(): void {
		$order = $this->make( 'completed' );
		$this->assertSame( 'order', $this->row( $order->get_id() )['doc_type'] );
		Settings::set_sync_on( false );
		$late   = $this->make( 'completed' );
		$refund = $this->make_refund( $order );
		$this->assertNull( $this->row( $late->get_id() ) );
		$this->assertNull( $this->row( $refund->get_id(), 'refund' ) );
		Settings::set_sync_on( true );
		$this->assertTrue( BackfillJob::start() );
		$this->run_job();
		$this->assertNotNull( $this->row( $late->get_id() ) );
		$this->assertNotNull( $this->row( $refund->get_id(), 'refund' ) );
	}

	public function test_order_is_recorded_before_its_refund_and_the_refund_is_not_skipped(): void {
		Settings::set_sync_on( false );
		$order  = $this->make( 'completed' );
		$refund = $this->make_refund( $order );
		Settings::set_sync_on( true );
		$this->assertTrue( BackfillJob::start() );
		$this->run_job();
		$o = $this->row( $order->get_id() );
		$r = $this->row( $refund->get_id(), 'refund' );
		$this->assertNotNull( $o );
		$this->assertNotNull( $r );
		$this->assertLessThan( (int) $r['id'], (int) $o['id'] );
		$this->assertContains( $r['status'], array( 'waiting_order', 'waiting' ) );
	}

	public function test_batches_of_200_and_a_second_start_is_refused(): void {
		for ( $i = 0; $i < 450; $i++ ) {
			$this->bare_order();
		}
		$this->drop_records();
		$this->assertTrue( BackfillJob::start() );
		$this->assertFalse( BackfillJob::start() );
		$seen = array();
		while ( Runner::pending( BackfillJob::HOOK ) ) {
			as_unschedule_all_actions( BackfillJob::HOOK, null, Runner::GROUP );
			BackfillJob::batch();
			$seen[] = Runner::progress( 'backfill' )['done'];
		}
		$this->assertSame( array( 200, 400, 450 ), array_slice( $seen, 0, 3 ) );
		$this->assertSame( 450, Runner::progress( 'backfill' )['found'] );
	}

	public function test_skipped_is_reevaluated_and_other_tenants_are_untouched(): void {
		$order = $this->make( 'completed' );
		$row   = $this->row( $order->get_id() );
		Ledger::write( (int) $row['id'], (int) $row['version'], array( 'status' => 'skipped' ) );
		$other = Ledger::insert(
			array(
				'tenant_id'  => 't2',
				'doc_type'   => 'order',
				'doc_id'     => $order->get_id(),
				'order_id'   => $order->get_id(),
				'doc_number' => '1',
				'doc_date'   => '2026-01-01 00:00:00',
				'wc_total'   => '51.9800',
				'currency'   => 'CAD',
				'reference'  => 'WC-x',
				'status'     => 'waiting',
				'reason'     => null,
			)
		);
		$this->assertTrue( BackfillJob::start() );
		$this->run_job();
		$this->assertSame( 'waiting', $this->row( $order->get_id() )['status'] );
		$this->assertSame( 0, (int) Ledger::get( $other['id'] )['version'] );
	}

	public function test_not_recording_refuses_to_start_and_a_batch_stops(): void {
		Settings::set_sync_on( false );
		$this->assertFalse( BackfillJob::start() );
		Settings::set_sync_on( true );
		$this->assertTrue( BackfillJob::start() );
		Settings::set_sync_on( false );
		$this->run_job();
		$this->assertSame( 'stopped', Runner::progress( 'backfill' )['status'] );
	}

	public function test_a_failed_batch_stores_the_progress_up_to_the_last_document_handled(): void {
		for ( $i = 0; $i < 4; $i++ ) {
			$this->bare_order();
		}
		$this->drop_records();
		\Performant\AccountingSync\Core\Events::clear();
		$this->assertTrue( BackfillJob::start() );
		$seen = array();
		add_filter(
			'woocommerce_order_get_currency',
			static function ( $currency, $order ) use ( &$seen ) {
				$seen[ $order->get_id() ] = true;
				if ( 3 === count( $seen ) ) {
					throw new \RuntimeException( 'The 3rd order could not be read.' );
				}
				return $currency;
			},
			10,
			2
		);
		BackfillJob::batch();
		$p = Runner::progress( 'backfill' );
		$this->assertSame( 'failed', $p['status'] );
		$this->assertSame( 2, $p['found'], 'found counts the records inserted.' );
		$this->assertSame( 2, $p['done'] );
		$this->assertSame( array_key_last( array_slice( $seen, 1, 1, true ) ), $p['last_id'] );
		global $wpdb;
		$this->assertSame( 2, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::records_table() . '`' ) );
		$errors = array_filter( \Performant\AccountingSync\Core\Events::lines( 20 ), static fn( $l ) => 'backfill' === ( $l['type'] ?? '' ) && 'error' === ( $l['level'] ?? '' ) );
		$this->assertCount( 1, $errors );
	}

	public function test_a_record_already_in_xero_gets_only_wc_change_total_and_no_request_is_made(): void {
		$order = $this->make( 'completed' );
		$row   = $this->row( $order->get_id() );
		Ledger::write(
			(int) $row['id'],
			(int) $row['version'],
			array(
				'status'     => 'created',
				'xero_total' => '51.9800',
			)
		);
		Settings::set_sync_on( false );
		$order->set_total( '60.00' );
		$order->save();
		Watcher::forget_new();
		Settings::set_sync_on( true );
		// Put the record back as it was before the edit was noticed, so only the backfill can set wc_change.
		$row = $this->row( $order->get_id() );
		Ledger::write(
			(int) $row['id'],
			(int) $row['version'],
			array(
				'wc_total'  => '51.9800',
				'wc_change' => 'none',
			)
		);
		$before = $this->row( $order->get_id() );
		$calls  = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$calls ) {
				++$calls;
				return $pre;
			}
		);
		$this->assertTrue( BackfillJob::start() );
		$this->run_job();
		$after = $this->row( $order->get_id() );
		$this->assertSame( 'total', $after['wc_change'] );
		$this->assertSame( 'created', $after['status'] );
		$same = array( 'status', 'xero_total', 'wc_total', 'doc_date', 'reference', 'attempt' );
		foreach ( $same as $col ) {
			$this->assertSame( $before[ $col ], $after[ $col ], $col );
		}
		$this->assertSame( 0, $calls );
	}

	public function test_40_orders_found_then_sent_make_12_label_lookups_each_before_its_post(): void {
		Settings::update( array( 'start_date' => gmdate( 'Y-m-d', time() - 10 * DAY_IN_SECONDS ) ) );
		Settings::set_sync_on( false );
		$installed = time() - DAY_IN_SECONDS;
		update_option( 'perfacct_installed_at', gmdate( 'Y-m-d H:i:s', $installed ) );
		$before = array();
		for ( $i = 0; $i < 40; $i++ ) {
			$order = $this->make( 'completed' );
			$order->set_date_created( $i < 12 ? $installed - ( 2 + $i ) * HOUR_IN_SECONDS : $installed + ( 1 + $i ) * 60 );
			$order->save();
			Watcher::forget_new();
			if ( $i < 12 ) {
				$before[] = $order->get_id();
			}
		}
		$this->drop_records();
		$this->connect_lab();
		Settings::set_sync_on( true );
		$this->assertTrue( BackfillJob::start() );
		$this->run_job();
		global $wpdb;
		$this->assertSame( 40, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::records_table() . '`' ) );
		$open = 'SELECT COUNT(*) FROM `' . Lifecycle::records_table() . "` WHERE status NOT IN ('created','needs_check')";
		$runs = 0;
		while ( $runs < 30 && 0 < (int) $wpdb->get_var( $open ) ) {
			SyncJob::batch();
			++$runs;
		}
		$requests = XeroLab::requests();
		$lookups  = array();
		foreach ( $requests as $n => $r ) {
			if ( 'GET' === $r['method'] && '/api.xro/2.0/Invoices' === $r['path'] && str_contains( $r['where'], 'Reference.StartsWith' ) ) {
				$lookups[ $n ] = $r['where'];
			}
		}
		$this->assertCount( 12, $lookups );
		foreach ( $before as $id ) {
			$label = 'WC-' . wc_get_order( $id )->get_order_number() . ' ';
			$look  = null;
			$post  = null;
			foreach ( $requests as $n => $r ) {
				if ( null === $look && isset( $lookups[ $n ] ) && str_contains( $r['where'], $label ) ) {
					$look = $n;
				}
				if ( null === $post && 'POST' === $r['method'] && '/api.xro/2.0/Invoices' === $r['path'] && str_contains( (string) $r['json'], $label ) ) {
					$post = $n;
				}
			}
			$this->assertNotNull( $look, "Order $id was looked up." );
			$this->assertNotNull( $post, "Order $id was sent." );
			$this->assertLessThan( $post, $look );
		}
		$this->assertCount( 40, XeroLab::invoices_held() );
	}

	private function connect_lab(): void {
		XeroLab::start();
		OAuth::save_credentials( XeroLab::CLIENT_ID, XeroLab::CLIENT_SECRET );
		OAuth::authorize_url( 1 );
		OAuth::callback( array( 'state' => (string) get_transient( 'perfacct_oauth_1' ) ), 1 );
		as_unschedule_all_actions( Runner::SYNC_HOOK, array(), Runner::GROUP );
		$lists                 = (array) Settings::cache()['lists'];
		$lists['organisation'] = array(
			'name'          => 'Lab Co',
			'base_currency' => 'CAD',
		);
		Settings::update_cache( array( 'lists' => $lists ) );
		Settings::update( array( 'confirmed_hash' => Mapping::hash() ) );
		Clock::$fake_sleep = true;
	}
}
