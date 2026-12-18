<?php
/**
 * Delivery report webhook (the callbackurl we give Spring Edge).
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

/**
 * REST route /wp-json/springedge-sms/v1/dlr/{secret}. The secret in the URL is
 * the only credential; it is generated on activation.
 */
class Springedge_Sms_Webhook {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register the route.
	 */
	public static function register_routes() {
		register_rest_route(
			'springedge-sms/v1',
			'/dlr/(?P<token>[A-Za-z0-9]+)',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( __CLASS__, 'check_token' ),
			)
		);
	}

	/**
	 * Check the secret token in the URL.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function check_token( $request ) {
		$token = (string) $request->get_param( 'token' );
		if ( '' !== $token && hash_equals( Springedge_Sms_Settings::callback_secret(), $token ) ) {
			return true;
		}
		return new WP_Error( 'springedge_sms_forbidden', __( 'Invalid token.', 'springedge-sms' ), array( 'status' => 403 ) );
	}

	/**
	 * Apply a delivery report: status, label (our log id), recipient, messageid.
	 * The row is found by label, or by messageid when no label is given.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( $request ) {
		$label      = preg_replace( '/\D+/', '', (string) $request->get_param( 'label' ) );
		$status     = sanitize_text_field( (string) $request->get_param( 'status' ) );
		$recipient  = sanitize_text_field( (string) $request->get_param( 'recipient' ) );
		$message_id = sanitize_text_field( (string) $request->get_param( 'messageid' ) );
		if ( ( '' === $label && '' === $message_id ) || '' === $status ) {
			return new WP_Error( 'springedge_sms_bad_request', __( 'status and a label or messageid are required.', 'springedge-sms' ), array( 'status' => 400 ) );
		}
		if ( ! Springedge_Sms_Log::update_delivery( (int) $label, $recipient, $status, $message_id ) ) {
			return new WP_Error( 'springedge_sms_not_found', __( 'No matching log entry.', 'springedge-sms' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}
}
