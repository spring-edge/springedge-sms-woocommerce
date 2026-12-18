<?php
/**
 * Phone number helpers.
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

/**
 * Normalises phone numbers to digits-only international format.
 */
class Springedge_Sms_Phone {

	/**
	 * Normalise a raw phone number.
	 *
	 * @param string $raw          Raw phone as typed by the customer.
	 * @param string $country_code Default country code (digits), used for 10-digit numbers.
	 * @return string Digits like 919876543210, or '' when the number is not valid.
	 */
	public static function normalize( $raw, $country_code = '91' ) {
		$digits = preg_replace( '/\D+/', '', (string) $raw );
		if ( null === $digits || '' === $digits ) {
			return '';
		}
		if ( 0 === strpos( $digits, '00' ) ) {
			$digits = substr( $digits, 2 );
		}
		if ( 11 === strlen( $digits ) && '0' === $digits[0] ) {
			$digits = substr( $digits, 1 );
		}
		if ( 10 === strlen( $digits ) ) {
			$cc     = preg_replace( '/\D+/', '', (string) $country_code );
			$digits = ( '' === $cc ? '91' : $cc ) . $digits;
		}
		$len = strlen( $digits );
		return ( $len >= 11 && $len <= 15 ) ? $digits : '';
	}

	/**
	 * Mask a normalised phone for notes, e.g. 91******3210.
	 *
	 * @param string $phone Normalised phone.
	 * @return string
	 */
	public static function mask( $phone ) {
		$phone = (string) $phone;
		$len   = strlen( $phone );
		if ( $len <= 6 ) {
			return str_repeat( '*', $len );
		}
		return substr( $phone, 0, 2 ) . str_repeat( '*', $len - 6 ) . substr( $phone, -4 );
	}
}
