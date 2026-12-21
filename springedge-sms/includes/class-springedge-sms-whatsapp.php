<?php
/**
 * WhatsApp for order messages, through the SpringEdge WhatsApp API (same account and API key as SMS).
 *
 * Off by default: every event keeps sending SMS until its channel is changed. Uses the bundled
 * SpringEdge WhatsApp library (includes/whatsapp/) with the WordPress HTTP API.
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

require_once SPRINGEDGE_SMS_DIR . 'includes/whatsapp/load.php';

use Springedge_Sms\WhatsApp\Client;
use Springedge_Sms\WhatsApp\Templates;
use Springedge_Sms\WhatsApp\WhatsAppException;

/**
 * WhatsApp settings, sending and status.
 */
class Springedge_Sms_WhatsApp {

	const TEMPLATES_TRANSIENT = 'springedge_sms_wa_templates';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_springedge_sms_wa_test', array( __CLASS__, 'admin_test_connection' ) );
		add_action( 'admin_post_springedge_sms_wa_templates', array( __CLASS__, 'admin_refresh_templates' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
	}

	/**
	 * Channels an event can use.
	 *
	 * @return array
	 */
	public static function channels() {
		return array(
			'sms'          => __( 'SMS', 'springedge-sms' ),
			'whatsapp'     => __( 'WhatsApp', 'springedge-sms' ),
			'whatsapp_sms' => __( 'WhatsApp, then SMS if WhatsApp refuses', 'springedge-sms' ),
			'both'         => __( 'WhatsApp and SMS', 'springedge-sms' ),
		);
	}

	/**
	 * Channel of an event; SMS unless set.
	 *
	 * @param string $key Event key.
	 * @return string
	 */
	public static function channel( $key ) {
		$c = (string) get_option( 'springedge_sms_' . $key . '_channel', 'sms' );
		return isset( self::channels()[ $c ] ) ? $c : 'sms';
	}

	/**
	 * Phone number ID.
	 *
	 * @return string
	 */
	public static function phone_number_id() {
		return trim( (string) get_option( 'springedge_sms_wa_phone_number_id', '' ) );
	}

	/**
	 * WhatsApp Business Account ID.
	 *
	 * @return string
	 */
	public static function waba_id() {
		return trim( (string) get_option( 'springedge_sms_wa_waba_id', '' ) );
	}

	/**
	 * True when the IDs and the API key are set.
	 *
	 * @return bool
	 */
	public static function configured() {
		return '' !== self::phone_number_id() && '' !== self::waba_id() && '' !== Springedge_Sms_Settings::api_key();
	}

	/**
	 * API address. Only tests change it (option or filter); customers never need to.
	 *
	 * @return string
	 */
	public static function base_url() {
		$override = trim( (string) get_option( 'springedge_sms_wa_base_url', '' ) );
		$url      = '' !== $override ? $override : Client::DEFAULT_BASE_URL;
		return (string) apply_filters( 'springedge_sms_whatsapp_base_url', $url );
	}

	/**
	 * A client, or null when WhatsApp is not set up.
	 *
	 * @return Client|null
	 */
	public static function client() {
		if ( ! self::configured() ) {
			return null;
		}
		return new Client(
			array(
				'apiKey'        => Springedge_Sms_Settings::api_key(),
				'phoneNumberId' => self::phone_number_id(),
				'wabaId'        => self::waba_id(),
				'baseUrl'       => self::base_url(),
				'timeoutMs'     => 15000,
				'maxRetries'    => 1,
				'userAgent'     => 'springedge-sms-woocommerce/' . SPRINGEDGE_SMS_VERSION,
			)
		);
	}

	/**
	 * Approved templates, cached for a day.
	 *
	 * @param bool $refresh Ask SpringEdge again.
	 * @return array {ok, templates, error}
	 */
	public static function templates( $refresh = false ) {
		$cached = get_transient( self::TEMPLATES_TRANSIENT );
		if ( ! $refresh && is_array( $cached ) ) {
			return array(
				'ok'        => true,
				'templates' => $cached,
				'error'     => '',
			);
		}
		$client = self::client();
		if ( ! $client ) {
			return array(
				'ok'        => false,
				'templates' => is_array( $cached ) ? $cached : array(),
				'error'     => __( 'Enter the API key, Phone number ID and WABA ID first.', 'springedge-sms' ),
			);
		}
		try {
			$list = $client->listTemplates( array( 'status' => 'APPROVED' ) );
			set_transient( self::TEMPLATES_TRANSIENT, $list, DAY_IN_SECONDS );
			return array(
				'ok'        => true,
				'templates' => $list,
				'error'     => '',
			);
		} catch ( WhatsAppException $e ) {
			return array(
				'ok'        => false,
				'templates' => is_array( $cached ) ? $cached : array(),
				'error'     => self::error_text( $e ),
			);
		}
	}

	/**
	 * Find a cached template by "name|language".
	 *
	 * @param string $ref Template reference.
	 * @return array|null
	 */
	public static function find_template( $ref ) {
		$parts = explode( '|', (string) $ref, 2 );
		if ( 2 !== count( $parts ) ) {
			return null;
		}
		foreach ( self::templates()['templates'] as $t ) {
			if ( isset( $t['name'], $t['language'] ) && $t['name'] === $parts[0] && (string) $t['language'] === $parts[1] ) {
				return $t;
			}
		}
		return null;
	}

	/**
	 * Turn the "values" setting into template values for an order.
	 * One line per variable: either "{customer_name}" (in order) or "first_name = {customer_name}".
	 *
	 * @param array  $template Template.
	 * @param string $lines    Setting text.
	 * @param string $header   Header setting (text value or a link for a media header).
	 * @param array  $values   Placeholder values for the order.
	 * @param string $button   Value for a link button that ends in a variable (placeholders allowed).
	 * @return array Values for Templates::build().
	 */
	public static function build_values( array $template, $lines, $header, array $values, $button = '' ) {
		$req   = Templates::requirements( $template );
		$out   = array();
		$items = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $lines ) as $line ) {
			if ( '' !== trim( $line ) ) {
				$items[] = $line;
			}
		}
		if ( $req['body']['variables'] ) {
			$body = array();
			foreach ( $items as $i => $line ) {
				$name = (string) ( $i + 1 );
				$text = $line;
				if ( preg_match( '/^\s*\{?\{?\s*([A-Za-z0-9_]+)\s*\}?\}?\s*=\s?(.*)$/s', $line, $m ) && in_array( $m[1], $req['body']['variables'], true ) ) {
					$name = $m[1];
					$text = $m[2];
				}
				$body[ $name ] = Springedge_Sms_Placeholders::substitute( $text, $values );
			}
			$out['body'] = $body;
		}
		$header = trim( (string) $header );
		if ( null !== $req['header'] && '' !== $header ) {
			$filled = Springedge_Sms_Placeholders::substitute( $header, $values );
			if ( 'TEXT' === $req['header']['format'] ) {
				$out['header'] = array( 'text' => $filled );
			} else {
				$out['header'] = array( 'link' => $filled );
			}
		}
		// Button values: one per line, in the order of the buttons that take a value. A single line fills
		// every such button, as in 0.3.0, so settings saved by 0.3.0 keep working.
		$given = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $button ) as $line ) {
			if ( '' !== trim( $line ) ) {
				$given[] = trim( $line );
			}
		}
		$slots = array();
		foreach ( $req['buttons'] as $b ) {
			if ( $b['needsValue'] ) {
				$slots[] = $b['index'];
			}
		}
		if ( $given && 'AUTHENTICATION' !== $req['category'] ) {
			if ( count( $given ) > 1 && count( $given ) > count( $slots ) ) {
				/* translators: 1: buttons that take a value, 2: values given. */
				$msg = sprintf( __( 'The template has %1$d button(s) that take a value, but %2$d button values are set.', 'springedge-sms' ), count( $slots ), count( $given ) );
				throw new WhatsAppException( esc_html( $msg ), 'invalid', null, null, esc_html( $msg ) );
			}
			foreach ( $slots as $i => $index ) {
				$v = 1 === count( $given ) ? $given[0] : ( isset( $given[ $i ] ) ? $given[ $i ] : null );
				if ( null !== $v ) {
					$out['buttons'][ $index ] = Springedge_Sms_Placeholders::substitute( $v, $values );
				}
			}
		}
		return $out;
	}

	/**
	 * Send the WhatsApp template of an event for an order and log it.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Event key.
	 * @param string   $phone Normalised phone (digits with country code).
	 * @return array {ok, error, fallback_ok (refused: an SMS cannot double up), unknown}
	 */
	public static function send_for_order( $order, $key, $phone ) {
		$p        = 'springedge_sms_' . $key . '_';
		$template = self::find_template( (string) get_option( $p . 'wa_template', '' ) );
		$log_id   = Springedge_Sms_Log::insert( $phone, 'wa_' . $key, $order->get_id() );
		$client   = self::client();
		$result   = array(
			'ok'          => false,
			'error'       => '',
			'fallback_ok' => true,
			'unknown'     => false,
		);
		if ( ! $client || ! $template ) {
			$result['error'] = $client ? __( 'No approved WhatsApp template is chosen for this message.', 'springedge-sms' ) : __( 'WhatsApp is not set up (API key, Phone number ID, WABA ID).', 'springedge-sms' );
			Springedge_Sms_Log::update_send( $log_id, 'failed', '', $result['error'] );
			return $result;
		}
		$values = Springedge_Sms_Placeholders::order_values( $order );
		try {
			$built  = self::build_values( $template, (string) get_option( $p . 'wa_values', '' ), (string) get_option( $p . 'wa_header', '' ), $values, (string) get_option( $p . 'wa_button', '' ) );
			$res    = $client->sendTemplateWithValues(
				$phone,
				$template,
				$built,
				array(
					'idempotencyKey' => self::idempotency_key( $order->get_id(), $key ),
					'reference'      => 'wc-order-' . $order->get_id() . '-' . $key,
				)
			);
			$status = '' !== (string) $res['messageStatus'] ? (string) $res['messageStatus'] : 'sent';
			Springedge_Sms_Log::update_send( $log_id, $status, $res['messageId'], 'WhatsApp ' . $status );
			$result['ok'] = true;
		} catch ( WhatsAppException $e ) {
			$result['error']       = self::error_text( $e );
			$result['fallback_ok'] = $e->canFallBackToSms();
			$result['unknown']     = ! $e->canFallBackToSms();
			Springedge_Sms_Log::update_send( $log_id, $result['unknown'] ? 'unknown' : 'failed', '', $result['error'] );
		}
		return $result;
	}

	/**
	 * Same key for the same order event on this site: a retry is never sent or charged twice.
	 *
	 * @param int    $order_id Order id.
	 * @param string $key      Event key.
	 * @return string
	 */
	public static function idempotency_key( $order_id, $key ) {
		return \Springedge_Sms\WhatsApp\Idempotency::key( 'wc', substr( md5( home_url() ), 0, 8 ), (int) $order_id, $key );
	}

	/**
	 * Plain error text for notes and the log.
	 *
	 * @param WhatsAppException $e Error.
	 * @return string
	 */
	public static function error_text( WhatsAppException $e ) {
		$text = (string) ( $e->getDetails() ?? $e->getMessage() );
		if ( null !== $e->getErrorCode() ) {
			$text .= ' (' . $e->getErrorCode() . ')';
		}
		return $text;
	}

	/**
	 * Refresh WhatsApp rows that are not final yet (accepted / sent / delivered).
	 *
	 * @param int $limit Max rows.
	 * @return array {checked, updated, error}
	 */
	public static function refresh_status( $limit = 30 ) {
		$out    = array(
			'checked' => 0,
			'updated' => 0,
			'error'   => '',
		);
		$client = self::client();
		if ( ! $client ) {
			return $out;
		}
		foreach ( Springedge_Sms_Log::whatsapp_open( $limit ) as $row ) {
			try {
				$st = $client->getStatus( $row->message_id );
			} catch ( WhatsAppException $e ) {
				$out['error'] = self::error_text( $e );
				if ( 'retry' === $e->getKind() ) {
					break;
				}
				continue;
			}
			++$out['checked'];
			if ( null !== $st['status'] && $st['status'] !== $row->status ) {
				Springedge_Sms_Log::set_status( (int) $row->id, $st['status'] );
				++$out['updated'];
			}
		}
		return $out;
	}

	/**
	 * Admin link target: check the key and IDs without sending anything.
	 */
	public static function admin_test_connection() {
		self::admin_guard( 'springedge_sms_wa_test' );
		$client = self::client();
		if ( ! $client ) {
			self::redirect_with( 'error', __( 'Enter the API key, Phone number ID and WABA ID, save, then test.', 'springedge-sms' ) );
		}
		try {
			$c = $client->testConnection();
			if ( $c['ok'] ) {
				/* translators: 1: phone number, 2: verified name, 3: quality rating */
				self::redirect_with( 'success', sprintf( __( 'WhatsApp connected: %1$s (%2$s), quality %3$s.', 'springedge-sms' ), $c['displayPhoneNumber'], $c['verifiedName'], $c['qualityRating'] ) );
			}
			self::redirect_with( 'error', __( 'The key works, but this Phone number ID is not in this WhatsApp account. Check both IDs.', 'springedge-sms' ) );
		} catch ( WhatsAppException $e ) {
			self::redirect_with( 'error', self::error_text( $e ) );
		}
	}

	/**
	 * Admin link target: load the approved templates again.
	 */
	public static function admin_refresh_templates() {
		self::admin_guard( 'springedge_sms_wa_templates' );
		$r = self::templates( true );
		if ( $r['ok'] ) {
			/* translators: %d: number of templates */
			self::redirect_with( 'success', sprintf( _n( '%d approved WhatsApp template loaded.', '%d approved WhatsApp templates loaded.', count( $r['templates'] ), 'springedge-sms' ), count( $r['templates'] ) ) );
		}
		self::redirect_with( 'error', $r['error'] );
	}

	/**
	 * Show the result of the two admin links.
	 */
	public static function admin_notice() {
		if ( empty( $_GET['springedge_sms_wa'] ) || ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown, WordPress.Security.NonceVerification.Recommended -- WooCommerce capability; display-only flag, the notice comes from our own per-user transient.
			return;
		}
		$n = get_transient( 'springedge_sms_wa_notice_' . get_current_user_id() );
		if ( ! is_array( $n ) ) {
			return;
		}
		delete_transient( 'springedge_sms_wa_notice_' . get_current_user_id() );
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( 'success' === $n['type'] ? 'success' : 'error' ), esc_html( $n['text'] ) );
	}

	/**
	 * Nonce + capability check for the admin links.
	 *
	 * @param string $action Action.
	 */
	private static function admin_guard( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			wp_die( esc_html__( 'You are not allowed to do this.', 'springedge-sms' ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Store a notice and go back to the settings screen.
	 *
	 * @param string $type success|error.
	 * @param string $text Text.
	 */
	private static function redirect_with( $type, $text ) {
		set_transient(
			'springedge_sms_wa_notice_' . get_current_user_id(),
			array(
				'type' => $type,
				'text' => $text,
			),
			60
		);
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=springedge_sms&section=whatsapp&springedge_sms_wa=1' ) );
		exit;
	}

	/**
	 * Settings link with a nonce.
	 *
	 * @param string $action Action.
	 * @return string
	 */
	public static function action_url( $action ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . $action ), $action );
	}
}
