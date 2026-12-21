<?php
/**
 * Delivery log: custom table, queries and retention cleanup.
 *
 * @package Springedge_Sms
 */

defined( 'ABSPATH' ) || exit;

/**
 * One row per SMS sent by the plugin. The message text is never stored, so OTP
 * codes do not end up in the database log.
 */
class Springedge_Sms_Log {

	const CLEANUP_HOOK = 'springedge_sms_cleanup';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::CLEANUP_HOOK, array( __CLASS__, 'cleanup' ) );
		self::schedule_cleanup();
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'springedge_sms_log';
	}

	/**
	 * Create the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			phone varchar(20) NOT NULL DEFAULT '',
			event varchar(40) NOT NULL DEFAULT '',
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(40) NOT NULL DEFAULT '',
			message_id varchar(100) NOT NULL DEFAULT '',
			response text NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY message_id (message_id)
			) {$charset};"
		);
		update_option( 'springedge_sms_db_version', SPRINGEDGE_SMS_VERSION, false );
	}

	/**
	 * Schedule the daily cleanup if it is not scheduled.
	 */
	public static function schedule_cleanup() {
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
	}

	/**
	 * Remove the daily cleanup.
	 */
	public static function unschedule_cleanup() {
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
	}

	/**
	 * Insert a row and return its id.
	 *
	 * @param string $phone    Normalised phone.
	 * @param string $event    Event key.
	 * @param int    $order_id Order id or 0.
	 * @return int
	 */
	public static function insert( $phone, $event, $order_id = 0 ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- plugin's own table.
		$wpdb->insert(
			self::table(),
			array(
				'created_at' => $now,
				'updated_at' => $now,
				'phone'      => substr( (string) $phone, 0, 20 ),
				'event'      => substr( sanitize_key( $event ), 0, 40 ),
				'order_id'   => absint( $order_id ),
				'status'     => 'queued',
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update a row after the send call.
	 *
	 * @param int    $id         Row id.
	 * @param string $status     Status.
	 * @param string $message_id Provider message id.
	 * @param string $response   Response text (truncated).
	 */
	public static function update_send( $id, $status, $message_id, $response ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table.
		$wpdb->update(
			self::table(),
			array(
				'updated_at' => current_time( 'mysql', true ),
				'status'     => substr( sanitize_text_field( $status ), 0, 40 ),
				'message_id' => substr( sanitize_text_field( $message_id ), 0, 100 ),
				'response'   => substr( sanitize_text_field( $response ), 0, 1000 ),
			),
			array( 'id' => absint( $id ) ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Apply a delivery report.
	 *
	 * @param int    $id         Row id (the label we sent); 0 to find the row by message id.
	 * @param string $recipient  Recipient reported by the provider (optional).
	 * @param string $status     Delivery status, e.g. DELIVRD.
	 * @param string $message_id Provider message id from the callback (optional).
	 * @return bool True when a row was updated.
	 */
	public static function update_delivery( $id, $recipient, $status, $message_id = '' ) {
		global $wpdb;
		$id         = absint( $id );
		$message_id = substr( sanitize_text_field( (string) $message_id ), 0, 100 );
		if ( $id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, phone, message_id FROM %i WHERE id = %d', self::table(), $id ) );
		} elseif ( '' !== $message_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, phone, message_id FROM %i WHERE message_id = %s ORDER BY id DESC LIMIT 1', self::table(), $message_id ) );
		} else {
			$row = null;
		}
		if ( ! $row ) {
			return false;
		}
		$digits = preg_replace( '/\D+/', '', (string) $recipient );
		if ( '' !== $digits && substr( $digits, -10 ) !== substr( (string) $row->phone, -10 ) ) {
			return false;
		}
		$data    = array(
			'updated_at' => current_time( 'mysql', true ),
			'status'     => substr( strtoupper( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $status ) ), 0, 40 ),
		);
		$formats = array( '%s', '%s' );
		if ( '' !== $message_id && '' === (string) $row->message_id ) {
			$data['message_id'] = $message_id;
			$formats[]          = '%s';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table.
		$wpdb->update( self::table(), $data, array( 'id' => (int) $row->id ), $formats, array( '%d' ) );
		return true;
	}

	/**
	 * Rows still waiting for a delivery report and old enough to ask about.
	 *
	 * @param int $limit Max rows.
	 * @return array Rows with id, message_id.
	 */
	public static function awaiting( $limit = 50 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, message_id FROM %i WHERE status = 'AWAITED-DLR' AND message_id <> '' ORDER BY id DESC LIMIT %d", self::table(), absint( $limit ) ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * WhatsApp rows (event "wa_...") that are not final yet.
	 *
	 * @param int $limit Max rows.
	 * @return array
	 */
	public static function whatsapp_open( $limit = 30 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, message_id, status FROM %i WHERE event LIKE %s AND status IN ('accepted','sent','delivered') AND message_id <> '' ORDER BY id DESC LIMIT %d", self::table(), $wpdb->esc_like( 'wa_' ) . '%', absint( $limit ) ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Pull the current status of rows still AWAITED-DLR from status/message.
	 * Stops at the first rate limit or account error.
	 *
	 * @param int $limit Max rows to check (status calls are limited to 120/min).
	 * @return array {checked, updated, error}
	 */
	public static function refresh_awaiting( $limit = 30 ) {
		$checked = 0;
		$updated = 0;
		$error   = '';
		foreach ( self::awaiting( $limit ) as $row ) {
			$res = Springedge_Sms_Api::message_status( $row->message_id );
			if ( ! $res['ok'] ) {
				$error = $res['error'];
				if ( $res['retry_after'] > 0 || 0 === $checked ) {
					break;
				}
				continue;
			}
			++$checked;
			if ( 'AWAITED-DLR' !== $res['status'] && '' !== $res['status'] ) {
				self::set_status( (int) $row->id, $res['status'] );
				++$updated;
			}
		}
		return array(
			'checked' => $checked,
			'updated' => $updated,
			'error'   => $error,
		);
	}

	/**
	 * Set only the status of a row (used by the status refresh).
	 *
	 * @param int    $id     Row id.
	 * @param string $status Status.
	 */
	public static function set_status( $id, $status ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table.
		$wpdb->update(
			self::table(),
			array(
				'updated_at' => current_time( 'mysql', true ),
				'status'     => substr( strtoupper( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $status ) ), 0, 40 ),
			),
			array( 'id' => absint( $id ) ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Page of rows, newest first.
	 *
	 * @param int $page     Page number from 1.
	 * @param int $per_page Rows per page.
	 * @return array {rows, total}
	 */
	public static function query( $page, $per_page = 20 ) {
		global $wpdb;
		$page   = max( 1, absint( $page ) );
		$offset = ( $page - 1 ) * $per_page;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', self::table(), $per_page, $offset ) );
		// phpcs:enable
		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Delete rows older than the retention setting.
	 *
	 * @return int Rows deleted.
	 */
	public static function cleanup() {
		global $wpdb;
		$days = Springedge_Sms_Settings::retention_days();
		if ( $days < 1 ) {
			return 0;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own table.
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', self::table(), $cutoff ) );
	}
}
