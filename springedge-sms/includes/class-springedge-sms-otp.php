<?php
/**
 * One-time passwords: COD order verification at checkout.
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

/**
 * The plugin generates the code, stores only a hash in a transient and sends it
 * as a normal SMS. Limits: 6 digits, 5 minutes, 3 attempts, 30 second resend
 * cooldown, per-phone and per-IP hourly send limits.
 */
class Springedge_Sms_Otp {

	const CONTEXT_COD = 'cod';

	const MAX_ATTEMPTS = 3;
	const PHONE_LIMIT  = 5;
	const IP_LIMIT     = 10;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_nopriv_springedge_sms_otp_send', array( __CLASS__, 'ajax_send' ) );
		add_action( 'wp_ajax_springedge_sms_otp_send', array( __CLASS__, 'ajax_send' ) );
		add_action( 'wp_ajax_nopriv_springedge_sms_otp_verify', array( __CLASS__, 'ajax_verify' ) );
		add_action( 'wp_ajax_springedge_sms_otp_verify', array( __CLASS__, 'ajax_verify' ) );

		if ( self::cod_enabled() ) {
			add_action( 'woocommerce_after_checkout_billing_form', array( __CLASS__, 'render_cod_box' ) );
			add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_checkout' ), 10, 2 );
			add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'clear_verified' ), 5 );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		}
	}

	/**
	 * COD verification switched on.
	 *
	 * @return bool
	 */
	public static function cod_enabled() {
		return 'yes' === get_option( 'springedge_sms_otp_cod_enabled', 'no' );
	}

	/**
	 * Lifetime of a code in seconds.
	 *
	 * @return int
	 */
	public static function ttl() {
		return max( 1, (int) apply_filters( 'springedge_sms_otp_ttl', 300 ) );
	}

	/**
	 * Seconds before another code may be requested.
	 *
	 * @return int
	 */
	public static function cooldown() {
		return max( 1, (int) apply_filters( 'springedge_sms_otp_cooldown', 30 ) );
	}

	/**
	 * Message template for the OTP SMS.
	 *
	 * @return string
	 */
	public static function message_template() {
		$msg = (string) get_option( 'springedge_sms_otp_message', '' );
		return '' === $msg ? self::default_message() : $msg;
	}

	/**
	 * Default OTP message.
	 *
	 * @return string
	 */
	public static function default_message() {
		return '{otp} is your OTP for {site_name}. It is valid for 5 minutes. Do not share it with anyone.';
	}

	/**
	 * Client IP. Only REMOTE_ADDR is trusted; forwarded headers can be forged.
	 *
	 * @return string
	 */
	private static function ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return (string) apply_filters( 'springedge_sms_client_ip', $ip );
	}

	/**
	 * Transient key for a code.
	 *
	 * @param string $context Context.
	 * @param string $phone   Normalised phone.
	 * @return string
	 */
	private static function code_key( $context, $phone ) {
		return 'springedge_sms_otp_' . md5( $context . '|' . $phone );
	}

	/**
	 * Hash a code. The code is never stored in clear text.
	 *
	 * @param string $otp     Code.
	 * @param string $context Context.
	 * @param string $phone   Phone.
	 * @return string
	 */
	private static function hash( $otp, $context, $phone ) {
		return hash_hmac( 'sha256', $otp . '|' . $context . '|' . $phone, wp_salt( 'auth' ) );
	}

	/**
	 * Count a send against an hourly bucket. Returns false when over the limit.
	 *
	 * @param string $bucket Bucket id.
	 * @param int    $limit  Max sends per hour.
	 * @return bool
	 */
	private static function within_limit( $bucket, $limit ) {
		$key   = 'springedge_sms_rl_' . md5( $bucket );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * Create and send a code.
	 *
	 * @param string $context Context (cod).
	 * @param string $phone   Normalised phone.
	 * @return array {ok, message, wait}
	 */
	public static function request( $context, $phone ) {
		if ( ! self::within_limit( 'ip|' . self::ip(), self::IP_LIMIT ) ) {
			return self::result( false, __( 'Too many requests. Please try again later.', 'springedge-sms' ) );
		}
		$cd_key = 'springedge_sms_cd_' . md5( $context . '|' . $phone );
		$until  = (int) get_transient( $cd_key );
		if ( $until > time() ) {
			/* translators: %d: seconds */
			return self::result( false, sprintf( __( 'Please wait %d seconds before requesting another code.', 'springedge-sms' ), $until - time() ), $until - time() );
		}
		if ( ! self::within_limit( 'phone|' . $phone, self::PHONE_LIMIT ) ) {
			return self::result( false, __( 'Too many codes were requested for this number. Please try again later.', 'springedge-sms' ) );
		}
		set_transient( $cd_key, time() + self::cooldown(), self::cooldown() );

		$otp = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		set_transient(
			self::code_key( $context, $phone ),
			array(
				'hash'     => self::hash( $otp, $context, $phone ),
				'attempts' => 0,
				'expires'  => time() + self::ttl(),
			),
			self::ttl()
		);

		$message = Springedge_Sms_Placeholders::substitute(
			self::message_template(),
			array(
				'otp'       => $otp,
				'site_name' => Springedge_Sms_Placeholders::site_name(),
			)
		);
		$sent    = Springedge_Sms_Sender::send_now( $phone, $message, 'otp_' . $context );
		if ( ! $sent['ok'] ) {
			delete_transient( self::code_key( $context, $phone ) );
			delete_transient( $cd_key );
			return self::result( false, __( 'The code could not be sent. Please try again.', 'springedge-sms' ) );
		}
		return self::result( true, '', self::cooldown() );
	}

	/**
	 * Check a submitted code.
	 *
	 * @param string $context Context.
	 * @param string $phone   Normalised phone.
	 * @param string $code    Submitted code.
	 * @return array {ok, message, wait}
	 */
	public static function verify( $context, $phone, $code ) {
		$key  = self::code_key( $context, $phone );
		$data = get_transient( $key );
		if ( ! is_array( $data ) || empty( $data['hash'] ) || (int) $data['expires'] <= time() ) {
			delete_transient( $key );
			return self::result( false, __( 'The code has expired or was not requested. Please request a new one.', 'springedge-sms' ) );
		}
		if ( (int) $data['attempts'] >= self::MAX_ATTEMPTS ) {
			delete_transient( $key );
			return self::result( false, __( 'Too many wrong attempts. Please request a new code.', 'springedge-sms' ) );
		}
		$code = preg_replace( '/\D+/', '', (string) $code );
		if ( 6 === strlen( $code ) && hash_equals( (string) $data['hash'], self::hash( $code, $context, $phone ) ) ) {
			delete_transient( $key );
			return self::result( true, '' );
		}
		$data['attempts'] = (int) $data['attempts'] + 1;
		if ( $data['attempts'] >= self::MAX_ATTEMPTS ) {
			delete_transient( $key );
			return self::result( false, __( 'Too many wrong attempts. Please request a new code.', 'springedge-sms' ) );
		}
		set_transient( $key, $data, max( 1, (int) $data['expires'] - time() ) );
		return self::result( false, __( 'Wrong code. Please try again.', 'springedge-sms' ) );
	}

	/**
	 * Build a result array.
	 *
	 * @param bool   $ok      Success.
	 * @param string $message Message for the customer.
	 * @param int    $wait    Seconds until resend.
	 * @return array
	 */
	private static function result( $ok, $message, $wait = 0 ) {
		return array(
			'ok'      => $ok,
			'message' => $message,
			'wait'    => (int) $wait,
		);
	}

	/**
	 * Read and validate the posted context and phone.
	 *
	 * @return array {context, phone}
	 */
	private static function posted() {
		check_ajax_referer( 'springedge_sms_otp', 'nonce' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$context = isset( $_POST['context'] ) ? sanitize_key( wp_unslash( $_POST['context'] ) ) : '';
		$phone   = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
		// phpcs:enable
		if ( self::CONTEXT_COD !== $context || ! self::cod_enabled() ) {
			wp_send_json_error( array( 'message' => __( 'OTP is not enabled.', 'springedge-sms' ) ), 400 );
		}
		$normalized = Springedge_Sms_Phone::normalize( $phone, Springedge_Sms_Settings::country_code() );
		if ( '' === $normalized ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid phone number.', 'springedge-sms' ) ) );
		}
		return array(
			'context' => $context,
			'phone'   => $normalized,
		);
	}

	/**
	 * AJAX: send a code.
	 */
	public static function ajax_send() {
		$in  = self::posted();
		$res = self::request( $in['context'], $in['phone'] );
		if ( ! $res['ok'] ) {
			wp_send_json_error(
				array(
					'message' => $res['message'],
					'wait'    => $res['wait'],
				)
			);
		}
		wp_send_json_success(
			array(
				'message' => __( 'A code has been sent to your phone.', 'springedge-sms' ),
				'wait'    => $res['wait'],
			)
		);
	}

	/**
	 * AJAX: verify a code.
	 */
	public static function ajax_verify() {
		$in = self::posted();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in posted().
		$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		$res  = self::verify( $in['context'], $in['phone'], $code );
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['message'] ) );
		}

		if ( function_exists( 'WC' ) && WC()->session ) {
			if ( ! WC()->session->has_session() ) {
				WC()->session->set_customer_session_cookie( true );
			}
			WC()->session->set(
				'springedge_sms_verified',
				array(
					'phone' => $in['phone'],
					'time'  => time(),
				)
			);
		}
		wp_send_json_success( array( 'message' => __( 'Phone number verified.', 'springedge-sms' ) ) );
	}

	/**
	 * Server-side gate: a COD order cannot be placed unless this phone was verified.
	 *
	 * @param array    $data   Posted checkout data.
	 * @param WP_Error $errors Validation errors.
	 */
	public static function validate_checkout( $data, $errors ) {
		if ( ! isset( $data['payment_method'] ) || 'cod' !== $data['payment_method'] ) {
			return;
		}
		$phone = Springedge_Sms_Phone::normalize( isset( $data['billing_phone'] ) ? (string) $data['billing_phone'] : '', Springedge_Sms_Settings::country_code() );
		$ok    = self::is_verified( $phone );
		if ( ! $ok ) {
			$errors->add( 'springedge_sms_otp', __( 'Please verify your phone number with the OTP before placing a Cash on Delivery order.', 'springedge-sms' ) );
		}
	}

	/**
	 * Whether the session holds a fresh verification for this phone.
	 *
	 * @param string $phone Normalised phone.
	 * @return bool
	 */
	public static function is_verified( $phone ) {
		if ( '' === $phone || ! function_exists( 'WC' ) || ! WC()->session ) {
			return false;
		}
		$v = WC()->session->get( 'springedge_sms_verified' );
		return is_array( $v ) && isset( $v['phone'], $v['time'] ) && $v['phone'] === $phone && ( time() - (int) $v['time'] ) < 30 * MINUTE_IN_SECONDS;
	}

	/**
	 * Forget the verification once an order is created.
	 */
	public static function clear_verified() {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'springedge_sms_verified', null );
		}
	}

	/**
	 * Load the front-end script where it is needed.
	 */
	public static function enqueue() {
		if ( ! self::cod_enabled() || ! is_checkout() || is_order_received_page() ) {
			return;
		}
		wp_enqueue_script( 'springedge-sms-otp', SPRINGEDGE_SMS_URL . 'assets/js/otp.js', array(), SPRINGEDGE_SMS_VERSION, true );
		wp_localize_script(
			'springedge-sms-otp',
			'springedgeSmsOtp',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'springedge_sms_otp' ),
				'i18n'    => array(
					'sending'  => __( 'Sending...', 'springedge-sms' ),
					'checking' => __( 'Checking...', 'springedge-sms' ),
					'failed'   => __( 'Request failed. Please try again.', 'springedge-sms' ),
					'resend'   => __( 'Resend code', 'springedge-sms' ),
					/* translators: %d: seconds */
					'wait'     => __( 'Resend in %ds', 'springedge-sms' ),
				),
			)
		);
	}

	/**
	 * Classic checkout box, shown by the script when Cash on Delivery is chosen.
	 */
	public static function render_cod_box() {
		?>
		<div id="springedge-sms-cod" class="springedge-sms-otp" data-context="cod" style="display:none;margin:1em 0;padding:1em;border:1px solid #ddd;">
			<p><strong><?php esc_html_e( 'Verify your phone for Cash on Delivery', 'springedge-sms' ); ?></strong></p>
			<p>
				<button type="button" class="button springedge-sms-send"><?php esc_html_e( 'Send code to my phone', 'springedge-sms' ); ?></button>
			</p>
			<p>
				<input type="text" class="input-text springedge-sms-code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="<?php esc_attr_e( '6-digit code', 'springedge-sms' ); ?>" style="max-width:10em;" />
				<button type="button" class="button springedge-sms-verify"><?php esc_html_e( 'Verify', 'springedge-sms' ); ?></button>
			</p>
			<p class="springedge-sms-status" role="status"></p>
		</div>
		<?php
	}
}
