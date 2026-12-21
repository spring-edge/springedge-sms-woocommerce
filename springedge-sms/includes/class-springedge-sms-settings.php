<?php
/**
 * Settings accessors, save-time sanitising and the admin AJAX endpoints.
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads plugin options. The settings screen lives in class-springedge-sms-settings-page.php.
 */
class Springedge_Sms_Settings {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_springedge_sms_test_sms', array( __CLASS__, 'ajax_test_sms' ) );
		add_action( 'wp_ajax_springedge_sms_balance', array( __CLASS__, 'ajax_balance' ) );
		add_action( 'wp_ajax_springedge_sms_headers', array( __CLASS__, 'ajax_headers' ) );
		add_action( 'wp_ajax_springedge_sms_templates', array( __CLASS__, 'ajax_templates' ) );
		add_action( 'wp_ajax_springedge_sms_refresh_status', array( __CLASS__, 'ajax_refresh_status' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_springedge_sms_api_key_input', array( __CLASS__, 'save_api_key' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option', array( __CLASS__, 'sanitize_option' ), 10, 3 );
	}

	/**
	 * Events that can send an SMS: key => label. "shipped" needs a custom order
	 * status with the slug "shipped" (many shipping plugins add one).
	 *
	 * @return array
	 */
	public static function events() {
		return array(
			'processing'      => __( 'Order processing', 'springedge-sms' ),
			'on_hold'         => __( 'Order on hold', 'springedge-sms' ),
			'completed'       => __( 'Order completed', 'springedge-sms' ),
			'cancelled'       => __( 'Order cancelled', 'springedge-sms' ),
			'refunded'        => __( 'Order refunded', 'springedge-sms' ),
			'failed'          => __( 'Order failed', 'springedge-sms' ),
			'shipped'         => __( 'Order shipped (custom status "shipped")', 'springedge-sms' ),
			'admin_new_order' => __( 'New order alert to the admin phone', 'springedge-sms' ),
		);
	}

	/**
	 * Default message text per event.
	 *
	 * @param string $key Event key.
	 * @return string
	 */
	public static function default_message( $key ) {
		if ( 'admin_new_order' === $key ) {
			return 'New order #{order_id} from {customer_name}, total {order_total}. - {site_name}';
		}
		if ( 'shipped' === $key ) {
			return 'Hi {customer_name}, your order #{order_id} has been shipped. Track it here: {tracking_url} - {site_name}';
		}
		return 'Hi {customer_name}, your order #{order_id} is now {order_status}. Total {order_total}. - {site_name}';
	}

	/**
	 * Read an event spec.
	 *
	 * @param string $key Event key.
	 * @return array {enabled, message}
	 */
	public static function get_event( $key ) {
		$p = 'springedge_sms_' . $key . '_';
		return array(
			'enabled' => 'yes' === get_option( $p . 'enabled', 'no' ),
			'message' => (string) get_option( $p . 'message', self::default_message( $key ) ),
		);
	}

	/**
	 * Template picker state for a message key (an event key or "otp").
	 *
	 * @param string $key Message key.
	 * @return array {mode, template, slots}
	 */
	public static function get_template_spec( $key ) {
		$p     = 'springedge_sms_' . $key . '_';
		$slots = get_option( $p . 'slots', array() );
		return array(
			'mode'     => 'template' === get_option( $p . 'mode', 'manual' ) ? 'template' : 'manual',
			'template' => (string) get_option( $p . 'template', '' ),
			'slots'    => is_array( $slots ) ? array_values( array_map( 'strval', $slots ) ) : array(),
		);
	}

	/**
	 * Saved API key (never printed back to the screen).
	 *
	 * @return string
	 */
	public static function api_key() {
		return trim( (string) get_option( 'springedge_sms_api_key', '' ) );
	}

	/**
	 * Advanced override of the Spring Edge address, no trailing slash. Empty
	 * (the default) means the fixed https://web.springedge.com. '' also when
	 * the saved value uses a scheme that is not allowed.
	 *
	 * @return string
	 */
	public static function service_url() {
		return self::clean_service_url( (string) get_option( 'springedge_sms_service_url', '' ) );
	}

	/**
	 * Sender ID.
	 *
	 * @return string
	 */
	public static function sender_id() {
		return trim( (string) get_option( 'springedge_sms_sender_id', '' ) );
	}

	/**
	 * Default country code (digits).
	 *
	 * @return string
	 */
	public static function country_code() {
		return self::sanitize_country_code( (string) get_option( 'springedge_sms_country_code', '91' ) );
	}

