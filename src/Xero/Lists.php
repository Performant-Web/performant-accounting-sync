<?php
/**
 * The organisation, active accounts and active tax rates, read from Xero into the cache (SPEC F1).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Xero;

use Performant\AccountingSync\Core\Events;
use Performant\AccountingSync\Settings;

/**
 * Three reads, one all-or-nothing cache write, and the accessors the mapping and eligibility read.
 */
final class Lists {

	public const ERROR_TEXT = "Couldn't read from Xero. Press Refresh from Xero.";

	private const STEPS = array(
		'organisation' => '/api.xro/2.0/Organisation',
		'accounts'     => '/api.xro/2.0/Accounts',
		'tax_rates'    => '/api.xro/2.0/TaxRates',
	);

	/**
	 * Repeat the 3 calls; replace the cached lists only if all 3 are ok.
	 *
	 * @param Client $client    Client for the tenant.
	 * @param string $tenant_id Organisation id.
	 * @return bool Whether the lists were read.
	 */
	public static function refresh( Client $client, string $tenant_id ): bool {
		$data = array();
		foreach ( self::STEPS as $step => $path ) {
			$result = $client->get( $path );
			if ( 'ok' !== $result['kind'] ) {
				Settings::update_state( array( 'lists_error' => true ) );
				Events::failure(
					'lists',
					"Couldn't read from Xero",
					array(
						'step' => $step,
						'kind' => $result['kind'],
					)
				);
				return false;
			}
			$data[ $step ] = (array) $result['data'];
		}

		$org = (array) ( $data['organisation']['Organisations'][0] ?? array() );
		Settings::update_cache(
			array(
				'lists' => array(
					'tenant_id'    => $tenant_id,
					'organisation' => array(
						'name'          => (string) ( $org['Name'] ?? '' ),
						'base_currency' => (string) ( $org['BaseCurrency'] ?? '' ),
						'short_code'    => (string) ( $org['ShortCode'] ?? '' ),
					),
					'accounts'     => self::accounts_from( (array) ( $data['accounts']['Accounts'] ?? array() ) ),
					'tax_rates'    => self::tax_rates_from( (array) ( $data['tax_rates']['TaxRates'] ?? array() ) ),
					'read_at'      => gmdate( 'Y-m-d H:i:s' ),
				),
			)
		);
		Settings::update_state( array( 'lists_error' => false ) );
		return true;
	}

	/**
	 * Whether the lists were read for this organisation and the last refresh did not fail.
	 *
	 * @param string $tenant_id Organisation id.
	 */
	public static function ready( string $tenant_id ): bool {
		$lists = self::lists();
		return empty( Settings::state()['lists_error'] )
			&& ! empty( $lists['read_at'] )
			&& ( $lists['tenant_id'] ?? null ) === $tenant_id;
	}

	/**
	 * The organisation's name and base currency.
	 *
	 * @return array{name:string,base_currency:string,short_code:string}|null
	 */
	public static function organisation(): ?array {
		$org = self::lists()['organisation'] ?? null;
		return is_array( $org ) ? array(
			'name'          => (string) ( $org['name'] ?? '' ),
			'base_currency' => (string) ( $org['base_currency'] ?? '' ),
			'short_code'    => (string) ( $org['short_code'] ?? '' ),
		) : null;
	}

	/**
	 * Active accounts, sorted by code.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function accounts(): array {
		return (array) ( self::lists()['accounts'] ?? array() );
	}

	/**
	 * Active tax rates, sorted by name.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function tax_rates(): array {
		return (array) ( self::lists()['tax_rates'] ?? array() );
	}

	/**
	 * Whether an active account has this code.
	 *
	 * @param string $code Account code.
	 */
	public static function has_account( string $code ): bool {
		return in_array( $code, array_column( self::accounts(), 'code' ), true );
	}

	/**
	 * Whether an active tax rate has this tax type.
	 *
	 * @param string $tax_type Tax type.
	 */
	public static function has_tax_rate( string $tax_type ): bool {
		return in_array( $tax_type, array_column( self::tax_rates(), 'tax_type' ), true );
	}

	/**
	 * The cached lists key.
	 *
	 * @return array<string, mixed>
	 */
	private static function lists(): array {
		$lists = Settings::cache()['lists'] ?? array();
		return is_array( $lists ) ? $lists : array();
	}

	/**
	 * Active accounts with a code.
	 *
	 * @param array<int, mixed> $rows Xero rows.
	 * @return array<int, array<string, string>>
	 */
	private static function accounts_from( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || 'ACTIVE' !== ( $row['Status'] ?? '' ) || empty( $row['Code'] ) ) {
				continue;
			}
			$out[] = array(
				'code' => (string) $row['Code'],
				'name' => (string) ( $row['Name'] ?? '' ),
				'type' => (string) ( $row['Type'] ?? '' ),
			);
		}
		usort( $out, static fn( $a, $b ) => strnatcmp( $a['code'], $b['code'] ) );
		return $out;
	}

	/**
	 * Active tax rates.
	 *
	 * @param array<int, mixed> $rows Xero rows.
	 * @return array<int, array<string, string>>
	 */
	private static function tax_rates_from( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || 'ACTIVE' !== ( $row['Status'] ?? '' ) || empty( $row['TaxType'] ) ) {
				continue;
			}
			$out[] = array(
				'tax_type' => (string) $row['TaxType'],
				'name'     => (string) ( $row['Name'] ?? '' ),
				'rate'     => (string) ( $row['EffectiveRate'] ?? $row['DisplayTaxRate'] ?? '0' ),
			);
		}
		usort( $out, static fn( $a, $b ) => strcasecmp( $a['name'], $b['name'] ) );
		return $out;
	}
}
