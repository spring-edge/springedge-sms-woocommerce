<?php
/**
 * WooCommerce > Settings > Spring Edge SMS tab.
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings tab with sections: Connection, Order SMS, OTP, Delivery log.
 */
class Springedge_Sms_Settings_Page extends WC_Settings_Page {

	const PER_PAGE = 20;

	/**
	 * Set up the tab.
	 */
	public function __construct() {
		$this->id    = 'springedge_sms';
		$this->label = __( 'Spring Edge SMS', 'springedge-sms' );
		parent::__construct();

		add_action( 'woocommerce_admin_field_springedge_sms_test', array( $this, 'render_test_row' ) );
		add_action( 'woocommerce_admin_field_springedge_sms_callback', array( $this, 'render_callback_row' ) );
		add_action( 'woocommerce_admin_field_springedge_sms_headers', array( $this, 'render_headers_row' ) );
		add_action( 'woocommerce_admin_field_springedge_sms_picker', array( $this, 'render_picker' ) );
		add_action( 'woocommerce_admin_field_springedge_sms_load_templates', array( $this, 'render_load_templates' ) );
		add_action( 'woocommerce_admin_field_springedge_sms_hidden', '__return_null' );
		add_action( 'woocommerce_admin_field_springedge_sms_wa_actions', array( $this, 'render_wa_actions' ) );
	}

	/**
	 * Sections.
	 *
	 * @return array
	 */
	public function get_sections() {
		return array(
			''         => __( 'Connection', 'springedge-sms' ),
			'orders'   => __( 'Order SMS', 'springedge-sms' ),
			'whatsapp' => __( 'WhatsApp', 'springedge-sms' ),
			'otp'      => __( 'OTP', 'springedge-sms' ),
			'log'      => __( 'Delivery log', 'springedge-sms' ),
		);
	}

	/**
	 * Output the section. The log is a table, everything else is a field list.
	 */
	public function output() {
		global $current_section, $hide_save_button;
		if ( 'log' === $current_section ) {
			$hide_save_button = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce's documented way to hide the Save button.
			$this->output_log();
			return;
		}
		parent::output();
	}

	/**
	 * Fields for a section.
	 *
	 * @param string $current_section Section id.
	 * @return array
	 */
	public function get_settings( $current_section = '' ) {
		if ( 'orders' === $current_section ) {
			$settings = $this->order_fields();
		} elseif ( 'whatsapp' === $current_section ) {
			$settings = $this->whatsapp_fields();
		} elseif ( 'otp' === $current_section ) {
			$settings = $this->otp_fields();
		} elseif ( 'log' === $current_section ) {
			$settings = array();
		} else {
			$settings = $this->connection_fields();
		}
		return apply_filters( 'springedge_sms_settings_fields', $settings, $current_section );
	}

