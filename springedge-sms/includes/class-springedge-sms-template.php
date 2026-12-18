<?php
/**
 * DLT template helpers: {#var#} slots, composing and structure checks.
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

/**
 * An approved template looks like "Hello {#var#}, your code is {#var#}". The
 * admin fills each {#var#} slot with fixed text or a plugin placeholder such as
 * {order_id}; the composed text is what gets saved and sent.
 */
class Springedge_Sms_Template {

	const VAR_TOKEN = '{#var#}';

	/**
	 * Placeholders a slot may use per message key: key => names.
	 *
	 * @param string $key Event key or "otp".
	 * @return string[]
	 */
	public static function placeholders_for( $key ) {
		if ( 'otp' === $key ) {
			return array( 'otp', 'site_name' );
		}
		return array( 'customer_name', 'order_id', 'order_total', 'order_status', 'site_name', 'tracking_url' );
	}

	/**
	 * Collapse whitespace so line wrapping differences do not matter.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function normalize( $text ) {
		return trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) );
	}

	/**
	 * Fixed text pieces around the slots (count of slots + 1 pieces).
	 *
	 * @param string $template Template text.
	 * @return string[]
	 */
	public static function parts( $template ) {
		return explode( self::VAR_TOKEN, self::normalize( $template ) );
	}

	/**
	 * Number of {#var#} slots.
	 *
	 * @param string $template Template text.
	 * @return int
	 */
	public static function slot_count( $template ) {
		return count( self::parts( $template ) ) - 1;
	}

	/**
	 * Fill the slots.
	 *
	 * @param string $template Template text.
	 * @param array  $slots    Slot values in order.
	 * @return string
	 */
	public static function compose( $template, array $slots ) {
		$parts = self::parts( $template );
		$out   = '';
		foreach ( $parts as $i => $part ) {
			$out .= $part;
			if ( $i < count( $parts ) - 1 ) {
				$out .= isset( $slots[ $i ] ) ? (string) $slots[ $i ] : '';
			}
		}
		return $out;
	}

	/**
	 * Whether a message has the structure of a template: all fixed text in
	 * order, only the slots differing. Placeholders such as {order_id} inside a
	 * slot are fine because a slot matches any text.
	 *
	 * @param string $template Template text.
	 * @param string $message  Message text.
	 * @return bool
	 */
	public static function matches( $template, $message ) {
		$parts = array_map(
			static function ( $p ) {
				return preg_quote( $p, '/' );
			},
			self::parts( $template )
		);
		$regex = '/^' . implode( '.*?', $parts ) . '$/su';
		return 1 === preg_match( $regex, self::normalize( $message ) );
	}

	/**
	 * Whether a message matches at least one of the templates.
	 *
	 * @param string[] $templates Template texts.
	 * @param string   $message   Message text.
	 * @return bool
	 */
	public static function matches_any( array $templates, $message ) {
		foreach ( $templates as $t ) {
			if ( self::matches( $t, $message ) ) {
				return true;
			}
		}
		return false;
	}
}
