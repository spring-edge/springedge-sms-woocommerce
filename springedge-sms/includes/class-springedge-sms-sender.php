<?php
/**
 * Sends a message and records it in the delivery log.
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

/**
 * Glue between callers, the API class and the log.
 */
class Springedge_Sms_Sender {

	/**
	 * Send now and log the outcome. A send is never retried, whatever the error.
	 *
	 * @param string $phone    Normalised phone.
	 * @param string $message  Final message text.
	 * @param string $event    Event key for the log.
	 * @param int    $order_id Order id or 0.
	 * @param string $api_key  Optional key override (test button).
	 * @return array {ok, error, log_id}
	 */
	public static function send_now( $phone, $message, $event, $order_id = 0, $api_key = '' ) {
		$log_id = Springedge_Sms_Log::insert( $phone, $event, $order_id );
		$res    = Springedge_Sms_Api::send(
			array(
				'to'      => $phone,
				'message' => $message,
				'label'   => (string) $log_id,
				'api_key' => $api_key,
			)
		);
		if ( $res['ok'] ) {
			$status   = '' !== $res['status'] ? $res['status'] : 'AWAITED-DLR';
			$response = 'HTTP 200 ' . $status;
		} else {
			$status   = 'failed';
			$response = $res['error'];
		}
		Springedge_Sms_Log::update_send( $log_id, $status, $res['message_id'], $response );
		return array(
			'ok'     => $res['ok'],
			'error'  => $res['error'],
			'log_id' => $log_id,
		);
	}
}
