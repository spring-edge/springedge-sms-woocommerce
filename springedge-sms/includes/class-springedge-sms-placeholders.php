<?php
/**
 * Placeholder values and substitution.
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns "Hi {customer_name}" into text for an order.
 */
class Springedge_Sms_Placeholders {

	/**
	 * Values for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array placeholder name => string
	 */
	public static function order_values( $order ) {
		$name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$total = $order->get_currency() . ' ' . wc_format_decimal( $order->get_total(), wc_get_price_decimals() );
		return array(
			'customer_name' => $name,
			'order_id'      => (string) $order->get_order_number(),
			'order_total'   => apply_filters( 'springedge_sms_order_total', $total, $order ),
			'order_status'  => wc_get_order_status_name( $order->get_status() ),
			'site_name'     => self::site_name(),
			'tracking_url'  => self::tracking_url( $order ),
		);
	}

	/**
	 * Site name as plain text.
	 *
	 * @return string
	 */
	public static function site_name() {
		return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Tracking link for an order. Reads the WooCommerce Shipment Tracking meta
	 * and a plain "_tracking_url" meta; other plugins can use the filter.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function tracking_url( $order ) {
		$url   = '';
		$items = $order->get_meta( '_wc_shipment_tracking_items' );
		if ( is_array( $items ) && ! empty( $items[0] ) && is_array( $items[0] ) ) {
			$url = isset( $items[0]['custom_tracking_link'] ) && '' !== $items[0]['custom_tracking_link'] ? (string) $items[0]['custom_tracking_link'] : '';
			if ( '' === $url && ! empty( $items[0]['formatted_tracking_link'] ) ) {
				$url = (string) $items[0]['formatted_tracking_link'];
			}
		}
		if ( '' === $url ) {
			$url = (string) $order->get_meta( '_tracking_url' );
		}
		return (string) apply_filters( 'springedge_sms_tracking_url', esc_url_raw( $url ), $order );
	}

	/**
	 * Replace {placeholders} in a template.
	 *
	 * @param string $text   Message with placeholders.
	 * @param array  $values Placeholder values.
	 * @return string
	 */
	public static function substitute( $text, array $values ) {
		$map = array();
		foreach ( $values as $k => $v ) {
			$map[ '{' . $k . '}' ] = self::clean( $v );
		}
		return trim( strtr( (string) $text, $map ) );
	}

	/**
	 * Strip tags and control characters from a value, keep it on one line.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function clean( $value ) {
		$value = wp_strip_all_tags( (string) $value );
		$value = preg_replace( '/[\r\n\t]+/', ' ', $value );
		return trim( (string) $value );
	}
}
