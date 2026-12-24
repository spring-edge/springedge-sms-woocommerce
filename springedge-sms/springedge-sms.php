<?php
/**
 * Plugin Name:       SpringEdge Messaging for WooCommerce
 * Description:       Send order SMS and WhatsApp messages and COD order verification OTP from WooCommerce through your Spring Edge account, with a delivery log.
 * Version:           0.3.2
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 * Author:            Spring Edge
 * Author URI:        https://www.springedge.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       springedge-sms
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

define( 'SPRINGEDGE_SMS_VERSION', '0.3.2' );
define( 'SPRINGEDGE_SMS_FILE', __FILE__ );
define( 'SPRINGEDGE_SMS_DIR', plugin_dir_path( __FILE__ ) );
define( 'SPRINGEDGE_SMS_URL', plugin_dir_url( __FILE__ ) );

require_once SPRINGEDGE_SMS_DIR . 'includes/class-springedge-sms-phone.php';
require_once SPRINGEDGE_SMS_DIR . 'includes/class-springedge-sms-settings.php';
require_once SPRINGEDGE_SMS_DIR . 'includes/class-springedge-sms-log.php';
require_once SPRINGEDGE_SMS_DIR . 'includes/class-springedge-sms-api.php';
require_once SPRINGEDGE_SMS_DIR . 'includes/class-springedge-sms-template.php';
require_once SPRINGEDGE_SMS_DIR . 'includes/class-springedge-sms-placeholders.php';
require_once SPRINGEDGE_SMS_DIR . 'includes/class-springedge-sms-sender.php';
require_once SPRINGEDGE_SMS_DIR . 'includes/class-springedge-sms-notifications.php';
require_once SPRINGEDGE_SMS_DIR . 'includes/class-springedge-sms-otp.php';
require_once SPRINGEDGE_SMS_DIR . 'includes/class-springedge-sms-webhook.php';
require_once SPRINGEDGE_SMS_DIR . 'includes/class-springedge-sms-whatsapp.php';
require_once SPRINGEDGE_SMS_DIR . 'includes/class-springedge-sms-privacy.php';

/**
 * Declare compatibility with HPOS (custom order tables) and the block checkout.
 */
function springedge_sms_declare_compat() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SPRINGEDGE_SMS_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', SPRINGEDGE_SMS_FILE, true );
	}
}
add_action( 'before_woocommerce_init', 'springedge_sms_declare_compat' );

/**
 * Activation: create the log table, the webhook secret and the cleanup job.
 */
function springedge_sms_activate() {
	Springedge_Sms_Log::install();
	if ( '' === (string) get_option( 'springedge_sms_callback_secret', '' ) ) {
		update_option( 'springedge_sms_callback_secret', wp_generate_password( 32, false, false ), false );
	}
	Springedge_Sms_Log::schedule_cleanup();
}
register_activation_hook( __FILE__, 'springedge_sms_activate' );

/**
 * Deactivation: stop the cleanup job.
 */
function springedge_sms_deactivate() {
	Springedge_Sms_Log::unschedule_cleanup();
}
register_deactivation_hook( __FILE__, 'springedge_sms_deactivate' );

/**
 * Notice shown when WooCommerce is missing.
 */
function springedge_sms_missing_notice() {
	echo '<div class="notice notice-error"><p>' . esc_html__( 'SpringEdge Messaging for WooCommerce needs WooCommerce to be installed and active.', 'springedge-sms' ) . '</p></div>';
}

/**
 * Register the Spring Edge SMS tab in WooCommerce settings.
 *
 * @param array $pages Settings pages.
 * @return array
 */
function springedge_sms_register_settings_page( $pages ) {
	require_once SPRINGEDGE_SMS_DIR . 'includes/class-springedge-sms-settings-page.php';
	$pages[] = new Springedge_Sms_Settings_Page();
	return $pages;
}

/**
 * Add a Settings link on the plugins screen.
 *
 * @param array $links Existing links.
 * @return array
 */
function springedge_sms_action_links( $links ) {
	$url = admin_url( 'admin.php?page=wc-settings&tab=springedge_sms' );
	array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'springedge-sms' ) . '</a>' );
	return $links;
}

/**
 * Boot the plugin once all plugins are loaded.
 */
function springedge_sms_boot() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'springedge_sms_missing_notice' );
		return;
	}

	Springedge_Sms_Settings::init();
	Springedge_Sms_Log::init();
	Springedge_Sms_Notifications::init();
	Springedge_Sms_Otp::init();
	Springedge_Sms_Webhook::init();
	Springedge_Sms_WhatsApp::init();
	Springedge_Sms_Privacy::init();

	add_filter( 'woocommerce_get_settings_pages', 'springedge_sms_register_settings_page' );
	add_filter( 'plugin_action_links_' . plugin_basename( SPRINGEDGE_SMS_FILE ), 'springedge_sms_action_links' );
}
add_action( 'plugins_loaded', 'springedge_sms_boot' );
