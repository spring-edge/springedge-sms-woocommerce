<?php
/**
 * Remove plugin data on uninstall.
 *
 * @package Springedge_Sms
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

wp_clear_scheduled_hook( 'springedge_sms_cleanup' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'springedge_sms_send_order_sms' );
}

// All options share the springedge_sms_ prefix.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'springedge_sms_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// OTP codes, cooldowns and rate-limit counters live in transients.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_springedge_sms_' ) . '%', $wpdb->esc_like( '_transient_timeout_springedge_sms_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// Table name is built from the trusted $wpdb->prefix.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}springedge_sms_log" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