	/**
	 * Connection fields.
	 *
	 * @return array
	 */
	private function connection_fields() {
		$saved = Springedge_Sms_Settings::api_key() !== '';
		return array(
			array(
				'title' => __( 'Spring Edge connection', 'springedge-sms' ),
				'type'  => 'title',
				'desc'  => sprintf(
					/* translators: %s: link to the Spring Edge site */
					__( 'Messages are sent through your own Spring Edge SMS account. No account yet? %s', 'springedge-sms' ),
					'<a href="https://www.springedge.com/signup" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Get a free test account', 'springedge-sms' ) . '</a>'
				),
				'id'    => 'springedge_sms_connection_section',
			),
			array(
				'title'             => __( 'API key', 'springedge-sms' ),
				'id'                => 'springedge_sms_api_key_input',
				'type'              => 'password',
				'default'           => '',
				'css'               => 'min-width:350px;',
				'desc'              => $saved ? __( 'A key is saved. Leave blank to keep it, or paste a new one to replace it.', 'springedge-sms' ) : __( 'Paste your Spring Edge API key.', 'springedge-sms' ),
				'custom_attributes' => array(
					'autocomplete' => 'new-password',
					'placeholder'  => $saved ? __( 'Saved', 'springedge-sms' ) : '',
				),
			),
			array(
				'title'   => __( 'Sender ID', 'springedge-sms' ),
				'id'      => 'springedge_sms_sender_id',
				'type'    => 'text',
				'default' => '',
				'css'     => 'width:140px;',
				'desc'    => __( 'Your approved sender ID (header). Type it, or use "Load headers" below to pick one from your account.', 'springedge-sms' ),
			),
			array(
				'type' => 'springedge_sms_headers',
				'id'   => 'springedge_sms_headers_row',
			),
			array(
				'title'   => __( 'Default country code', 'springedge-sms' ),
				'id'      => 'springedge_sms_country_code',
				'type'    => 'text',
				'default' => '91',
				'css'     => 'width:80px;',
				'desc'    => __( 'Added to 10-digit phone numbers. India is 91.', 'springedge-sms' ),
			),
			array(
				'title'   => __( 'Admin phone', 'springedge-sms' ),
				'id'      => 'springedge_sms_admin_phone',
				'type'    => 'text',
				'default' => '',
				'css'     => 'min-width:250px;',
				'desc'    => __( 'Receives the new-order alert.', 'springedge-sms' ),
			),
			array(
				'title'             => __( 'Log retention (days)', 'springedge-sms' ),
				'id'                => 'springedge_sms_log_retention',
				'type'              => 'number',
				'default'           => '30',
				'css'               => 'width:90px;',
				'custom_attributes' => array( 'min' => '0' ),
				'desc'              => __( 'Delivery log entries older than this are deleted daily. 0 keeps them forever.', 'springedge-sms' ),
			),
			array(
				'title'    => __( 'Advanced: address override', 'springedge-sms' ),
				'id'       => 'springedge_sms_service_url',
				'type'     => 'text',
				'default'  => '',
				'css'      => 'min-width:350px;',
				'desc'     => __( 'Leave empty. Messages go to https://web.springedge.com/api/ . Only fill this if Spring Edge support tells you to use a different address (must be https).', 'springedge-sms' ),
				'desc_tip' => false,
			),
			array(
				'type' => 'springedge_sms_callback',
				'id'   => 'springedge_sms_callback_row',
			),
			array(
				'type' => 'springedge_sms_test',
				'id'   => 'springedge_sms_test_row',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'springedge_sms_connection_section',
			),
		);
	}

	/**
	 * Order SMS fields: one block per event.
	 *
	 * @return array
	 */
	private function order_fields() {
		$settings = array(
			array(
				'title' => __( 'Order SMS', 'springedge-sms' ),
				'type'  => 'title',
				'desc'  => __( 'Placeholders: {customer_name} {order_id} {order_total} {order_status} {site_name} {tracking_url}. Pick an approved template for each message and fill its {#var#} slots with placeholders, or type the text yourself (it must then match an approved template exactly). Register your DLT entity, sender ID and templates with Spring Edge once; the plugin does not send DLT IDs. Messages with non-GSM characters are sent as Unicode automatically.', 'springedge-sms' ),
				'id'    => 'springedge_sms_orders_intro',
			),
			array(
				'type' => 'springedge_sms_load_templates',
				'id'   => 'springedge_sms_load_templates_row',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'springedge_sms_orders_intro',
			),
		);
		foreach ( Springedge_Sms_Settings::events() as $key => $label ) {
			$p        = 'springedge_sms_' . $key . '_';
			$settings = array_merge(
				$settings,
				array(
					array(
						'title' => $label,
						'type'  => 'title',
						'id'    => $p . 'section',
					),
					array(
						'title'   => __( 'Enable', 'springedge-sms' ),
						'id'      => $p . 'enabled',
						'type'    => 'checkbox',
						'default' => 'no',
						'desc'    => __( 'Send this SMS', 'springedge-sms' ),
					),
					array(
						'title'  => __( 'Template', 'springedge-sms' ),
						'id'     => $p . 'template',
						'type'   => 'springedge_sms_picker',
						'msgkey' => $key,
					),
					array(
						'id'   => $p . 'mode',
						'type' => 'springedge_sms_hidden',
					),
					array(
						'id'   => $p . 'slots',
						'type' => 'springedge_sms_hidden',
					),
					array(
						'title'   => __( 'Message', 'springedge-sms' ),
						'id'      => $p . 'message',
						'type'    => 'textarea',
						'default' => Springedge_Sms_Settings::default_message( $key ),
						'css'     => 'min-width:350px;height:70px;',
						'desc'    => __( 'The text that is sent. With an approved template it is built from the slots above; otherwise type it so that it matches an approved template exactly.', 'springedge-sms' ),
					),
				),
				$this->event_whatsapp_fields( $p ),
				array(
					array(
						'type' => 'sectionend',
						'id'   => $p . 'section',
					),
				)
			);
		}
		return $settings;
	}

	/**
	 * WhatsApp fields of one order event (shown on the Order SMS tab).
	 *
	 * @param string $p Option prefix of the event.
	 * @return array
	 */
	private function event_whatsapp_fields( $p ) {
		$options = array( '' => __( '- choose a WhatsApp template -', 'springedge-sms' ) );
		$cached  = get_transient( Springedge_Sms_WhatsApp::TEMPLATES_TRANSIENT );
		foreach ( is_array( $cached ) ? $cached : array() as $t ) {
			if ( isset( $t['name'], $t['language'] ) ) {
				$options[ $t['name'] . '|' . $t['language'] ] = $t['name'] . ' (' . $t['language'] . ', ' . ( isset( $t['category'] ) ? strtolower( (string) $t['category'] ) : '' ) . ')';
			}
		}
		$current = (string) get_option( $p . 'wa_template', '' );
		if ( '' !== $current && ! isset( $options[ $current ] ) ) {
			$options[ $current ] = $current;
		}
		return array(
			array(
				'title'   => __( 'Send by', 'springedge-sms' ),
				'id'      => $p . 'channel',
				'type'    => 'select',
				'default' => 'sms',
				'options' => Springedge_Sms_WhatsApp::channels(),
				'desc'    => __( 'SMS keeps working as before. WhatsApp needs the WhatsApp tab filled in and a template below.', 'springedge-sms' ),
			),
			array(
				'title'   => __( 'WhatsApp template', 'springedge-sms' ),
				'id'      => $p . 'wa_template',
				'type'    => 'select',
				'default' => '',
				'options' => $options,
			),
			array(
				'title'   => __( 'WhatsApp values', 'springedge-sms' ),
				'id'      => $p . 'wa_values',
				'type'    => 'textarea',
				'default' => '',
				'css'     => 'min-width:350px;height:60px;',
				'desc'    => __( 'One line per template variable, in order, using the placeholders above, e.g. {customer_name} then {order_id}. For named variables: first_name = {customer_name}.', 'springedge-sms' ),
			),
			array(
				'title'   => __( 'WhatsApp header', 'springedge-sms' ),
				'id'      => $p . 'wa_header',
				'type'    => 'text',
				'default' => '',
				'desc'    => __( 'Only for templates with a header: the text for a text header, or a public https link for an image, video or PDF header.', 'springedge-sms' ),
			),
			array(
				'title'   => __( 'WhatsApp button values', 'springedge-sms' ),
				'id'      => $p . 'wa_button',
				'type'    => 'textarea',
				'default' => '',
				'desc'    => __( 'Only for buttons that take a value (a link that ends in a variable, a coupon code): one per line, in button order, e.g. {order_id}. One line fills every such button.', 'springedge-sms' ),
			),
		);
	}

	/**
	 * WhatsApp connection fields.
	 *
	 * @return array
	 */
	private function whatsapp_fields() {
		return array(
			array(
				'title' => __( 'WhatsApp', 'springedge-sms' ),
				'type'  => 'title',
				'desc'  => __( 'Send order updates on WhatsApp through your SpringEdge WhatsApp number, with the same API key (WhatsApp must be allowed on the key). Find both IDs in your SpringEdge panel: WhatsApp > Connections. Then choose "Send by" for each message on the Order SMS tab. Templates are created and approved in the SpringEdge panel.', 'springedge-sms' ),
				'id'    => 'springedge_sms_wa_section',
			),
			array(
				'title' => __( 'Phone number ID', 'springedge-sms' ),
				'id'    => 'springedge_sms_wa_phone_number_id',
				'type'  => 'text',
			),
			array(
				'title' => __( 'WABA ID', 'springedge-sms' ),
				'id'    => 'springedge_sms_wa_waba_id',
				'type'  => 'text',
				'desc'  => __( 'WhatsApp Business Account ID.', 'springedge-sms' ),
			),
			array(
				'type' => 'springedge_sms_wa_actions',
				'id'   => 'springedge_sms_wa_actions',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'springedge_sms_wa_section',
			),
		);
	}

	/**
	 * Test and template buttons (plain links, no script needed).
	 */
	public function render_wa_actions() {
		$cached = get_transient( Springedge_Sms_WhatsApp::TEMPLATES_TRANSIENT );
		$count  = is_array( $cached ) ? count( $cached ) : 0;
		echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html__( 'Check', 'springedge-sms' ) . '</th><td class="forminp">';
		printf( '<a class="button" id="springedge-sms-wa-test" href="%s">%s</a> ', esc_url( Springedge_Sms_WhatsApp::action_url( 'springedge_sms_wa_test' ) ), esc_html__( 'Test WhatsApp connection', 'springedge-sms' ) );
		printf( '<a class="button" id="springedge-sms-wa-templates" href="%s">%s</a>', esc_url( Springedge_Sms_WhatsApp::action_url( 'springedge_sms_wa_templates' ) ), esc_html__( 'Load approved templates', 'springedge-sms' ) );
		/* translators: %d: number of templates */
		echo '<p class="description">' . esc_html( sprintf( _n( '%d template loaded.', '%d templates loaded.', $count, 'springedge-sms' ), $count ) ) . ' ' . esc_html__( 'Save the IDs first. Testing sends nothing.', 'springedge-sms' ) . '</p></td></tr>';
	}

	/**
	 * OTP fields.
	 *
	 * @return array
	 */
	private function otp_fields() {
		return array(
			array(
				'title' => __( 'OTP', 'springedge-sms' ),
				'type'  => 'title',
				'desc'  => __( 'Codes have 6 digits, expire after 5 minutes, allow 3 attempts and 1 resend every 30 seconds. They are stored only as a hash. COD verification works on the classic checkout (shortcode); the block checkout is not covered, see the plugin readme.', 'springedge-sms' ) . $this->block_checkout_warning(),
				'id'    => 'springedge_sms_otp_section',
			),
			array(
				'title'   => __( 'Verify COD orders', 'springedge-sms' ),
				'id'      => 'springedge_sms_otp_cod_enabled',
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => __( 'Customers must verify their billing phone with an OTP before placing a Cash on Delivery order (classic checkout).', 'springedge-sms' ),
			),
			array(
				'title'  => __( 'OTP template', 'springedge-sms' ),
				'id'     => 'springedge_sms_otp_template',
				'type'   => 'springedge_sms_picker',
				'msgkey' => 'otp',
			),
			array(
				'id'   => 'springedge_sms_otp_mode',
				'type' => 'springedge_sms_hidden',
			),
			array(
				'id'   => 'springedge_sms_otp_slots',
				'type' => 'springedge_sms_hidden',
			),
			array(
				'type' => 'springedge_sms_load_templates',
				'id'   => 'springedge_sms_load_templates_otp',
			),
			array(
				'title'   => __( 'OTP message', 'springedge-sms' ),
				'id'      => 'springedge_sms_otp_message',
				'type'    => 'textarea',
				'default' => Springedge_Sms_Otp::default_message(),
				'css'     => 'min-width:350px;height:70px;',
				'desc'    => __( 'Placeholders: {otp} {site_name}. With an approved template it is built from the slots above; otherwise it must match an approved template exactly.', 'springedge-sms' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'springedge_sms_otp_section',
			),
		);
	}

	/**
	 * Warning HTML when the checkout page uses the checkout block.
	 *
	 * @return string
	 */
	private function block_checkout_warning() {
		$page = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'checkout' ) : 0;
		if ( $page > 0 && has_block( 'woocommerce/checkout', $page ) ) {
			return ' <strong>' . esc_html__( 'Your checkout page uses the block checkout, so COD verification will not run there. Use the classic checkout shortcode for COD verification.', 'springedge-sms' ) . '</strong>';
		}
		return '';
	}

	/**
	 * Row with the "Load headers" button and the sender dropdown.
	 */
	public function render_headers_row() {
		$sender  = Springedge_Sms_Settings::sender_id();
		$headers = Springedge_Sms_Api::cached_headers();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php esc_html_e( 'Your headers', 'springedge-sms' ); ?></th>
			<td class="forminp">
				<button type="button" class="button" id="springedge-sms-load-headers"><?php esc_html_e( 'Load headers', 'springedge-sms' ); ?></button>
				<select id="springedge-sms-header-select" style="min-width:300px;<?php echo $headers ? '' : 'display:none;'; ?>">
					<option value=""><?php esc_html_e( '-- choose a sender --', 'springedge-sms' ); ?></option>
					<?php foreach ( $headers as $h ) : ?>
						<option value="<?php echo esc_attr( $h['name'] ); ?>" <?php selected( $sender, $h['name'] ); ?>>
							<?php
							/* translators: 1: header name, 2: type (Transactional or Promotional), 3: number of templates */
							echo esc_html( sprintf( __( '%1$s (%2$s, %3$d templates)', 'springedge-sms' ), $h['name'], $h['type'], $h['templates'] ) );
							?>
						</option>
					<?php endforeach; ?>
				</select>
				<span id="springedge-sms-headers-result" style="margin-left:8px;"></span>
				<p class="description"><?php esc_html_e( 'Reads the sender headers on your Spring Edge account. Picking one fills the Sender ID above; save to keep it.', 'springedge-sms' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Row with the "Load templates" button (refreshes all template lists on the page).
	 */
	public function render_load_templates() {
		$sender = Springedge_Sms_Settings::sender_id();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php esc_html_e( 'Approved templates', 'springedge-sms' ); ?></th>
			<td class="forminp">
				<button type="button" class="button springedge-sms-load-templates"><?php esc_html_e( 'Load templates', 'springedge-sms' ); ?></button>
				<span class="springedge-sms-templates-result" style="margin-left:8px;">
					<?php
					echo '' === $sender
						? esc_html__( 'Set a Sender ID under Connection first.', 'springedge-sms' )
						/* translators: %s: sender id */
						: esc_html( sprintf( __( 'For sender %s.', 'springedge-sms' ), $sender ) );
					?>
				</span>
			</td>
		</tr>
		<?php
	}

	/**
	 * Template picker for one message: mode, approved template, slot inputs.
	 *
	 * @param array $field Field definition (id = option for the template, msgkey).
	 */
	public function render_picker( $field ) {
		$key       = (string) $field['msgkey'];
		$p         = 'springedge_sms_' . $key . '_';
		$spec      = Springedge_Sms_Settings::get_template_spec( $key );
		$sender    = Springedge_Sms_Settings::sender_id();
		$templates = Springedge_Sms_Api::cached_templates( $sender );
		if ( '' !== $spec['template'] && ! in_array( $spec['template'], $templates, true ) ) {
			array_unshift( $templates, $spec['template'] );
		}
		$message = (string) get_option( $p . 'message', 'otp' === $key ? Springedge_Sms_Otp::default_message() : Springedge_Sms_Settings::default_message( $key ) );
		$notice  = '';
		if ( 'template' === $spec['mode'] && '' !== $spec['template'] && ! Springedge_Sms_Template::matches( $spec['template'], $message ) ) {
			$notice = __( 'The saved message no longer matches the chosen template. Re-pick the template or fix the slots.', 'springedge-sms' );
		} elseif ( 'manual' === $spec['mode'] && '' !== $message && $templates && ! Springedge_Sms_Template::matches_any( $templates, $message ) ) {
			$notice = __( 'The saved message does not match any approved template of this sender and will be rejected by Spring Edge.', 'springedge-sms' );
		}
		$list = 'springedge-sms-ph-' . $key;
		?>
		<tr valign="top" class="springedge-sms-picker" data-key="<?php echo esc_attr( $key ); ?>" data-template="<?php echo esc_attr( $spec['template'] ); ?>" data-slots="<?php echo esc_attr( wp_json_encode( $spec['slots'] ) ); ?>">
			<th scope="row" class="titledesc"><?php echo esc_html( $field['title'] ); ?></th>
			<td class="forminp">
				<p>
					<label><input type="radio" name="<?php echo esc_attr( $p . 'mode' ); ?>" value="manual" <?php checked( 'manual', $spec['mode'] ); ?> /> <?php esc_html_e( 'Type the text myself', 'springedge-sms' ); ?></label>
					&nbsp;
					<label><input type="radio" name="<?php echo esc_attr( $p . 'mode' ); ?>" value="template" <?php checked( 'template', $spec['mode'] ); ?> /> <?php esc_html_e( 'Use an approved template', 'springedge-sms' ); ?></label>
				</p>
				<div class="springedge-sms-template-box" style="<?php echo 'template' === $spec['mode'] ? '' : 'display:none;'; ?>">
					<select name="<?php echo esc_attr( $field['id'] ); ?>" class="springedge-sms-template-select" style="max-width:600px;">
						<option value=""><?php esc_html_e( '-- choose an approved template --', 'springedge-sms' ); ?></option>
						<?php foreach ( $templates as $t ) : ?>
							<option value="<?php echo esc_attr( $t ); ?>" <?php selected( $spec['template'], $t ); ?>><?php echo esc_html( $t ); ?></option>
						<?php endforeach; ?>
					</select>
					<div class="springedge-sms-slots">
						<?php
						$count = '' === $spec['template'] ? 0 : Springedge_Sms_Template::slot_count( $spec['template'] );
						for ( $i = 0; $i < $count; $i++ ) :
							?>
							<p><label><?php /* translators: %d: slot number */ echo esc_html( sprintf( __( 'Slot %d', 'springedge-sms' ), $i + 1 ) ); ?>
								<input type="text" name="<?php echo esc_attr( $p . 'slots[]' ); ?>" list="<?php echo esc_attr( $list ); ?>" value="<?php echo esc_attr( isset( $spec['slots'][ $i ] ) ? $spec['slots'][ $i ] : '' ); ?>" style="min-width:250px;" /></label></p>
						<?php endfor; ?>
					</div>
					<datalist id="<?php echo esc_attr( $list ); ?>">
						<?php foreach ( Springedge_Sms_Template::placeholders_for( $key ) as $ph ) : ?>
							<option value="<?php echo esc_attr( '{' . $ph . '}' ); ?>"></option>
						<?php endforeach; ?>
					</datalist>
					<p class="description"><?php esc_html_e( 'Each slot replaces one {#var#} in the template. Type fixed text or a placeholder such as {order_id}.', 'springedge-sms' ); ?></p>
				</div>
				<?php if ( '' !== $notice ) : ?>
					<p class="springedge-sms-tpl-warning" style="color:#b32d2e;"><strong><?php echo esc_html( $notice ); ?></strong></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Row showing the delivery report URL.
	 */
	public function render_callback_row() {
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php esc_html_e( 'Delivery report URL', 'springedge-sms' ); ?></th>
			<td class="forminp">
				<code><?php echo esc_html( Springedge_Sms_Settings::callback_url() ); ?></code>
				<p class="description"><?php esc_html_e( 'Sent to Spring Edge with every message so delivery status updates the log. The secret in the URL is the only protection; do not share it.', 'springedge-sms' ); ?></p>
				<?php if ( ! Springedge_Sms_Settings::callback_is_public() ) : ?>
					<p class="description"><strong><?php esc_html_e( 'This site address is not public, so Spring Edge cannot reach it. Messages are sent without it; use Refresh status on the Delivery log tab.', 'springedge-sms' ); ?></strong></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Row with the balance and the "Send test SMS" button.
	 */
	public function render_test_row() {
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php esc_html_e( 'Credit balance', 'springedge-sms' ); ?></th>
			<td class="forminp">
				<span id="springedge-sms-balance"></span>
				<button type="button" class="button" id="springedge-sms-balance-btn"><?php esc_html_e( 'Check balance', 'springedge-sms' ); ?></button>
				<p class="description"><?php esc_html_e( 'Uses the key typed above, or the saved one.', 'springedge-sms' ); ?></p>
			</td>
		</tr>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php esc_html_e( 'Send test SMS', 'springedge-sms' ); ?></th>
			<td class="forminp">
				<p><label for="springedge-sms-test-phone"><?php esc_html_e( 'Phone', 'springedge-sms' ); ?></label><br />
				<input type="tel" id="springedge-sms-test-phone" style="min-width:250px;" /></p>
				<p><label for="springedge-sms-test-message"><?php esc_html_e( 'Message (leave blank for a default text)', 'springedge-sms' ); ?></label><br />
				<input type="text" id="springedge-sms-test-message" style="min-width:350px;" /></p>
				<button type="button" class="button" id="springedge-sms-test"><?php esc_html_e( 'Send test SMS', 'springedge-sms' ); ?></button>
				<span id="springedge-sms-test-result" style="margin-left:8px;"></span>
			</td>
		</tr>
		<?php
	}

	/**
	 * Delivery log table with pagination.
	 */
	private function output_log() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination.
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$data  = Springedge_Sms_Log::query( $paged, self::PER_PAGE );
		$pages = (int) max( 1, ceil( $data['total'] / self::PER_PAGE ) );
		?>
		<h2><?php esc_html_e( 'Delivery log', 'springedge-sms' ); ?></h2>
		<p>
			<?php
			printf(
				/* translators: %d: number of days */
				esc_html__( 'Entries older than %d days are deleted (change this under Connection; 0 keeps everything). Message text and OTP codes are never stored.', 'springedge-sms' ),
				(int) Springedge_Sms_Settings::retention_days()
			);
			?>
		</p>
		<p>
			<button type="button" class="button" id="springedge-sms-refresh-status"><?php esc_html_e( 'Refresh status', 'springedge-sms' ); ?></button>
			<span id="springedge-sms-refresh-result" style="margin-left:8px;"></span>
			<span class="description"><?php esc_html_e( 'Asks Spring Edge for the current status of messages still marked AWAITED-DLR (up to 30 at a time).', 'springedge-sms' ); ?></span>
		</p>
		<table class="widefat striped" id="springedge-sms-log">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Time (UTC)', 'springedge-sms' ); ?></th>
					<th><?php esc_html_e( 'Phone', 'springedge-sms' ); ?></th>
					<th><?php esc_html_e( 'Event', 'springedge-sms' ); ?></th>
					<th><?php esc_html_e( 'Order', 'springedge-sms' ); ?></th>
					<th><?php esc_html_e( 'Status', 'springedge-sms' ); ?></th>
					<th><?php esc_html_e( 'Message ID', 'springedge-sms' ); ?></th>
					<th><?php esc_html_e( 'Response', 'springedge-sms' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php if ( ! $data['rows'] ) : ?>
				<tr><td colspan="7"><?php esc_html_e( 'No messages yet.', 'springedge-sms' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $data['rows'] as $row ) : ?>
				<tr>
					<td><?php echo esc_html( $row->created_at ); ?></td>
					<td><?php echo esc_html( $row->phone ); ?></td>
					<td><?php echo esc_html( $row->event ); ?></td>
					<td><?php echo $row->order_id ? esc_html( '#' . $row->order_id ) : '&ndash;'; ?></td>
					<td><strong><?php echo esc_html( $row->status ); ?></strong></td>
					<td><?php echo esc_html( (string) $row->message_id ); ?></td>
					<td><code><?php echo esc_html( (string) $row->response ); ?></code></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		if ( $pages > 1 ) {
			$links = paginate_links(
				array(
					'base'      => add_query_arg( 'paged', '%#%' ),
					'format'    => '',
					'current'   => $paged,
					'total'     => $pages,
					'prev_text' => '&laquo;',
					'next_text' => '&raquo;',
				)
			);
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( (string) $links ) . '</div></div>';
		}
	}
}
