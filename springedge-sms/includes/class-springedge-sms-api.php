<?php
/**
 * The only class that talks to the Spring Edge SMS API.
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

/**
 * Spring Edge API client. Every call is a form-encoded POST to
 * https://web.springedge.com/api/{endpoint} with apikey and format=json.
 *
 * Errors usually arrive as HTTP 200 with either a JSON object containing an
 * "error" key or a plain string, so the body is always inspected. HTTP 429
 * carries a Retry-After header. A send is never retried (duplicates are not
 * filtered for us), including after a 429.
 */
class Springedge_Sms_Api {

	const BASE_URL = 'https://web.springedge.com';

	const PATH_SEND      = 'web/send';
	const PATH_CREDIT    = 'status/credit';
	const PATH_STATUS    = 'status/message';
	const PATH_HEADERS   = 'web/get_headers';
	const PATH_TEMPLATES = 'web/get_templates';

	const PARAM_APIKEY   = 'apikey';
	const PARAM_SENDER   = 'sender';
	const PARAM_TO       = 'to';
	const PARAM_MESSAGE  = 'message';
	const PARAM_FORMAT   = 'format';
	const PARAM_UNICODE  = 'unicode';
	const PARAM_CALLBACK = 'callbackurl';
	const PARAM_LABEL    = 'label';

	const HALT_TRANSIENT = 'springedge_sms_halt';
	const HALT_SECONDS   = 600;

	/**
	 * Delivery statuses the API reports.
	 *
	 * @return string[]
	 */
	public static function statuses() {
		return array( 'DELIVRD', 'AWAITED-DLR', 'EXPIRED-DLR', 'UNDELIV', 'FAILED', 'EXPIRED', 'REJECTD', 'DNDNUMB', 'INVLD-NUM' );
	}

	/**
	 * Known API error strings: lowercase key => array( scope, friendly text ).
	 * scope "account" stops all sending until fixed; "message" fails one message.
	 * The API's own spelling ("Insufficent Funds") is matched as well as the
	 * correct one.
	 *
	 * @return array
	 */
	public static function error_map() {
		return array(
			'invalid api key'                         => array( 'account', __( 'Invalid API Key. Check the key under Connection.', 'springedge-sms' ) ),
			'insufficent funds'                       => array( 'account', __( 'Insufficient funds on your Spring Edge account. Top up your credits.', 'springedge-sms' ) ),
			'insufficient funds'                      => array( 'account', __( 'Insufficient funds on your Spring Edge account. Top up your credits.', 'springedge-sms' ) ),
			'invalid sender id'                       => array( 'account', __( 'Invalid Sender ID. Pick an approved header under Connection.', 'springedge-sms' ) ),
			'invalid credentials or inactive account' => array( 'account', __( 'Invalid credentials or inactive account (this is also what a zero credit balance returns).', 'springedge-sms' ) ),
			'invalid input data'                      => array( 'message', __( 'Invalid input data.', 'springedge-sms' ) ),
			'invalid template match'                  => array( 'message', __( 'The message does not match any approved template for this sender.', 'springedge-sms' ) ),
			'invalid mobile numbers'                  => array( 'message', __( 'Invalid mobile number.', 'springedge-sms' ) ),
			'promo time exceeded'                     => array( 'message', __( 'Promotional messages can only be sent between 9 AM and 9 PM.', 'springedge-sms' ) ),
			'invalid label'                           => array( 'message', __( 'Invalid label.', 'springedge-sms' ) ),
			'invalid callback url'                    => array( 'message', __( 'Invalid callback URL.', 'springedge-sms' ) ),
		);
	}

