<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * صندوق إشعارات اليوزر — سجل لكل إشعار اتبعت + مقروء/لا + تنظيف شهري بعد 6 شهور.
 */
class BookApp_API_User_Notifications {

	const DB_VERSION     = 1;
	const DB_OPT         = 'bookapp_user_notif_db_version';
	const HOOK_CLEANUP   = 'bookapp_user_notifications_cleanup';
	const RETENTION_DAYS = 183; // ~6 months
	const CLEANUP_INTERVAL = 2592000; // 30 days

	public static function init() {
		self::maybe_upgrade();
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ), 35 );
		add_action( self::HOOK_CLEANUP, array( __CLASS__, 'cleanup_old' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'register_cron_interval' ) );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'bookapp_user_notifications';
	}

	public static function maybe_upgrade() {
		if ( (int) get_option( self::DB_OPT, 0 ) >= self::DB_VERSION ) {
			return;
		}
		self::create_table();
	}

	public static function create_table() {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
			title text NOT NULL,
			body text NOT NULL,
			image varchar(500) NOT NULL DEFAULT '',
			deeplink varchar(500) NOT NULL DEFAULT '',
			sent_at datetime NOT NULL,
			seen_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY user_campaign (user_id, campaign_id),
			KEY user_sent (user_id, sent_at),
			KEY user_unseen (user_id, seen_at),
			KEY sent_at (sent_at)
		) {$charset};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		update_option( self::DB_OPT, self::DB_VERSION, false );
	}

	public static function register_cron_interval( $schedules ) {
		$schedules['bookapp_monthly'] = array(
			'interval' => self::CLEANUP_INTERVAL,
			'display'  => 'Once monthly (BookApp)',
		);
		return $schedules;
	}

	public static function ensure_schedule() {
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			if ( ! as_has_scheduled_action( self::HOOK_CLEANUP ) ) {
				as_schedule_recurring_action( time() + DAY_IN_SECONDS, self::CLEANUP_INTERVAL, self::HOOK_CLEANUP, array(), 'bookapp' );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK_CLEANUP ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'bookapp_monthly', self::HOOK_CLEANUP );
		}
	}

	/**
	 * Insert inbox row for a user+campaign (idempotent).
	 *
	 * @param int   $user_id
	 * @param int   $campaign_id CPT bookapp_notification ID (0 if none).
	 * @param array $payload     title, body, image, deeplink.
	 * @return int|false Row ID, existing ID, or false on failure.
	 */
	public static function record( $user_id, $campaign_id, $payload ) {
		global $wpdb;
		$user_id     = (int) $user_id;
		$campaign_id = (int) $campaign_id;
		if ( $user_id <= 0 ) {
			return false;
		}

		$table = self::table();
		if ( $campaign_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$existing = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE user_id = %d AND campaign_id = %d LIMIT 1",
					$user_id,
					$campaign_id
				)
			);
			if ( $existing ) {
				return $existing;
			}
		}

		$title    = isset( $payload['title'] ) ? (string) $payload['title'] : '';
		$body     = isset( $payload['body'] ) ? (string) $payload['body'] : '';
		$image    = isset( $payload['image'] ) ? (string) $payload['image'] : '';
		$deeplink = isset( $payload['deeplink'] ) ? (string) $payload['deeplink'] : '';
		$sent_at  = current_time( 'mysql' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->insert(
			$table,
			array(
				'user_id'     => $user_id,
				'campaign_id' => $campaign_id,
				'title'       => $title,
				'body'        => $body,
				'image'       => $image,
				'deeplink'    => $deeplink,
				'sent_at'     => $sent_at,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $ok ) {
			// Race on unique key — return existing.
			if ( $campaign_id > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$existing = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM {$table} WHERE user_id = %d AND campaign_id = %d LIMIT 1",
						$user_id,
						$campaign_id
					)
				);
				return $existing ? $existing : false;
			}
			return false;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * @return array{items: array, total: int, total_pages: int, page: int, per_page: int, unread_count: int}
	 */
	public static function list_for_user( $user_id, $page = 1, $per_page = 20, $unread_only = false ) {
		global $wpdb;
		$user_id  = (int) $user_id;
		$page     = max( 1, (int) $page );
		$per_page = max( 1, min( 50, (int) $per_page ) );
		$offset   = ( $page - 1 ) * $per_page;
		$table    = self::table();

		if ( $unread_only ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND seen_at IS NULL",
					$user_id
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE user_id = %d AND seen_at IS NULL ORDER BY sent_at DESC, id DESC LIMIT %d OFFSET %d",
					$user_id,
					$per_page,
					$offset
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE user_id = %d",
					$user_id
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE user_id = %d ORDER BY sent_at DESC, id DESC LIMIT %d OFFSET %d",
					$user_id,
					$per_page,
					$offset
				),
				ARRAY_A
			);
		}

		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = self::format_row( $row );
		}

		return array(
			'items'        => $items,
			'total'        => $total,
			'total_pages'  => (int) ceil( $total / $per_page ),
			'page'         => $page,
			'per_page'     => $per_page,
			'unread_count' => self::unread_count( $user_id ),
		);
	}

	public static function unread_count( $user_id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND seen_at IS NULL",
				(int) $user_id
			)
		);
	}

	public static function get_for_user( $id, $user_id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE id = %d AND user_id = %d LIMIT 1",
				(int) $id,
				(int) $user_id
			),
			ARRAY_A
		);
		return $row ? self::format_row( $row ) : null;
	}

	public static function mark_seen( $id, $user_id ) {
		global $wpdb;
		$table = self::table();
		$id    = (int) $id;
		$uid   = (int) $user_id;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, seen_at FROM {$table} WHERE id = %d AND user_id = %d LIMIT 1",
				$id,
				$uid
			),
			ARRAY_A
		);
		if ( ! $row ) {
			return new WP_Error( 'bookapp_notification_not_found', 'Notification not found.', array( 'status' => 404 ) );
		}

		if ( empty( $row['seen_at'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$table,
				array( 'seen_at' => current_time( 'mysql' ) ),
				array(
					'id'      => $id,
					'user_id' => $uid,
				),
				array( '%s' ),
				array( '%d', '%d' )
			);
		}

		return self::get_for_user( $id, $uid );
	}

	public static function mark_all_seen( $user_id ) {
		global $wpdb;
		$table = self::table();
		$uid   = (int) $user_id;
		$now   = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET seen_at = %s WHERE user_id = %d AND seen_at IS NULL",
				$now,
				$uid
			)
		);
		return array(
			'ok'           => true,
			'marked'       => (int) $updated,
			'unread_count' => 0,
		);
	}

	/**
	 * Delete notifications older than retention period.
	 *
	 * @return int Rows deleted.
	 */
	public static function cleanup_old() {
		global $wpdb;
		$table = self::table();
		$days  = (int) self::RETENTION_DAYS;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE sent_at < DATE_SUB(%s, INTERVAL %d DAY)",
				current_time( 'mysql' ),
				$days
			)
		);
		return (int) $deleted;
	}

	/**
	 * @param array $row
	 * @return array
	 */
	public static function format_row( $row ) {
		$seen_at = ! empty( $row['seen_at'] ) ? self::iso( $row['seen_at'] ) : null;
		return array(
			'id'          => (int) $row['id'],
			'campaign_id' => (int) $row['campaign_id'],
			'title'       => (string) $row['title'],
			'body'        => (string) $row['body'],
			'image'       => $row['image'] ? (string) $row['image'] : null,
			'deeplink'    => $row['deeplink'] ? (string) $row['deeplink'] : null,
			'sent_at'     => self::iso( $row['sent_at'] ),
			'seen_at'     => $seen_at,
			'seen'        => null !== $seen_at,
		);
	}

	private static function iso( $mysql ) {
		if ( ! $mysql ) {
			return null;
		}
		$dt = date_create( (string) $mysql, wp_timezone() );
		if ( ! $dt ) {
			return null;
		}
		return $dt->format( DATE_ATOM );
	}
}
