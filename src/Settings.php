<?php
/**
 * Typed access to the plugin's options (SPEC §9, CORE C2).
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync;

/**
 * The option schema, its defaults and its sanitising. Nothing here holds a secret.
 */
final class Settings {

	public const OPTION    = 'perfacct_settings';
	public const SYNC_ON   = 'perfacct_sync_on';
	public const KEEP_DATA = 'perfacct_keep_data';
	public const STATE     = 'perfacct_state';
	public const CACHE     = 'perfacct_cache';
	public const DEFAULTS  = array(
		'trigger_status'      => 'completed',
		'start_date'          => '',
		'contact_mode'        => 'shared',
		'shared_contact_name' => 'Web store customers',
		'account_sales'       => '',
		'account_shipping'    => '',
		'account_fees'        => '',
		'tax_none'            => '',
		'tax_map'             => array(),
		'mapping_tenant'      => '',
		'removed_before'      => '',
		'confirmed_at'        => '',
		'confirmed_hash'      => '',
	);

	private const MAPPING_KEYS = array( 'account_sales', 'account_shipping', 'account_fees', 'tax_map', 'tax_none', 'confirmed_at', 'confirmed_hash' );

	/**
	 * Stored values over the defaults; unknown keys dropped.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array_merge( self::DEFAULTS, array_intersect_key( $stored, self::DEFAULTS ) );
	}

	/**
	 * Sanitise and store changes. A value that fails its type is dropped.
	 *
	 * @param array<string, mixed> $changes Key => new value.
	 * @return array<string, mixed> The stored settings.
	 */
	public static function update( array $changes ): array {
		$settings = self::get();
		foreach ( $changes as $key => $value ) {
			if ( ! array_key_exists( $key, self::DEFAULTS ) ) {
				continue;
			}
			$clean = self::sanitize( (string) $key, $value );
			if ( null !== $clean ) {
				$settings[ $key ] = $clean;
			}
		}
		update_option( self::OPTION, $settings, false );
		return $settings;
	}

	/**
	 * Forget the mapping when a different organisation is connected (F1).
	 *
	 * @param string $tenant_id The organisation now connected.
	 */
	public static function clear_mapping( string $tenant_id ): void {
		$settings = self::get();
		foreach ( self::MAPPING_KEYS as $key ) {
			$settings[ $key ] = self::DEFAULTS[ $key ];
		}
		$settings['mapping_tenant'] = $tenant_id;
		update_option( self::OPTION, $settings, false );
	}