	/**
	 * Classify an error string.
	 *
	 * @param string $text Error text from the API.
	 * @return array {scope, message}; scope is "account", "message" or "unknown".
	 */
	public static function classify_error( $text ) {
		$norm = strtolower( trim( (string) $text ) );
		$norm = rtrim( $norm, ". \t" );
		$map  = self::error_map();
		if ( isset( $map[ $norm ] ) ) {
			return array(
				'scope'   => $map[ $norm ][0],
				'message' => $map[ $norm ][1],
			);
		}
		return array(
			'scope'   => 'unknown',
			/* translators: %s: error text from the API */
			'message' => sprintf( __( 'Spring Edge returned an error: %s', 'springedge-sms' ), substr( wp_strip_all_tags( (string) $text ), 0, 200 ) ),
		);
	}

	/**
	 * GSM 03.38 basic and extension characters. Anything else needs unicode.
	 */
	const GSM_CHARS = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà^{}\\[~]|€";

	/**
	 * Whether a message needs unicode (any character outside the GSM 7-bit set).
	 *
	 * @param string $message Message text.
	 * @return bool
	 */
	public static function needs_unicode( $message ) {
		$chars = preg_split( '//u', (string) $message, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $chars ) {
			return true; // Not valid UTF-8.
		}
		$gsm = preg_split( '//u', self::GSM_CHARS, -1, PREG_SPLIT_NO_EMPTY );
		foreach ( $chars as $ch ) {
			if ( ! in_array( $ch, $gsm, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Base URL ("https://host" or an advanced override), no trailing slash.
	 *
	 * @return string
	 */
	public static function base_url() {
		$override = Springedge_Sms_Settings::service_url();
		return '' !== $override ? $override : self::BASE_URL;
	}

	/**
	 * Resolve the API key, preferring an explicit override.
	 *
	 * @param string $key_override Optional key.
	 * @return string
	 */
	private static function key( $key_override = '' ) {
		return '' !== $key_override ? $key_override : Springedge_Sms_Settings::api_key();
	}

	/**
	 * Why sending is paused right now, or '' when it is not.
	 *
	 * @return string
	 */
	public static function halted() {
		$halt = get_transient( self::HALT_TRANSIENT );
		return is_array( $halt ) && ! empty( $halt['message'] ) ? (string) $halt['message'] : '';
	}

	/**
	 * Pause all sending after an account-level error or a 429.
	 *
	 * @param string $message Reason.
	 * @param int    $seconds Pause length.
	 */
	private static function halt( $message, $seconds ) {
		set_transient(
			self::HALT_TRANSIENT,
			array(
				'message' => $message,
				'until'   => time() + $seconds,
			),
			max( 1, (int) $seconds )
		);
	}

	/**
	 * Lift the pause (new key or sender saved, a call succeeded).
	 */
	public static function resume() {
		delete_transient( self::HALT_TRANSIENT );
	}

	/**
	 * One API call. Never throws; returns a normalised array.
	 *
	 * @param string $path   Endpoint path, e.g. web/send.
	 * @param array  $fields Form fields (apikey and format are added).
	 * @param string $key    API key.
	 * @return array {ok, http, data, error, scope, retry_after, raw}
	 */
	private static function request( $path, array $fields, $key ) {
		$out = array(
			'ok'          => false,
			'http'        => 0,
			'data'        => null,
			'error'       => '',
			'scope'       => '',
			'retry_after' => 0,
			'raw'         => '',
		);
		if ( '' === $key ) {
			$out['error'] = __( 'API key is not set.', 'springedge-sms' );
			$out['scope'] = 'config';
			return $out;
		}
		$body     = array_merge(
			array(
				self::PARAM_APIKEY => $key,
				self::PARAM_FORMAT => 'json',
			),
			$fields
		);
		$response = wp_remote_post(
			self::base_url() . '/api/' . $path,
			array(
				'timeout' => 15,
				'body'    => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			$out['error'] = $response->get_error_message();
			$out['raw']   = $out['error'];
			$out['scope'] = 'network';
			return $out;
		}
		$code        = (int) wp_remote_retrieve_response_code( $response );
		$raw         = (string) wp_remote_retrieve_body( $response );
		$out['http'] = $code;
		$out['raw']  = 'HTTP ' . $code . ' ' . substr( $raw, 0, 500 );

		if ( 429 === $code ) {
			$wait               = (int) wp_remote_retrieve_header( $response, 'retry-after' );
			$wait               = $wait > 0 ? min( $wait, HOUR_IN_SECONDS ) : 60;
			$out['retry_after'] = $wait;
			$out['scope']       = 'rate_limit';
			/* translators: 1: seconds, 2: time in UTC */
			$out['error'] = sprintf( __( 'Rate limited by Spring Edge (HTTP 429). Not retried; try again after %1$d seconds (about %2$s UTC).', 'springedge-sms' ), $wait, gmdate( 'H:i:s', time() + $wait ) );
			return $out;
		}

		$json = json_decode( $raw, true );
		$err  = '';
		if ( is_array( $json ) && isset( $json['error'] ) ) {
			$err = is_scalar( $json['error'] ) ? (string) $json['error'] : wp_json_encode( $json['error'] );
		} elseif ( is_string( $json ) ) {
			$err = $json;
		} elseif ( null === $json && '' !== trim( $raw ) ) {
			$err = trim( wp_strip_all_tags( $raw ) ); // Plain string error.
		} elseif ( null === $json ) {
			$err = __( 'Empty reply from Spring Edge.', 'springedge-sms' );
		}
		if ( '' === $err && ( $code < 200 || $code > 299 ) ) {
			/* translators: %d: HTTP status code */
			$err = sprintf( __( 'HTTP %d', 'springedge-sms' ), $code );
		}
		if ( '' !== $err ) {
			$class        = self::classify_error( $err );
			$out['error'] = $class['message'];
			$out['scope'] = $class['scope'];
			return $out;
		}
		$out['ok']   = true;
		$out['data'] = $json;
		return $out;
	}

	/**
	 * Send one SMS.
	 *
	 * @param array $args {
	 *     to (digits), message, label (optional),
	 *     api_key / sender (optional overrides for the test button).
	 * }
	 * @return array {ok, error, scope, message_id, status, retry_after, raw, unicode}
	 */
	public static function send( array $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'to'      => '',
				'message' => '',
				'label'   => '',
				'api_key' => '',
				'sender'  => '',
			)
		);
		$fail = array(
			'ok'          => false,
			'error'       => '',
			'scope'       => '',
			'message_id'  => '',
			'status'      => '',
			'retry_after' => 0,
			'raw'         => '',
			'unicode'     => false,
		);
		$key  = self::key( (string) $args['api_key'] );
		if ( '' === $key ) {
			$fail['error'] = __( 'API key is not set.', 'springedge-sms' );
			$fail['scope'] = 'config';
			return $fail;
		}
		$sender = '' !== $args['sender'] ? (string) $args['sender'] : Springedge_Sms_Settings::sender_id();
		if ( '' === $sender ) {
			$fail['error'] = __( 'Sender ID is not set.', 'springedge-sms' );
			$fail['scope'] = 'config';
			return $fail;
		}
		$paused = self::halted();
		if ( '' !== $paused ) {
			/* translators: %s: reason sending is paused */
			$fail['error'] = sprintf( __( 'Sending is paused: %s', 'springedge-sms' ), $paused );
			$fail['scope'] = 'paused';
			return $fail;
		}

		$unicode = self::needs_unicode( (string) $args['message'] );
		$fields  = array(
			self::PARAM_SENDER  => $sender,
			self::PARAM_TO      => (string) $args['to'],
			self::PARAM_MESSAGE => (string) $args['message'],
		);
		if ( $unicode ) {
			$fields[ self::PARAM_UNICODE ] = '1';
		}
		if ( '' !== (string) $args['label'] ) {
			$fields[ self::PARAM_LABEL ] = (string) $args['label'];
			if ( Springedge_Sms_Settings::callback_is_public() ) {
				$fields[ self::PARAM_CALLBACK ] = Springedge_Sms_Settings::callback_url();
			}
		}

		$res = self::request( self::PATH_SEND, $fields, $key );
		$out = array_merge( $fail, array_intersect_key( $res, $fail ) );

		$out['unicode'] = $unicode;
		if ( $res['ok'] ) {
			$data = is_array( $res['data'] ) ? $res['data'] : array();
			$id   = isset( $data['MessageIDs'] ) && is_scalar( $data['MessageIDs'] ) ? (string) $data['MessageIDs'] : '';
			if ( '' === $id || ! isset( $data['status'] ) ) {
				$out['ok']    = false;
				$out['scope'] = 'unknown';
				$out['error'] = __( 'Spring Edge did not confirm the message (no MessageIDs in the reply).', 'springedge-sms' );
				return $out;
			}
			$out['message_id'] = $id;
			$out['status']     = strtoupper( (string) $data['status'] );
			return $out;
		}
		if ( 'account' === $res['scope'] ) {
			self::halt( $res['error'], self::HALT_SECONDS );
		} elseif ( 'rate_limit' === $res['scope'] ) {
			self::halt( $res['error'], $res['retry_after'] );
		}
		return $out;
	}

	/**
	 * Read the credit balance.
	 *
	 * @param string $key_override Optional key.
	 * @return array {ok, error, balance}
	 */
	public static function balance( $key_override = '' ) {
		$res = self::request( self::PATH_CREDIT, array(), self::key( $key_override ) );
		if ( ! $res['ok'] ) {
			return array(
				'ok'      => false,
				'error'   => $res['error'],
				'balance' => '',
			);
		}
		if ( is_array( $res['data'] ) && isset( $res['data']['credits'] ) && is_scalar( $res['data']['credits'] ) ) {
			return array(
				'ok'      => true,
				'error'   => '',
				'balance' => (string) $res['data']['credits'],
			);
		}
		return array(
			'ok'      => false,
			'error'   => __( 'The balance response did not contain a credits value.', 'springedge-sms' ),
			'balance' => '',
		);
	}

	/**
	 * Delivery status of one message (status/message).
	 *
	 * @param string $message_id Message id from the send reply.
	 * @return array {ok, error, status, retry_after}
	 */
	public static function message_status( $message_id ) {
		$res = self::request( self::PATH_STATUS, array( 'messageid' => (string) $message_id ), self::key() );
		$out = array(
			'ok'          => false,
			'error'       => $res['error'],
			'status'      => '',
			'retry_after' => $res['retry_after'],
		);
		if ( ! $res['ok'] ) {
			return $out;
		}
		$data = $res['data'];
		if ( is_array( $data ) && isset( $data[0] ) && is_array( $data[0] ) ) {
			$data = $data[0];
		}
		if ( is_array( $data ) && isset( $data['status'] ) && is_scalar( $data['status'] ) ) {
			$out['ok']     = true;
			$out['error']  = '';
			$out['status'] = strtoupper( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $data['status'] ) );
			return $out;
		}
		$out['error'] = __( 'The status reply did not contain a status.', 'springedge-sms' );
		return $out;
	}

	/**
	 * Sender headers on the account, cached.
	 *
	 * @param bool   $refresh      Bypass the cache (still limited to one live call per 10 seconds).
	 * @param string $key_override Optional key.
	 * @return array {ok, error, headers: [{name, type, templates}]}
	 */
	public static function headers( $refresh = false, $key_override = '' ) {
		$key    = self::key( $key_override );
		$cached = self::cache_get( 'headers', $key );
		if ( $cached && ( ! $refresh || time() - (int) $cached['at'] < 10 ) ) {
			return array(
				'ok'      => true,
				'error'   => '',
				'headers' => $cached['items'],
			);
		}
		$res = self::request( self::PATH_HEADERS, array(), $key );
		if ( ! $res['ok'] ) {
			return array(
				'ok'      => false,
				'error'   => $res['error'],
				'headers' => array(),
			);
		}
		$list  = is_array( $res['data'] ) && isset( $res['data']['headers'] ) && is_array( $res['data']['headers'] ) ? $res['data']['headers'] : array();
		$items = array();
		foreach ( $list as $h ) {
			if ( ! is_array( $h ) || empty( $h['header_name'] ) ) {
				continue;
			}
			$items[] = array(
				'name'      => sanitize_text_field( (string) $h['header_name'] ),
				'type'      => isset( $h['type'] ) ? sanitize_text_field( (string) $h['type'] ) : '',
				'templates' => isset( $h['templates'] ) ? (int) $h['templates'] : 0,
			);
		}
		self::cache_set( 'headers', $key, $items );
		return array(
			'ok'      => true,
			'error'   => '',
			'headers' => $items,
		);
	}

	/**
	 * Approved templates of one header, cached.
	 *
	 * @param string $sender       Header name.
	 * @param bool   $refresh      Bypass the cache (limited to one live call per 10 seconds).
	 * @param string $key_override Optional key.
	 * @return array {ok, error, templates: string[]}
	 */
	public static function templates( $sender, $refresh = false, $key_override = '' ) {
		$key    = self::key( $key_override );
		$sender = (string) $sender;
		$cached = self::cache_get( 'tpl_' . md5( $sender ), $key );
		if ( $cached && ( ! $refresh || time() - (int) $cached['at'] < 10 ) ) {
			return array(
				'ok'        => true,
				'error'     => '',
				'templates' => $cached['items'],
			);
		}
		$res = self::request( self::PATH_TEMPLATES, array( self::PARAM_SENDER => $sender ), $key );
		if ( ! $res['ok'] ) {
			return array(
				'ok'        => false,
				'error'     => $res['error'],
				'templates' => array(),
			);
		}
		$list  = is_array( $res['data'] ) && isset( $res['data']['templates'] ) && is_array( $res['data']['templates'] ) ? $res['data']['templates'] : array();
		$items = array();
		foreach ( $list as $t ) {
			$text = is_array( $t ) && isset( $t['template_text'] ) ? (string) $t['template_text'] : ( is_string( $t ) ? $t : '' );
			$text = sanitize_textarea_field( $text );
			if ( '' !== $text ) {
				$items[] = $text;
			}
		}
		self::cache_set( 'tpl_' . md5( $sender ), $key, $items );
		return array(
			'ok'        => true,
			'error'     => '',
			'templates' => $items,
		);
	}

	/**
	 * Cached templates for a sender without any API call (array() when none).
	 *
	 * @param string $sender Header name.
	 * @return string[]
	 */
	public static function cached_templates( $sender ) {
		$cached = self::cache_get( 'tpl_' . md5( (string) $sender ), Springedge_Sms_Settings::api_key() );
		return $cached ? $cached['items'] : array();
	}

	/**
	 * Cached headers without any API call (array() when none).
	 *
	 * @return array
	 */
	public static function cached_headers() {
		$cached = self::cache_get( 'headers', Springedge_Sms_Settings::api_key() );
		return $cached ? $cached['items'] : array();
	}

	/**
	 * Cache name: bound to the key and base URL so changing either starts fresh.
	 *
	 * @param string $name Short name.
	 * @param string $key  API key.
	 * @return string
	 */
	private static function cache_name( $name, $key ) {
		return 'springedge_sms_c_' . $name . '_' . substr( md5( $key . '|' . self::base_url() ), 0, 12 );
	}

	/**
	 * Read a cache entry.
	 *
	 * @param string $name Short name.
	 * @param string $key  API key.
	 * @return array|false {at, items}
	 */
	private static function cache_get( $name, $key ) {
		if ( '' === $key ) {
			return false;
		}
		$v = get_transient( self::cache_name( $name, $key ) );
		return is_array( $v ) && isset( $v['items'], $v['at'] ) ? $v : false;
	}

	/**
	 * Write a cache entry (1 hour).
	 *
	 * @param string $name  Short name.
	 * @param string $key   API key.
	 * @param array  $items Items.
	 */
	private static function cache_set( $name, $key, array $items ) {
		set_transient(
			self::cache_name( $name, $key ),
			array(
				'at'    => time(),
				'items' => $items,
			),
			HOUR_IN_SECONDS
		);
	}
}
