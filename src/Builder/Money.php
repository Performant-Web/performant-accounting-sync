<?php
/**
 * Exact money arithmetic for the builders: decimal strings to integer ten-thousandths and back.
 *
 * @package Performant\AccountingSync
 */

namespace Performant\AccountingSync\Builder;

/**
 * Part of the Builder component (SPEC §9): no floats, every rounding half away from zero.
 */
final class Money {

	public const SCALE = 10000;

	/**
	 * A WooCommerce amount (decimal string, or number) in ten-thousandths.
	 *
	 * @param mixed $value Amount.
	 */
	public static function parse( $value ): int {
		if ( is_int( $value ) ) {
			return $value * self::SCALE;
		}
		// A float that reached us is printed with enough digits to round exactly at the 5th decimal.
		$text = is_float( $value ) ? sprintf( '%.8F', $value ) : trim( (string) $value );
		if ( ! preg_match( '/^([+-]?)(\d*)(?:\.(\d*))?$/', $text, $m ) || '' === $m[2] . ( $m[3] ?? '' ) ) {
			return 0;
		}
		$decimals = $m[3] ?? '';
		$amount   = (int) $m[2] * self::SCALE + (int) str_pad( substr( $decimals, 0, 4 ), 4, '0' );
		if ( strlen( $decimals ) > 4 && (int) $decimals[4] >= 5 ) {
			++$amount;
		}
		return '-' === $m[1] ? -$amount : $amount;
	}

	/**
	 * Round( numerator × scale ÷ denominator ), half away from zero.
	 *
	 * @param int $numerator   Numerator.
	 * @param int $denominator Denominator, not 0.
	 * @param int $scale       Multiplier applied before dividing.
	 */
	public static function divide( int $numerator, int $denominator, int $scale = self::SCALE ): int {
		$num  = abs( $numerator * $scale );
		$den  = abs( $denominator );
		$out  = intdiv( 2 * $num + $den, 2 * $den );
		$sign = ( $numerator < 0 ) !== ( $denominator < 0 );
		return $sign ? -$out : $out;
	}

	/**
	 * A quantity times a unit amount (both in ten-thousandths), in ten-thousandths.
	 *
	 * @param int $quantity Quantity.
	 * @param int $unit     Unit amount.
	 */
	public static function times( int $quantity, int $unit ): int {
		return self::divide( $quantity * $unit, self::SCALE * self::SCALE );
	}

	/**
	 * An amount as a decimal string with 2 or 4 decimals ("12.0000", "-2.50").
	 *
	 * @param int $amount   Ten-thousandths.
	 * @param int $decimals 2 or 4.
	 */
	public static function format( int $amount, int $decimals ): string {
		if ( 2 === $decimals ) {
			$amount = self::divide( $amount, 100, 1 ) * 100;
		}
		$abs      = abs( $amount );
		$fraction = substr( str_pad( (string) ( $abs % self::SCALE ), 4, '0', STR_PAD_LEFT ), 0, $decimals );
		return ( $amount < 0 ? '-' : '' ) . intdiv( $abs, self::SCALE ) . '.' . $fraction;
	}

	/**
	 * A quantity with no trailing zeros ("3", "1.5").
	 *
	 * @param int $quantity Ten-thousandths.
	 */
	public static function format_quantity( int $quantity ): string {
		return rtrim( rtrim( self::format( $quantity, 4 ), '0' ), '.' );
	}
}
