<?php
/**
 * Order status SMS and the admin new-order alert, sent in the background.
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queues and sends order SMS. Never sends during checkout.
 */
class Springedge_Sms_Notifications {

	const HOOK  = 'springedge_sms_send_order_sms';
	const GROUP = 'springedge-sms';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 4 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_checkout_processed' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_store_api_processed' ), 20, 1 );
		add_action( self::HOOK, array( __CLASS__, 'send' ), 10, 2 );
	}

	/**
	 * Order moved to a new status.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $from     Old status slug.
	 * @param string   $to       New status slug.
	 * @param WC_Order $order    Order.
	 */
	public static function on_status_changed( $order_id, $from, $to, $order = null ) {
		unset( $from, $order );
		$key = str_replace( '-', '_', (string) $to );
		if ( 'admin_new_order' === $key || ! isset( Springedge_Sms_Settings::events()[ $key ] ) ) {
			return;
		}
		self::enqueue( (int) $order_id, $key );
	}

	/**
	 * Classic checkout created an order.
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_checkout_processed( $order_id ) {
		self::enqueue( (int) $order_id, 'admin_new_order' );
	}

	/**
	 * Block checkout created an order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function on_store_api_processed( $order ) {
		if ( $order instanceof WC_Order ) {
			self::enqueue( $order->get_id(), 'admin_new_order' );
		}
	}

	/**
	 * Queue one background job unless disabled, already sent or already queued.
	 *
	 * @param int    $order_id Order id.
	 * @param string $key      Event key.
	 */
	private static function enqueue( $order_id, $key ) {
		$spec = Springedge_Sms_Settings::get_event( $key );
		if ( ! $spec['enabled'] || '' === $spec['message'] ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( '_springedge_sms_sent_' . $key ) ) {
			return;
		}
		$args = array( (int) $order_id, $key );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, $args, self::GROUP ) ) {
				return;
			}
			as_enqueue_async_action( self::HOOK, $args, self::GROUP );
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK, $args ) ) {
			wp_schedule_single_event( time(), self::HOOK, $args );
		}
	}

	/**
	 * Background callback: send one SMS.
	 *
	 * @param int    $order_id Order id.
	 * @param string $key      Event key.
	 */
	public static function send( $order_id, $key ) {
		$order = wc_get_order( (int) $order_id );
		$key   = sanitize_key( (string) $key );
		if ( ! $order || ! isset( Springedge_Sms_Settings::events()[ $key ] ) ) {
			return;
		}
		$spec = Springedge_Sms_Settings::get_event( $key );
		$meta = '_springedge_sms_sent_' . $key;
		if ( ! $spec['enabled'] || '' === $spec['message'] || $order->get_meta( $meta ) ) {
			return;
		}

		if ( 'admin_new_order' === $key ) {
			$phone = Springedge_Sms_Settings::admin_phone();
			$bad   = __( 'SMS not sent: the admin phone number is missing or invalid.', 'springedge-sms' );
		} else {
			$phone = Springedge_Sms_Phone::normalize( $order->get_billing_phone(), Springedge_Sms_Settings::country_code() );
			$bad   = __( 'SMS not sent: the billing phone number is missing or invalid.', 'springedge-sms' );
		}
		if ( '' === $phone ) {
			$order->update_meta_data( $meta, 'skipped' );
			$order->save_meta_data();
			$order->add_order_note( $bad, 0, false );
			return;
		}

		// Claim the flag before calling the API so a retry can never double-send.
		$order->update_meta_data( $meta, 'pending' );
		$order->save_meta_data();

		$channel = Springedge_Sms_WhatsApp::channel( $key );
		if ( 'sms' !== $channel ) {
			self::send_whatsapp( $order, $key, $phone, $channel, $spec, $meta );
			return;
		}

		$result = self::send_sms( $order, $key, $phone, $spec );
		if ( $result['ok'] ) {
			$order->update_meta_data( $meta, gmdate( 'c' ) );
			$order->save_meta_data();
			return;
		}

		// Release the flag so a later trigger may try again.
		$order->delete_meta_data( $meta );
		$order->save_meta_data();
	}

	/**
	 * Send the SMS of an event and add the order note. The caller sets or releases the sent flag.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Event key.
	 * @param string   $phone Normalised phone.
	 * @param array    $spec  Event spec.
	 * @return array {ok, error, log_id}
	 */
	private static function send_sms( $order, $key, $phone, array $spec ) {
		$message = Springedge_Sms_Placeholders::substitute( $spec['message'], Springedge_Sms_Placeholders::order_values( $order ) );
		$result  = Springedge_Sms_Sender::send_now( $phone, $message, $key, $order->get_id() );
		$masked  = Springedge_Sms_Phone::mask( $phone );
		if ( $result['ok'] ) {
			/* translators: 1: event key, 2: masked phone */
			$order->add_order_note( sprintf( __( 'SMS (%1$s) sent to %2$s', 'springedge-sms' ), $key, $masked ), 0, false );
		} else {
			/* translators: 1: event key, 2: masked phone, 3: error */
			$order->add_order_note( sprintf( __( 'SMS (%1$s) to %2$s failed: %3$s', 'springedge-sms' ), $key, $masked, $result['error'] ), 0, false );
		}
		return $result;
	}

	/**
	 * WhatsApp channels. An SMS is added only when WhatsApp certainly did not send (or the channel is "both"),
	 * so a customer never gets the same update twice by accident.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $key     Event key.
	 * @param string   $phone   Normalised phone.
	 * @param string   $channel whatsapp|whatsapp_sms|both.
	 * @param array    $spec    Event spec.
	 * @param string   $meta    Sent-flag meta key.
	 */
	private static function send_whatsapp( $order, $key, $phone, $channel, array $spec, $meta ) {
		$wa     = Springedge_Sms_WhatsApp::send_for_order( $order, $key, $phone );
		$masked = Springedge_Sms_Phone::mask( $phone );
		if ( $wa['ok'] ) {
			/* translators: 1: event key, 2: masked phone */
			$order->add_order_note( sprintf( __( 'WhatsApp (%1$s) sent to %2$s', 'springedge-sms' ), $key, $masked ), 0, false );
		} elseif ( $wa['unknown'] ) {
			/* translators: 1: event key, 2: masked phone, 3: error */
			$order->add_order_note( sprintf( __( 'WhatsApp (%1$s) to %2$s: no clear answer (%3$s). It may have been sent, so it is not sent again; see the delivery log.', 'springedge-sms' ), $key, $masked, $wa['error'] ), 0, false );
		} else {
			/* translators: 1: event key, 2: masked phone, 3: error */
			$order->add_order_note( sprintf( __( 'WhatsApp (%1$s) to %2$s failed: %3$s', 'springedge-sms' ), $key, $masked, $wa['error'] ), 0, false );
		}

		$sms_ok = false;
		if ( 'both' === $channel || ( 'whatsapp_sms' === $channel && ! $wa['ok'] && $wa['fallback_ok'] ) ) {
			$sms_ok = self::send_sms( $order, $key, $phone, $spec )['ok'];
		}

		if ( $wa['ok'] || $sms_ok ) {
			$order->update_meta_data( $meta, gmdate( 'c' ) );
		} elseif ( $wa['unknown'] ) {
			$order->update_meta_data( $meta, 'unknown' ); // never resend something that may have arrived
		} else {
			$order->delete_meta_data( $meta ); // nothing went out: a later trigger may try again
		}
		$order->save_meta_data();
	}
}
