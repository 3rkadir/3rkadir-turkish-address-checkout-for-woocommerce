<?php
/**
 * Turkish identity / tax number validation (checksum only, no external service).
 *
 * A valid checksum proves the number is well-formed, not that it belongs to the person or company.
 */
defined( 'ABSPATH' ) || exit;

final class WCTAS_Validator {
	/** Keep digits only ("123 456-78901" > "12345678901"). */
	public static function digits( string $value ): string {
		return (string) preg_replace( '/\D+/', '', $value );
	}

	/** T.C. Kimlik No: 11 digits, first digit not 0, 10th and 11th digits are checksums. */
	public static function tckn( string $value ): bool {
		if ( 1 !== preg_match( '/^[1-9]\d{10}$/', $value ) ) {
			return false;
		}
		$d    = array_map( 'intval', str_split( $value ) );
		$odd  = $d[0] + $d[2] + $d[4] + $d[6] + $d[8];
		$even = $d[1] + $d[3] + $d[5] + $d[7];
		if ( ( ( ( $odd * 7 - $even ) % 10 ) + 10 ) % 10 !== $d[9] ) {
			return false;
		}
		return array_sum( array_slice( $d, 0, 10 ) ) % 10 === $d[10];
	}

	/** Vergi Kimlik No (VKN): 10 digits, last digit is a checksum (GİB algorithm). */
	public static function vkn( string $value ): bool {
		if ( 1 !== preg_match( '/^\d{10}$/', $value ) ) {
			return false;
		}
		$d   = array_map( 'intval', str_split( $value ) );
		$sum = 0;
		for ( $i = 0; $i < 9; $i++ ) {
			$tmp = ( $d[ $i ] + ( 9 - $i ) ) % 10;
			$p   = ( $tmp * ( 2 ** ( 9 - $i ) ) ) % 9;
			if ( 0 !== $tmp && 0 === $p ) {
				$p = 9;
			}
			$sum += $p;
		}
		return ( 10 - ( $sum % 10 ) ) % 10 === $d[9];
	}

	/** Tax office name: 2-60 characters, letters / spaces / basic punctuation only. */
	public static function tax_office( string $value ): bool {
		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
		return $len >= 2 && $len <= 60 && 1 === preg_match( '/^[\p{L}\p{N} .\-\/\'’]+$/u', $value );
	}
}
