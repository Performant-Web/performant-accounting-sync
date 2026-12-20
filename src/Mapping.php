<?php
/**
 * Tax sets, completeness for a document, the mapping hash and Save (SPEC F2).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Xero\Lists;

/**
 * Reads Settings and the cached Xero lists; stores the mapping.
 */
final class Mapping {

	private const ACCOUNT_KEYS = array( 'account_sales', 'account_shipping', 'account_fees' );
	private const HASH_KEYS    = array( 'account_sales', 'account_shipping', 'account_fees', 'tax_map', 'tax_none', 'contact_mode', 'shared_contact_name', 'mapping_tenant' );

	/**
	 * The tax set of one line: sorted ids of the rates that count, joined with "+".
	 *
	 * @param \WC_Order_Item $item Product, shipping or fee item.
	 */
	public static function tax_set( \WC_Order_Item $item ): string {
		$taxes = $item->get_taxes();
		$ids   = array();
		foreach ( (array) ( $taxes['total'] ?? array() ) as $rate_id => $amount ) {
			// An empty string is WooCommerce's mark for a tax-exempt customer.
			if ( is_numeric( $amount ) ) {
				$ids[] = (int) $rate_id;
			}
		}
		sort( $ids, SORT_NUMERIC );
		return implode( '+', $ids );
	}

	/**
	 * The distinct non-empty tax sets of a document, and whether any line has no tax.
	 *
	 * @param \WC_Abstract_Order $doc Order or refund.
	 * @return array{sets:string[],has_untaxed:bool}
	 */
	public static function document_sets( \WC_Abstract_Order $doc ): array {
		$sets        = array();
		$has_untaxed = false;
		foreach ( $doc->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			$set = self::tax_set( $item );
			if ( '' === $set ) {
				$has_untaxed = true;
			} else {
				$sets[ $set ] = $set;
			}
		}
		$sets = array_values( $sets );
		usort( $sets, 'strnatcmp' );
		return array(
			'sets'        => $sets,
			'has_untaxed' => $has_untaxed,
		);
	}

	/**
	 * The mapped tax type for a set; the empty set uses tax_none.
	 *
	 * @param string $set Tax set.
	 */
	public static function rate_for( string $set ): string {
		$settings = Settings::get();
		if ( '' === $set ) {
			return (string) $settings['tax_none'];
		}
		return (string) ( $settings['tax_map'][ $set ] ?? '' );
	}

	/**
	 * What keeps the mapping from being complete for this document; empty means complete.
	 *
	 * @param \WC_Abstract_Order $doc Order or refund.
	 * @return string[] Entries: account_sales, account_shipping, account_fees, tax_none, tax:<set>.
	 */
	public static function missing( \WC_Abstract_Order $doc ): array {
		$needed = array( 'account_sales' );
		if ( $doc->get_items( 'shipping' ) ) {
			$needed[] = 'account_shipping';
		}
		if ( $doc->get_items( 'fee' ) ) {
			$needed[] = 'account_fees';
		}
		$missing = array();
		foreach ( $needed as $key ) {
			if ( ! self::account_ok( (string) Settings::get()[ $key ] ) ) {
				$missing[] = $key;
			}
		}
		if ( ! Lists::has_tax_rate( self::rate_for( '' ) ) ) {
			$missing[] = 'tax_none';
		}
		foreach ( self::document_sets( $doc )['sets'] as $set ) {
			if ( ! Lists::has_tax_rate( self::rate_for( $set ) ) ) {
				$missing[] = 'tax:' . $set;
			}
		}
		return $missing;
	}

	/**
	 * Hash of everything Confirm covers (SPEC §8, §9).
	 *
	 * @param array<string, mixed>|null $settings Settings to hash; the stored ones by default.
	 */
	public static function hash( ?array $settings = null ): string {
		$settings = $settings ?? Settings::get();
		$parts    = array();
		foreach ( self::HASH_KEYS as $key ) {
			$parts[ $key ] = $settings[ $key ] ?? Settings::DEFAULTS[ $key ];
		}
		$map = (array) $parts['tax_map'];
		uksort( $map, 'strnatcmp' );
		$parts['tax_map'] = $map;
		return hash( 'sha256', (string) wp_json_encode( array_values( $parts ) ) );
	}

