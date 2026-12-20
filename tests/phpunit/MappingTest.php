<?php
/**
 * Mapping tests.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Tests;

use Performant\AccountingSync\Mapping;
use Performant\AccountingSync\Settings;
use WP_UnitTestCase;

/**
 * Covers tax sets, completeness, the hash and Save.
 */
class MappingTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WC_Order_Item_Product' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		Settings::update_cache(
			array(
				'lists' => array(
					'tenant_id' => 't1',
					'accounts'  => array(
						$this->account( '200' ),
						$this->account( '260' ),
					),
					'tax_rates' => array(
						$this->rate( 'OUTPUT' ),
						$this->rate( 'NONE' ),
					),
					'read_at'   => '2026-01-01 00:00:00',
				),
			)
		);
	}

	private function account( string $code ): array {
		return array(
			'code' => $code,
			'name' => 'Account ' . $code,
			'type' => 'REVENUE',
		);
	}

	private function rate( string $type ): array {
		return array(
			'tax_type' => $type,
			'name'     => $type,
			'rate'     => '0',
		);
	}

	private function two_rates(): array {
		return array(
			6 => '0.5',
			5 => '1.2',
		);
	}

	private function exempt_and_zero(): array {
		return array(
			7 => '',
			4 => '0.00',
		);
	}

	private function product( array $total ): \WC_Order_Item_Product {
		$item = new \WC_Order_Item_Product();
		$item->set_taxes(
			array(
				'total'    => $total,
				'subtotal' => $total,
			)
		);
		return $item;
	}

	private function order(): \WC_Order {
		$order = new \WC_Order();
		$order->add_item( $this->product( array( 4 => '1.00' ) ) );
		$order->add_item( $this->product( $this->two_rates() ) );
		$ship = new \WC_Order_Item_Shipping();
		$ship->set_taxes( array( 'total' => array( 4 => '0.20' ) ) );
		$order->add_item( $ship );
		return $order;
	}

	public function test_tax_set(): void {
		$this->assertSame( '4', Mapping::tax_set( $this->product( $this->exempt_and_zero() ) ) );
		$this->assertSame( '5+6', Mapping::tax_set( $this->product( $this->two_rates() ) ) );
		$this->assertSame( '', Mapping::tax_set( $this->product( array() ) ) );
		$this->assertSame( '', Mapping::tax_set( $this->product( array( 3 => '' ) ) ) );
	}

	public function test_document_sets(): void {
		$out = Mapping::document_sets( $this->order() );
		$this->assertSame( array( '4', '5+6' ), $out['sets'] );
		$this->assertFalse( $out['has_untaxed'] );
	}

	public function test_missing(): void {
		Settings::update( array( 'account_sales' => '200' ) );
		$this->assertEqualsCanonicalizing(
			array( 'tax_none', 'account_shipping', 'tax:4', 'tax:5+6' ),
			Mapping::missing( $this->order() )
		);

		Settings::update(
			array(
				'account_shipping' => '260',
				'tax_none'         => 'NONE',
				'tax_map'          => array(
					'4'   => 'OUTPUT',
					'5+6' => 'OUTPUT',
				),
			)
		);
		$this->assertSame( array(), Mapping::missing( $this->order() ) );

		Settings::update( array( 'account_sales' => '210' ) );
		$this->assertSame( array( 'account_sales' ), Mapping::missing( $this->order() ) );
	}

	public function test_hash_follows_its_eight_inputs(): void {
		$base    = Mapping::hash();
		$changes = array(
			'account_sales'       => '200',
			'account_shipping'    => '200',
			'account_fees'        => '200',
			'tax_none'            => 'NONE',
			'tax_map'             => array( '4' => 'OUTPUT' ),
			'contact_mode'        => 'per_customer',
			'shared_contact_name' => 'Other',
			'mapping_tenant'      => 't2',
		);
		foreach ( $changes as $key => $value ) {
			$this->assertNotSame( $base, Mapping::hash( array_merge( Settings::get(), array( $key => $value ) ) ), $key );
		}
	}

	public function test_hash_ignores_trigger_start_date_and_map_order(): void {
		$base  = Mapping::hash();
		$other = array(
			'trigger_status' => 'processing',
			'start_date'     => '2026-01-01',
		);
		$this->assertSame( $base, Mapping::hash( array_merge( Settings::get(), $other ) ) );

		$first  = array(
			'4'   => 'OUTPUT',
			'5+6' => 'NONE',
		);
		$second = array(
			'5+6' => 'NONE',
			'4'   => 'OUTPUT',
		);
		$this->assertSame(
			Mapping::hash( array_merge( Settings::get(), array( 'tax_map' => $first ) ) ),
			Mapping::hash( array_merge( Settings::get(), array( 'tax_map' => $second ) ) )
		);
	}

	public function test_save_clears_confirmation_only_when_hash_changes(): void {
		Mapping::save( array( 'account_sales' => '200' ), 't1' );
		Settings::update(
			array(
				'confirmed_at'   => '2026-01-01 00:00:00',
				'confirmed_hash' => Mapping::hash(),
			)
		);
		$this->assertTrue( Mapping::confirmed() );

		Mapping::save( array( 'account_sales' => '200' ), 't1' );
		$this->assertTrue( Mapping::confirmed() );

		Mapping::save( array( 'account_shipping' => '260' ), 't1' );
		$this->assertFalse( Mapping::confirmed() );
		$this->assertSame( '', Settings::get()['confirmed_hash'] );
		$this->assertSame( '', Settings::get()['confirmed_at'] );
	}

	public function test_save_rejects_inactive_values(): void {
		$before = Settings::get();
		$error  = Mapping::save( array( 'account_fees' => '999' ), 't1' );
		$this->assertWPError( $error );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertSame( 'account_fees', $error->get_error_data()['field'] );
		$this->assertSame( $before, Settings::get() );

		$error = Mapping::save( array( 'tax_map' => array( '4' => 'GONE' ) ), 't1' );
		$this->assertSame( 'tax_map', $error->get_error_data()['field'] );
	}
}