	/**
	 * The backfill window (SPEC §8): from the later of the start date and 30 days ago, 00:00 site time, until now.
	 *
	 * @return array{from:string,to:string} UTC Y-m-d H:i:s.
	 */
	public static function backfill_window(): array {
		$tz    = wp_timezone();
		$now   = Core\Clock::now();
		$floor = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $tz )->modify( '-30 days' )->setTime( 0, 0 );
		$from  = $floor;
		$start = (string) self::get()['start_date'];
		if ( '' !== $start ) {
			$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $start, $tz );
			$from = ( $date && $date > $floor ) ? $date : $floor;
		}
		return array(
			'from' => Core\Clock::mysql( $from->getTimestamp() ),
			'to'   => Core\Clock::mysql( $now ),
		);
	}

	/**
	 * Is syncing switched on?
	 */
	public static function sync_on(): bool {
		return '1' === (string) get_option( self::SYNC_ON, '0' );
	}

	/**
	 * Switch syncing on or off (autoloaded: the front end checks it).
	 *
	 * @param bool $on On?.
	 */
	public static function set_sync_on( bool $on ): void {
		update_option( self::SYNC_ON, $on ? '1' : '0', true );
	}

	/**
	 * Keep data on uninstall?
	 */
	public static function keep_data(): bool {
		return '1' === (string) get_option( self::KEEP_DATA, '0' );
	}

	/**
	 * Run state.
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		return self::array_option( self::STATE );
	}

	/**
	 * Merge changes into the run state; null deletes a key.
	 *
	 * @param array<string, mixed> $changes Changes.
	 */
	public static function update_state( array $changes ): void {
		self::merge_option( self::STATE, $changes );
	}

	/**
	 * Cached lists from Xero.
	 *
	 * @return array<string, mixed>
	 */
	public static function cache(): array {
		return self::array_option( self::CACHE );
	}

	/**
	 * Merge changes into the cache; null deletes a key.
	 *
	 * @param array<string, mixed> $changes Changes.
	 */
	public static function update_cache( array $changes ): void {
		self::merge_option( self::CACHE, $changes );
	}

	/**
	 * Read an array option.
	 *
	 * @param string $name Option.
	 * @return array<string, mixed>
	 */
	private static function array_option( string $name ): array {
		$value = get_option( $name, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Merge into an array option, autoload off.
	 *
	 * @param string               $name    Option.
	 * @param array<string, mixed> $changes Changes; null deletes.
	 */
	private static function merge_option( string $name, array $changes ): void {
		$value = self::array_option( $name );
		foreach ( $changes as $key => $change ) {
			if ( null === $change ) {
				unset( $value[ $key ] );
			} else {
				$value[ $key ] = $change;
			}
		}
		update_option( $name, $value, false );
	}

	/**
	 * Sanitise one value by its key.
	 *
	 * @param string $key   Settings key.
	 * @param mixed  $value Raw value.
	 * @return mixed Clean value, or null to drop it.
	 */
	private static function sanitize( string $key, $value ) {
		switch ( $key ) {
			case 'trigger_status':
				return self::one_of( $value, array( 'processing', 'completed' ) );
			case 'contact_mode':
				return self::one_of( $value, array( 'shared', 'per_customer' ) );
			case 'start_date':
			case 'removed_before':
				return self::date( $value, 'Y-m-d' );
			case 'confirmed_at':
				return self::date( $value, 'Y-m-d H:i:s' );
			case 'confirmed_hash':
				return ( is_string( $value ) && ( '' === $value || preg_match( '/^[0-9a-f]{64}$/', $value ) ) ) ? $value : null;
			case 'shared_contact_name':
				$name = is_string( $value ) ? mb_substr( sanitize_text_field( $value ), 0, 100 ) : null;
				return '' === $name ? self::DEFAULTS[ $key ] : $name;
			case 'mapping_tenant':
				return self::text( $value, 36 );
			case 'tax_map':
				return self::tax_map( $value );
			default:
				return self::text( $value, 50 );
		}
	}

	/**
	 * A value from a list.
	 *
	 * @param mixed    $value   Raw.
	 * @param string[] $allowed Allowed.
	 * @return string|null
	 */
	private static function one_of( $value, array $allowed ): ?string {
		return ( is_string( $value ) && in_array( $value, $allowed, true ) ) ? $value : null;
	}

	/**
	 * A string cut to a length.
	 *
	 * @param mixed $value Raw.
	 * @param int   $max   Max characters.
	 * @return string|null
	 */
	private static function text( $value, int $max ): ?string {
		return is_string( $value ) ? mb_substr( sanitize_text_field( $value ), 0, $max ) : null;
	}

	/**
	 * Empty, or a date in the format.
	 *
	 * @param mixed  $value  Raw.
	 * @param string $format Format.
	 * @return string|null
	 */
	private static function date( $value, string $format ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		if ( '' === $value ) {
			return '';
		}
		$date = \DateTimeImmutable::createFromFormat( '!' . $format, $value, new \DateTimeZone( 'UTC' ) );
		return ( $date && $date->format( $format ) === $value ) ? $value : null;
	}

	/**
	 * A tax map: keys like 5 or 5+6, string values.
	 *
	 * @param mixed $value Raw.
	 * @return array<string, string>|null
	 */
	private static function tax_map( $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}
		$map = array();
		foreach ( $value as $key => $type ) {
			if ( preg_match( '/^\d+(\+\d+)*$/', (string) $key ) && is_string( $type ) ) {
				$map[ (string) $key ] = mb_substr( sanitize_text_field( $type ), 0, 50 );
			}
		}
		return $map;
	}
}