	/**
	 * Admin phone, normalised ('' when not set or invalid).
	 *
	 * @return string
	 */
	public static function admin_phone() {
		return Springedge_Sms_Phone::normalize( (string) get_option( 'springedge_sms_admin_phone', '' ), self::country_code() );
	}

	/**
	 * Log retention in days (0 keeps everything).
	 *
	 * @return int
	 */
	public static function retention_days() {
		return absint( get_option( 'springedge_sms_log_retention', 30 ) );
	}

	/**
	 * Secret token used in the delivery report URL.
	 *
	 * @return string
	 */
	public static function callback_secret() {
		$secret = (string) get_option( 'springedge_sms_callback_secret', '' );
		if ( '' === $secret ) {
			$secret = wp_generate_password( 32, false, false );
			update_option( 'springedge_sms_callback_secret', $secret, false );
		}
		return $secret;
	}

	/**
	 * Delivery report URL given to Spring Edge as callbackurl.
	 *
	 * @return string
	 */
	public static function callback_url() {
		return rest_url( 'springedge-sms/v1/dlr/' . self::callback_secret() );
	}

	/**
	 * Whether Spring Edge can reach the delivery report URL. Spring Edge refuses the
	 * whole send ("Invalid callback URL") for a local or private address, so such
	 * sites send without it and use Refresh status instead.
	 *
	 * @return bool
	 */
	public static function callback_is_public() {
		$host   = strtolower( (string) wp_parse_url( self::callback_url(), PHP_URL_HOST ) );
		$public = '' !== $host
			&& 'localhost' !== $host
			&& ! preg_match( '/\.(localhost|local|test|example|invalid|internal|lan)$/', $host )
			&& ( ! filter_var( $host, FILTER_VALIDATE_IP )
				|| filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) );
		/**
		 * Filters whether the delivery report URL is sent with each SMS.
		 *
		 * @param bool $public True when the site address looks public.
		 */
		return (bool) apply_filters( 'springedge_sms_send_callback', $public );
	}

	/**
	 * URL schemes accepted for the service URL. https only by default; a local
	 * test environment may allow http through this filter.
	 *
	 * @return string[]
	 */
	public static function allowed_protocols() {
		$protocols = apply_filters( 'springedge_sms_allowed_url_protocols', array( 'https' ) );
		return is_array( $protocols ) && $protocols ? array_values( $protocols ) : array( 'https' );
	}

	/**
	 * Clean a service URL: allowed scheme only, no trailing slash. Empty when not allowed.
	 *
	 * @param string $url Raw URL.
	 * @return string
	 */
	public static function clean_service_url( $url ) {
		return untrailingslashit( esc_url_raw( trim( (string) $url ), self::allowed_protocols() ) );
	}

	/**
	 * Keep digits only; fall back to 91.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function sanitize_country_code( $value ) {
		$digits = preg_replace( '/\D+/', '', (string) $value );
		return ( '' === $digits || strlen( $digits ) > 4 ) ? '91' : $digits;
	}

	/**
	 * Save filter for the API key input. Stores a non-empty value in the real
	 * option and always returns '' so the key is never printed back. A blank
	 * input keeps the old key.
	 *
	 * @param string $value Submitted value.
	 * @return string
	 */
	public static function save_api_key( $value ) {
		$value = trim( sanitize_text_field( (string) $value ) );
		if ( '' !== $value && current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			update_option( 'springedge_sms_api_key', $value, false );
			Springedge_Sms_Api::resume();
		}
		return '';
	}

	/**
	 * Save-time sanitiser for our fields.
	 *
	 * @param mixed $value     Value WooCommerce would store.
	 * @param array $option    Field definition.
	 * @param mixed $raw_value Raw submitted value.
	 * @return mixed
	 */
	public static function sanitize_option( $value, $option, $raw_value ) {
		$id = isset( $option['id'] ) ? (string) $option['id'] : '';
		if ( 0 !== strpos( $id, 'springedge_sms_' ) ) {
			return $value;
		}
		$raw = is_scalar( $raw_value ) ? (string) $raw_value : '';

		if ( 'springedge_sms_service_url' === $id ) {
			if ( '' === trim( $raw ) ) {
				return '';
			}
			$clean = self::clean_service_url( $raw );
			if ( '' !== $clean ) {
				return $clean;
			}
			WC_Admin_Settings::add_error(
				sprintf(
					/* translators: %s: allowed URL schemes, e.g. https */
					__( 'The advanced address override was not saved. It must start with: %s', 'springedge-sms' ),
					implode( ', ', array_map( 'esc_html', self::allowed_protocols() ) )
				)
			);
			return (string) get_option( 'springedge_sms_service_url', '' );
		}
		if ( 'springedge_sms_country_code' === $id ) {
			return self::sanitize_country_code( $raw );
		}
		if ( 'springedge_sms_admin_phone' === $id ) {
			return Springedge_Sms_Phone::normalize( $raw, self::country_code() );
		}
		if ( 'springedge_sms_log_retention' === $id ) {
			return (string) absint( $raw );
		}
		if ( 'springedge_sms_sender_id' === $id ) {
			Springedge_Sms_Api::resume();
			return substr( preg_replace( '/[^A-Za-z0-9]/', '', $raw ), 0, 11 );
		}
		if ( preg_match( '/^springedge_sms_(.+)_mode$/', $id ) ) {
			return 'template' === $raw ? 'template' : 'manual';
		}
		if ( preg_match( '/^springedge_sms_(.+)_template$/', $id ) ) {
			return sanitize_textarea_field( $raw );
		}
		if ( preg_match( '/^springedge_sms_(.+)_slots$/', $id ) ) {
			$out = array();
			if ( is_array( $raw_value ) ) {
				foreach ( array_slice( $raw_value, 0, 20 ) as $slot ) {
					$out[] = is_scalar( $slot ) ? trim( preg_replace( '/[\r\n\t]+/', ' ', sanitize_text_field( (string) $slot ) ) ) : '';
				}
			}
			return $out;
		}
		if ( preg_match( '/^springedge_sms_(.+)_message$/', $id, $m ) ) {
			return self::sanitize_message( $m[1], $id, sanitize_textarea_field( $raw ) );
		}
		return $value;
	}

	/**
	 * Final text of a message field. In template mode the text is composed from
	 * the chosen approved template and the slot inputs; in manual mode it is the
	 * typed text, checked against the cached templates when there are any.
	 *
	 * @param string $key  Message key.
	 * @param string $id   Option id.
	 * @param string $typed Text typed into the textarea.
	 * @return string
	 */
	private static function sanitize_message( $key, $id, $typed ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the settings nonce before saving.
		$mode     = isset( $_POST[ 'springedge_sms_' . $key . '_mode' ] ) && 'template' === sanitize_key( wp_unslash( $_POST[ 'springedge_sms_' . $key . '_mode' ] ) ) ? 'template' : 'manual';
		$template = isset( $_POST[ 'springedge_sms_' . $key . '_template' ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ 'springedge_sms_' . $key . '_template' ] ) ) : '';
		$slots    = isset( $_POST[ 'springedge_sms_' . $key . '_slots' ] ) && is_array( $_POST[ 'springedge_sms_' . $key . '_slots' ] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST[ 'springedge_sms_' . $key . '_slots' ] ) ) : array();
		$enabled  = isset( $_POST[ 'springedge_sms_' . $key . '_enabled' ] );
		// phpcs:enable

		if ( 'template' === $mode ) {
			$count = '' === $template ? 0 : Springedge_Sms_Template::slot_count( $template );
			$empty = false;
			for ( $i = 0; $i < $count; $i++ ) {
				if ( ! isset( $slots[ $i ] ) || '' === trim( (string) $slots[ $i ] ) ) {
					$empty = true;
				}
			}
			if ( '' === $template || $empty ) {
				WC_Admin_Settings::add_error(
					sprintf(
						/* translators: %s: message key such as processing or otp */
						__( 'The "%s" message was not changed: choose an approved template and fill every slot.', 'springedge-sms' ),
						esc_html( $key )
					)
				);
				return (string) get_option( $id, '' );
			}
			$message = Springedge_Sms_Template::compose( $template, $slots );
			if ( ! Springedge_Sms_Template::matches( $template, $message ) ) {
				WC_Admin_Settings::add_error(
					sprintf(
						/* translators: %s: message key such as processing or otp */
						__( 'The "%s" message was not changed: it does not match the template structure.', 'springedge-sms' ),
						esc_html( $key )
					)
				);
				return (string) get_option( $id, '' );
			}
			return sanitize_textarea_field( $message );
		}

		$cached = Springedge_Sms_Api::cached_templates( self::sender_id() );
		if ( $enabled && $cached && '' !== $typed && ! Springedge_Sms_Template::matches_any( $cached, $typed ) ) {
			WC_Admin_Settings::add_error(
				sprintf(
					/* translators: %s: message key such as processing or otp */
					__( 'The "%s" message was saved, but it does not match any approved template of your sender. Spring Edge will reject it with "Invalid Template Match". Pick a template instead.', 'springedge-sms' ),
					esc_html( $key )
				)
			);
		}
		return $typed;
	}

	/**
	 * Load the admin script on this tab only.
	 */
	public static function enqueue() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab check.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( 'springedge_sms' !== $tab ) {
			return;
		}
		wp_enqueue_script( 'springedge-sms-admin', SPRINGEDGE_SMS_URL . 'assets/js/admin.js', array(), SPRINGEDGE_SMS_VERSION, true );
		wp_localize_script(
			'springedge-sms-admin',
			'springedgeSmsAdmin',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( 'springedge_sms_admin' ),
				'autoBalance' => ( '' !== self::api_key() ),
				'sender'      => self::sender_id(),
				'varToken'    => Springedge_Sms_Template::VAR_TOKEN,
				'i18n'        => array(
					'sending'   => __( 'Sending...', 'springedge-sms' ),
					'checking'  => __( 'Checking...', 'springedge-sms' ),
					'failed'    => __( 'Request failed.', 'springedge-sms' ),
					'balance'   => __( 'Credit balance:', 'springedge-sms' ),
					'loading'   => __( 'Loading...', 'springedge-sms' ),
					'pick'      => __( '-- choose an approved template --', 'springedge-sms' ),
					'pickSend'  => __( '-- choose a sender --', 'springedge-sms' ),
					'tpl'       => __( 'templates', 'springedge-sms' ),
					'slot'      => __( 'Slot', 'springedge-sms' ),
					'none'      => __( 'No templates found for this sender.', 'springedge-sms' ),
					'noHeader'  => __( 'No headers found on this account.', 'springedge-sms' ),
					'refreshed' => __( 'Statuses refreshed.', 'springedge-sms' ),
				),
			)
		);
	}

	/**
	 * Read the API key typed into the settings form (blank = use the saved one).
	 *
	 * @return string
	 */
	private static function posted_key() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
		return isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
	}

	/**
	 * Shared permission and nonce check for the admin AJAX endpoints.
	 */
	private static function guard() {
		check_ajax_referer( 'springedge_sms_admin', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'springedge-sms' ) ), 403 );
		}
	}

	/**
	 * AJAX: send a test SMS.
	 */
	public static function ajax_test_sms() {
		self::guard();
		$key = self::posted_key();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in guard().
		$phone   = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
		$message = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
		// phpcs:enable

		$to = Springedge_Sms_Phone::normalize( $phone, self::country_code() );
		if ( '' === $to ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid phone number.', 'springedge-sms' ) ) );
		}
		if ( '' === $message ) {
			$message = 'Test SMS from ' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . ' via Spring Edge SMS.';
		}

		$res = Springedge_Sms_Sender::send_now( $to, $message, 'test', 0, $key );
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		Springedge_Sms_Api::resume();
		wp_send_json_success( array( 'message' => __( 'Test SMS accepted by Spring Edge. Check the Delivery log for its status.', 'springedge-sms' ) ) );
	}

	/**
	 * AJAX: read the credit balance.
	 */
	public static function ajax_balance() {
		self::guard();
		$res = Springedge_Sms_Api::balance( self::posted_key() );
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		wp_send_json_success( array( 'balance' => $res['balance'] ) );
	}

	/**
	 * AJAX: load the sender headers (name, type, template count).
	 */
	public static function ajax_headers() {
		self::guard();
		$res = Springedge_Sms_Api::headers( true, self::posted_key() );
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		wp_send_json_success( array( 'headers' => $res['headers'] ) );
	}

	/**
	 * AJAX: load the approved templates of a sender.
	 */
	public static function ajax_templates() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$sender = isset( $_POST['sender'] ) ? substr( preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_POST['sender'] ) ) ), 0, 11 ) : '';
		if ( '' === $sender ) {
			$sender = self::sender_id();
		}
		if ( '' === $sender ) {
			wp_send_json_error( array( 'message' => __( 'Choose or enter a sender ID first.', 'springedge-sms' ) ) );
		}
		$res = Springedge_Sms_Api::templates( $sender, true, self::posted_key() );
		if ( ! $res['ok'] ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		wp_send_json_success(
			array(
				'sender'    => $sender,
				'templates' => $res['templates'],
			)
		);
	}

	/**
	 * AJAX: ask Spring Edge for the status of log rows still AWAITED-DLR.
	 */
	public static function ajax_refresh_status() {
		self::guard();
		$out             = Springedge_Sms_Log::refresh_awaiting( 30 );
		$wa              = Springedge_Sms_WhatsApp::refresh_status( 30 );
		$out['checked'] += $wa['checked'];
		$out['updated'] += $wa['updated'];
		if ( '' === $out['error'] ) {
			$out['error'] = $wa['error'];
		}
		if ( $out['error'] && 0 === $out['checked'] ) {
			wp_send_json_error( array( 'message' => $out['error'] ) );
		}
		wp_send_json_success( $out );
	}
}
