<?php
/**
 * What a customer's Xero contact is made from: the billing fields of SPEC §13's per-customer column.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Builder;

use WC_Order;

/**
 * Pure: reads the order's billing address, never writes, never calls out. Part of the builders' component.
 */
final class CustomerContact {

	/**
	 * The billing email, trimmed.
	 *
	 * @param WC_Order $order The order.
	 */
	public static function email( WC_Order $order ): string {
		return self::billing( $order, 'email' );
	}

	/**
	 * One trimmed billing field of the order.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $key   Field: email, company, first_name, address_1, ...
	 */
	public static function billing( WC_Order $order, string $key ): string {
		return trim( (string) ( $order->get_address( 'billing' )[ $key ] ?? '' ) );
	}

	/**
	 * Billing company, else first and last name, else the email (F3 rule 6).
	 *
	 * @param WC_Order $order The order.
	 */
	public static function name( WC_Order $order ): string {
		$company = self::billing( $order, 'company' );
		$person  = trim( self::billing( $order, 'first_name' ) . ' ' . self::billing( $order, 'last_name' ) );
		foreach ( array( $company, $person, self::email( $order ) ) as $name ) {
			if ( '' !== $name ) {
				return mb_substr( $name, 0, 255 );
			}
		}
		return '';
	}

	/**
	 * The create body: only the per-customer keys of SPEC §13, and only those with a value.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $name  The contact name.
	 * @return array<string, mixed>
	 */
	public static function body( WC_Order $order, string $name ): array {
		$address = array_filter(
			array(
				'AddressType'  => 'POBOX',
				'AddressLine1' => self::billing( $order, 'address_1' ),
				'AddressLine2' => self::billing( $order, 'address_2' ),
				'City'         => self::billing( $order, 'city' ),
				'Region'       => self::billing( $order, 'state' ),
				'PostalCode'   => self::billing( $order, 'postcode' ),
				'Country'      => self::billing( $order, 'country' ),
			),
			static fn( $v ) => '' !== trim( (string) $v )
		);
		$body    = array_filter(
			array(
				'Name'         => $name,
				'FirstName'    => self::billing( $order, 'first_name' ),
				'LastName'     => self::billing( $order, 'last_name' ),
				'EmailAddress' => self::email( $order ),
			),
			static fn( $v ) => '' !== trim( (string) $v )
		);
		if ( count( $address ) > 1 ) {
			$body['Addresses'] = array( $address );
		}
		return $body;
	}
}
