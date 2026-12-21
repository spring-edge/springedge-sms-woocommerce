<?php
/**
 * Loads the bundled SpringEdge WhatsApp library (copied by tools/vendor-whatsapp.sh; do not edit by hand).
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

foreach ( array( 'WhatsAppException', 'ValidationException', 'Util', 'Phone', 'Idempotency', 'Templates', 'Webhook', 'Transport/TransportInterface', 'Transport/WordPressTransport', 'Client' ) as $springedge_sms_wa_file ) {
	require_once __DIR__ . '/' . $springedge_sms_wa_file . '.php';
}
unset( $springedge_sms_wa_file );
