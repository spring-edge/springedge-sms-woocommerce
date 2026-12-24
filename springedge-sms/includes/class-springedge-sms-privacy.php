<?php
/**
 * Suggested text for the site's privacy policy (Settings > Privacy).
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tells the site owner what this plugin shares with Spring Edge.
 */
class Springedge_Sms_Privacy {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'add_policy_content' ) );
	}

	/**
	 * Register the suggested policy text.
	 */
	public static function add_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'SpringEdge Messaging for WooCommerce', wp_kses_post( self::policy_text() ) );
	}

	/**
	 * Suggested policy text (HTML).
	 *
	 * @return string
	 */
	public static function policy_text() {
		$text  = '<h2>' . __( 'SMS messages (Spring Edge)', 'springedge-sms' ) . '</h2>';
		$text .= '<p class="privacy-policy-tutorial">' . __( 'Suggested text. Review it and adapt it to how you use the plugin.', 'springedge-sms' ) . '</p>';
		$text .= '<p>' . __( 'We send order updates, one-time passwords (OTP) and verification codes to your phone as text messages. To do this we share data with Spring Edge, the SMS service we use to deliver them.', 'springedge-sms' ) . '</p>';
		$text .= '<p><strong>' . __( 'What we share:', 'springedge-sms' ) . '</strong> ' . __( 'your billing phone number and the message text, which can include your name, order number, order total, order status and a tracking link, or a one-time code.', 'springedge-sms' ) . '</p>';
		$text .= '<p><strong>' . __( 'What we keep:', 'springedge-sms' ) . '</strong> ' . __( 'a delivery log on our site with the time, your phone number, the type of message, the order number and the delivery status. The message text and one-time codes are not stored in the log. Log entries are deleted after the retention period set by the store.', 'springedge-sms' ) . '</p>';
		$text .= '<p>' . __( 'Spring Edge privacy policy: https://www.springedge.com/privacy-policy', 'springedge-sms' ) . '</p>';
		return $text;
	}
}
