<?php
/**
 * Test environment only. Allows http for the local mock, blocks every other
 * outbound request to a springedge.com host, and lets the tests shorten the OTP lifetime.
 */
add_filter( 'springedge_sms_allowed_url_protocols', function () {
	return array( 'https', 'http' );
} );

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( is_string( $host ) && false !== stripos( $host, 'springedge.com' ) ) {
		return new WP_Error( 'springedge_blocked', 'Real Spring Edge host blocked in test env: ' . $host );
	}
	return $pre;
}, 10, 3 );

add_filter( 'springedge_sms_otp_ttl', function ( $ttl ) {
	$o = (int) get_option( 'springedge_test_otp_ttl', 0 );
	return $o > 0 ? $o : $ttl;
} );
add_filter( 'springedge_sms_otp_cooldown', function ( $cd ) {
	$o = (int) get_option( 'springedge_test_otp_cooldown', 0 );
	return $o > 0 ? $o : $cd;
} );

// The rig runs on localhost; keep sending the callback URL so the mock tests cover it.
add_filter( 'springedge_sms_send_callback', '__return_true' );