	/**
	 * Does the stored confirmation match the mapping now?
	 */
	public static function confirmed(): bool {
		$stored = (string) Settings::get()['confirmed_hash'];
		return '' !== $stored && hash_equals( $stored, self::hash() );
	}

	/**
	 * Validate and store the mapping; clear the confirmation if its hash changed.
	 *
	 * @param array<string, mixed> $input     Fields to change.
	 * @param string               $tenant_id Organisation the mapping is for.
	 * @return array<string, mixed>|\WP_Error The stored settings, or a 400 naming the field.
	 */
	public static function save( array $input, string $tenant_id ) {
		$changes = array();
		foreach ( self::ACCOUNT_KEYS as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				if ( ! is_string( $input[ $key ] ) || ! self::account_ok( $input[ $key ], true ) ) {
					return self::invalid( $key, 'Choose an account that is active in Xero.' );
				}
				$changes[ $key ] = $input[ $key ];
			}
		}
		if ( array_key_exists( 'tax_none', $input ) ) {
			if ( ! self::rate_ok( $input['tax_none'] ) ) {
				return self::invalid( 'tax_none', 'Choose a tax rate that is active in Xero.' );
			}
			$changes['tax_none'] = $input['tax_none'];
		}
		if ( array_key_exists( 'tax_map', $input ) ) {
			$map = self::checked_map( $input['tax_map'] );
			if ( null === $map ) {
				return self::invalid( 'tax_map', 'Choose a tax rate that is active in Xero.' );
			}
			$changes['tax_map'] = $map;
		}

		$changes['mapping_tenant'] = $tenant_id;
		$settings                  = Settings::update( $changes );
		$cleared                   = false;
		if ( '' !== (string) $settings['confirmed_hash'] && ! hash_equals( (string) $settings['confirmed_hash'], self::hash( $settings ) ) ) {
			$settings = Settings::update(
				array(
					'confirmed_at'   => '',
					'confirmed_hash' => '',
				)
			);
			$cleared  = true;
		}
		Events::record( 'mapping_saved', array( 'confirmation_cleared' => $cleared ) );
		return $settings;
	}

	/**
	 * A tax map whose keys are sets and values are active tax types or empty; null if any is bad.
	 *
	 * @param mixed $map Raw map.
	 * @return array<string, string>|null
	 */
	private static function checked_map( $map ): ?array {
		if ( ! is_array( $map ) ) {
			return null;
		}
		$clean = array();
		foreach ( $map as $set => $type ) {
			if ( ! preg_match( '/^\d+(\+\d+)*$/', (string) $set ) || ! self::rate_ok( $type ) ) {
				return null;
			}
			$clean[ (string) $set ] = $type;
		}
		return $clean;
	}

	/**
	 * Is the value an active account code (or, when allowed, empty)?
	 *
	 * @param string $code        Code.
	 * @param bool   $allow_empty Whether '' passes.
	 */
	private static function account_ok( string $code, bool $allow_empty = false ): bool {
		return '' === $code ? $allow_empty : Lists::has_account( $code );
	}

	/**
	 * Is the value empty or an active tax type?
	 *
	 * @param mixed $type Raw.
	 */
	private static function rate_ok( $type ): bool {
		return is_string( $type ) && ( '' === $type || Lists::has_tax_rate( $type ) );
	}

	/**
	 * A 400 for one field.
	 *
	 * @param string $field Field key.
	 * @param string $text  Message.
	 */
	private static function invalid( string $field, string $text ): \WP_Error {
		return new \WP_Error(
			'perfacct_invalid',
			$text,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
