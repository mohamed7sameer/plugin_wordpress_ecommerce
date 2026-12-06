<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * تشغيل الإشعارات عبر Action Scheduler (كل 5 دقائق) + إرسال دفعات.
 */
class BookApp_API_Notification_Runner {

	const HOOK_TICK    = 'bookapp_notifications_tick';
	const HOOK_PROCESS = 'bookapp_notification_process';
	const BATCH_SIZE   = 40;
	const INTERVAL     = 300; // 5 minutes

	/** When true, process() does not enqueue the next batch — run_now() loops instead. */
	private static $inline = false;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ), 30 );
		add_action( self::HOOK_TICK, array( __CLASS__, 'tick' ) );
		add_action( self::HOOK_PROCESS, array( __CLASS__, 'process' ), 10, 1 );
	}

	public static function ensure_schedule() {
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			if ( ! as_has_scheduled_action( self::HOOK_TICK ) ) {
				as_schedule_recurring_action( time() + 60, self::INTERVAL, self::HOOK_TICK, array(), 'bookapp' );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK_TICK ) ) {
			wp_schedule_event( time() + 60, 'bookapp_five_minutes', self::HOOK_TICK );
		}
	}

	public static function register_cron_interval( $schedules ) {
		$schedules['bookapp_five_minutes'] = array(
			'interval' => self::INTERVAL,
			'display'  => 'Every 5 minutes (BookApp)',
		);
		return $schedules;
	}

	public static function tick() {
		$due = get_posts(
			array(
				'post_type'      => BookApp_API_Notifications::CPT,
				'post_status'    => 'publish',
				'posts_per_page' => 5,
				'fields'         => 'ids',
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'   => BookApp_API_Notifications::META_STATUS,
						'value' => 'pending',
					),
					array(
						'key'     => BookApp_API_Notifications::META_START_AT,
						'value'   => current_time( 'mysql' ),
						'compare' => '<=',
						'type'    => 'DATETIME',
					),
				),
				'orderby'        => 'meta_value',
				'meta_key'       => BookApp_API_Notifications::META_START_AT,
				'order'          => 'ASC',
			)
		);

		foreach ( $due as $post_id ) {
			self::queue_process( (int) $post_id );
		}

		// Resume any stuck "running" that lost its follow-up action.
		$running = get_posts(
			array(
				'post_type'      => BookApp_API_Notifications::CPT,
				'post_status'    => 'publish',
				'posts_per_page' => 3,
				'fields'         => 'ids',
				'meta_key'       => BookApp_API_Notifications::META_STATUS,
				'meta_value'     => 'running',
			)
		);
		foreach ( $running as $post_id ) {
			self::queue_process( (int) $post_id );
		}
	}

	public static function queue_process( $post_id ) {
		$post_id = (int) $post_id;
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_enqueue_async_action' ) ) {
			if ( ! as_has_scheduled_action( self::HOOK_PROCESS, array( $post_id ), 'bookapp' ) ) {
				as_enqueue_async_action( self::HOOK_PROCESS, array( $post_id ), 'bookapp' );
			}
			return;
		}
		wp_schedule_single_event( time() + 5, self::HOOK_PROCESS, array( $post_id ) );
	}

	/**
	 * Send every remaining batch in this request. Ignores the 5-minute tick.
	 *
	 * @param int $post_id
	 * @return string|WP_Error Final status, or error if the post cannot run.
	 */
	public static function run_now( $post_id ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		if ( ! $post || BookApp_API_Notifications::CPT !== $post->post_type ) {
			return new WP_Error( 'bookapp_notif_run', 'الإشعار مش موجود.' );
		}
		if ( 'publish' !== $post->post_status ) {
			return new WP_Error( 'bookapp_notif_run', 'انشر الإشعار الأول وبعدين نفّذ.' );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		self::$inline = true;
		$status       = '';
		$guard        = 0;
		do {
			self::process( $post_id );
			$status = BookApp_API_Notifications::sanitize_status( get_post_meta( $post_id, BookApp_API_Notifications::META_STATUS, true ) );
			$guard++;
			if ( 'pending' === $status ) {
				break;
			}
		} while ( 'running' === $status && $guard < 400 );
		self::$inline = false;

		if ( 'running' === $status ) {
			self::queue_process( $post_id );
		}

		return $status;
	}

	public static function process( $post_id ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		if ( ! $post || BookApp_API_Notifications::CPT !== $post->post_type || 'publish' !== $post->post_status ) {
			return;
		}

		$meta   = BookApp_API_Notifications::get_meta( $post_id );
		$status = $meta['status'];

		if ( 'pending' === $status ) {
			if ( $meta['start_at'] && $meta['start_at'] > current_time( 'mysql' ) ) {
				return;
			}
			if ( ! BookApp_API_FCM::is_ready() ) {
				self::fail( $post_id, 'FCM is not configured. Set Service Account under BookApp → إشعارات FCM.' );
				return;
			}
			if ( '' === trim( $meta['push_title'] ) || '' === trim( $meta['push_body'] ) ) {
				self::fail( $post_id, 'Push title and body are required.' );
				return;
			}

			$targets = self::resolve_targets( $meta );
			if ( is_wp_error( $targets ) ) {
				self::fail( $post_id, $targets->get_error_message() );
				return;
			}

			update_post_meta( $post_id, BookApp_API_Notifications::META_TARGET_USER_IDS, $targets );
			update_post_meta( $post_id, BookApp_API_Notifications::META_CURSOR, 0 );
			update_post_meta(
				$post_id,
				BookApp_API_Notifications::META_STATS,
				array(
					'targeted'         => count( $targets ),
					'sent'             => 0,
					'failed_tokens'    => 0,
					'skipped_no_token' => 0,
				)
			);
			update_post_meta( $post_id, BookApp_API_Notifications::META_STATUS, 'running' );
			$status = 'running';
			$meta   = BookApp_API_Notifications::get_meta( $post_id );
		}

		if ( 'running' !== $status ) {
			return;
		}

		$targets = get_post_meta( $post_id, BookApp_API_Notifications::META_TARGET_USER_IDS, true );
		if ( ! is_array( $targets ) ) {
			$targets = array();
		}
		$cursor = (int) get_post_meta( $post_id, BookApp_API_Notifications::META_CURSOR, true );
		$stats  = get_post_meta( $post_id, BookApp_API_Notifications::META_STATS, true );
		if ( ! is_array( $stats ) ) {
			$stats = array(
				'targeted'         => count( $targets ),
				'sent'             => 0,
				'failed_tokens'    => 0,
				'skipped_no_token' => 0,
			);
		}

		$payload = array(
			'title'    => $meta['push_title'],
			'body'     => $meta['push_body'],
			'image'    => $meta['image'],
			'deeplink' => $meta['deeplink'],
		);

		$slice = array_slice( $targets, $cursor, self::BATCH_SIZE );
		$had_error_lines = false;

		foreach ( $slice as $user_id ) {
			$user_id = (int) $user_id;

			// Inbox row once per user+campaign (even if push fails / no token).
			$inbox_id = 0;
			if ( class_exists( 'BookApp_API_User_Notifications' ) ) {
				$inbox_id = (int) BookApp_API_User_Notifications::record( $user_id, $post_id, $payload );
			}
			$push_payload = $payload;
			if ( $inbox_id > 0 ) {
				$push_payload['notification_id'] = (string) $inbox_id;
			}

			$tokens = BookApp_API_FCM::get_user_tokens( $user_id );
			if ( ! $tokens ) {
				$stats['skipped_no_token']++;
				continue;
			}
			foreach ( $tokens as $row ) {
				if ( isset( $row['platform'] ) && 'web' === $row['platform'] ) {
					$result = BookApp_API_WebPush::send( $row, $push_payload );
				} else {
					$result = BookApp_API_FCM::send_to_token( $row['token'], $push_payload );
				}
				if ( true === $result ) {
					$stats['sent']++;
				} else {
					$stats['failed_tokens']++;
					$msg = is_wp_error( $result ) ? $result->get_error_message() : 'Unknown send error';
					self::append_error( $post_id, sprintf( 'user=%d token=%s… error=%s', $user_id, substr( $row['token'], 0, 12 ), $msg ) );
					$had_error_lines = true;
				}
			}
		}

		$cursor += count( $slice );
		update_post_meta( $post_id, BookApp_API_Notifications::META_CURSOR, $cursor );
		update_post_meta( $post_id, BookApp_API_Notifications::META_STATS, $stats );

		if ( $cursor < count( $targets ) ) {
			if ( ! self::$inline ) {
				self::queue_process( $post_id );
			}
			return;
		}

		// Finished.
		delete_post_meta( $post_id, BookApp_API_Notifications::META_TARGET_USER_IDS );
		delete_post_meta( $post_id, BookApp_API_Notifications::META_CURSOR );

		$error_file = (string) get_post_meta( $post_id, BookApp_API_Notifications::META_ERROR_FILE, true );
		$has_errors = $error_file && file_exists( $error_file ) && filesize( $error_file ) > 0;

		if ( 0 === (int) $stats['sent'] && ( $has_errors || $had_error_lines || (int) $stats['targeted'] > 0 ) ) {
			// No successful sends but we had targets → failed (unless zero targets with no errors).
			if ( (int) $stats['targeted'] > 0 && 0 === (int) $stats['sent'] ) {
				update_post_meta( $post_id, BookApp_API_Notifications::META_STATUS, 'failed' );
				if ( ! $has_errors ) {
					self::append_error( $post_id, 'Completed with 0 successful sends.' );
				}
				return;
			}
		}

		if ( 0 === (int) $stats['targeted'] ) {
			self::append_error( $post_id, 'No matching users found for this notification.' );
			update_post_meta( $post_id, BookApp_API_Notifications::META_STATUS, 'failed' );
			return;
		}

		update_post_meta( $post_id, BookApp_API_Notifications::META_STATUS, 'done' );
	}

	private static function fail( $post_id, $message ) {
		self::append_error( $post_id, $message );
		update_post_meta( $post_id, BookApp_API_Notifications::META_STATUS, 'failed' );
		delete_post_meta( $post_id, BookApp_API_Notifications::META_TARGET_USER_IDS );
		delete_post_meta( $post_id, BookApp_API_Notifications::META_CURSOR );
	}

	private static function append_error( $post_id, $line ) {
		$path = (string) get_post_meta( $post_id, BookApp_API_Notifications::META_ERROR_FILE, true );
		if ( ! $path ) {
			$path = BookApp_API_Notifications::error_log_path( $post_id );
			update_post_meta( $post_id, BookApp_API_Notifications::META_ERROR_FILE, $path );
		}
		$stamp = current_time( 'mysql' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions
		file_put_contents( $path, '[' . $stamp . '] ' . $line . "\n", FILE_APPEND | LOCK_EX );
	}

	/**
	 * @param array $meta From BookApp_API_Notifications::get_meta().
	 * @return int[]|WP_Error
	 */
	public static function resolve_targets( $meta ) {
		$type = $meta['type'];

		if ( 'all_users' === $type ) {
			return self::users_with_tokens();
		}

		if ( 'users' === $type ) {
			return self::users_by_ids( $meta['user_ids'] ?? array() );
		}

		if ( 'cart' === $type ) {
			if ( 'none' === $meta['filter_type'] ) {
				// Any user (even empty cart) — practically everyone with an FCM token.
				return self::users_with_tokens();
			}
			$product_ids = self::resolve_filter_product_ids( $meta );
			if ( is_wp_error( $product_ids ) ) {
				return $product_ids;
			}
			if ( ! $product_ids ) {
				return new WP_Error( 'bookapp_notif_empty_filter', 'Filter resolved to zero products.' );
			}
			return self::users_with_cart_products( $product_ids );
		}

		if ( 'order' === $type ) {
			return self::users_from_orders( $meta );
		}

		return new WP_Error( 'bookapp_notif_bad_type', 'Unknown notification type.' );
	}

	/**
	 * Keep only WordPress users that exist. Order follows the admin list.
	 *
	 * @param int[] $ids
	 * @return int[]|WP_Error
	 */
	private static function users_by_ids( $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
		if ( ! $ids ) {
			return new WP_Error( 'bookapp_notif_empty_users', 'أدخل IDs اليوزرات المطلوبة.' );
		}

		global $wpdb;
		$in = implode( ',', $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found = $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE ID IN ({$in})" );
		$found = array_fill_keys( array_map( 'intval', (array) $found ), true );

		$ordered = array();
		foreach ( $ids as $id ) {
			if ( isset( $found[ $id ] ) ) {
				$ordered[] = $id;
			}
		}
		if ( ! $ordered ) {
			return new WP_Error( 'bookapp_notif_empty_users', 'مفيش يوزر موجود من الـ IDs دي.' );
		}
		return $ordered;
	}

	private static function users_with_tokens() {
		global $wpdb;
		$key = BookApp_API_FCM::TOKENS_META;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value != '' AND meta_value != 'a:0:{}' ORDER BY user_id ASC",
				$key
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * @param array $meta
	 * @return int[]|WP_Error
	 */
	public static function resolve_filter_product_ids( $meta ) {
		$filter = $meta['filter_type'];
		$ids    = $meta['filter_ids'];

		if ( 'products' === $filter ) {
			return array_values( array_unique( array_map( 'intval', $ids ) ) );
		}

		if ( 'category' === $filter ) {
			$term_id = isset( $ids[0] ) ? (int) $ids[0] : 0;
			if ( ! $term_id ) {
				return new WP_Error( 'bookapp_notif_bad_filter', 'Category term ID required.' );
			}
			return self::products_by_taxonomy( 'product_cat', $term_id );
		}

		if ( 'brand' === $filter ) {
			$term_id = isset( $ids[0] ) ? (int) $ids[0] : 0;
			if ( ! $term_id ) {
				return new WP_Error( 'bookapp_notif_bad_filter', 'Brand term ID required.' );
			}
			return self::products_by_taxonomy( 'product_brand', $term_id );
		}

		if ( 'attribute' === $filter ) {
			$tax     = $meta['attr_tax'];
			$term_id = isset( $ids[0] ) ? (int) $ids[0] : 0;
			if ( ! $tax || ! taxonomy_exists( $tax ) || ! $term_id ) {
				return new WP_Error( 'bookapp_notif_bad_filter', 'Attribute taxonomy and term ID required.' );
			}
			return self::products_by_taxonomy( $tax, $term_id );
		}

		return array();
	}

	private static function products_by_taxonomy( $taxonomy, $term_id ) {
		$q = new WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				'tax_query'      => array(
					array(
						'taxonomy' => $taxonomy,
						'field'    => 'term_id',
						'terms'    => array( (int) $term_id ),
					),
				),
			)
		);
		return array_map( 'intval', (array) $q->posts );
	}

	/**
	 * Users whose WooCommerce persistent cart contains any of the product IDs.
	 *
	 * @param int[] $product_ids
	 * @return int[]
	 */
	public static function users_with_cart_products( $product_ids ) {
		$product_ids = array_fill_keys( array_map( 'intval', $product_ids ), true );
		$blog_id     = get_current_blog_id();
		$meta_key    = '_woocommerce_persistent_cart_' . $blog_id;
		$matched     = array();

		$q = new WP_User_Query(
			array(
				'meta_key'     => $meta_key,
				'meta_compare' => 'EXISTS',
				'fields'       => 'ID',
				'number'       => 20000,
			)
		);

		foreach ( (array) $q->get_results() as $user_id ) {
			$user_id = (int) $user_id;
			$cart    = get_user_meta( $user_id, $meta_key, true );
			if ( ! is_array( $cart ) || empty( $cart['cart'] ) || ! is_array( $cart['cart'] ) ) {
				continue;
			}
			foreach ( $cart['cart'] as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$pid = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
				$vid = isset( $item['variation_id'] ) ? (int) $item['variation_id'] : 0;
				if ( ( $pid && isset( $product_ids[ $pid ] ) ) || ( $vid && isset( $product_ids[ $vid ] ) ) ) {
					$matched[] = $user_id;
					break;
				}
			}
		}

		return array_values( array_unique( $matched ) );
	}

	/**
	 * @param array $meta
	 * @return int[]|WP_Error
	 */
	public static function users_from_orders( $meta ) {
		$args = array(
			'limit'  => -1,
			'return' => 'ids',
			'type'   => 'shop_order',
		);

		if ( ! empty( $meta['order_status'] ) && 'all' !== $meta['order_status'] ) {
			$args['status'] = array( $meta['order_status'] );
		}

		$date_query = array();
		if ( ! empty( $meta['order_from'] ) ) {
			$date_query['after'] = $meta['order_from'] . ' 00:00:00';
		}
		if ( ! empty( $meta['order_to'] ) ) {
			$date_query['before'] = $meta['order_to'] . ' 23:59:59';
		}
		if ( $date_query ) {
			$date_query['inclusive'] = true;
			$args['date_created']    = ( ! empty( $date_query['after'] ) ? $date_query['after'] : '...' )
				. '...'
				. ( ! empty( $date_query['before'] ) ? $date_query['before'] : '' );
			// WooCommerce accepts date_created as range string "YYYY-MM-DD...YYYY-MM-DD".
			$from = ! empty( $meta['order_from'] ) ? $meta['order_from'] : null;
			$to   = ! empty( $meta['order_to'] ) ? $meta['order_to'] : null;
			if ( $from && $to ) {
				$args['date_created'] = $from . '...' . $to;
			} elseif ( $from ) {
				$args['date_created'] = '>=' . $from;
			} elseif ( $to ) {
				$args['date_created'] = '<=' . $to;
			}
		}

		$product_ids = array();
		if ( 'none' !== $meta['filter_type'] ) {
			$resolved = self::resolve_filter_product_ids( $meta );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			$product_ids = array_fill_keys( $resolved, true );
			if ( ! $product_ids ) {
				return new WP_Error( 'bookapp_notif_empty_filter', 'Filter resolved to zero products.' );
			}
		}

		$note_needle = trim( (string) $meta['order_note'] );
		$order_ids   = wc_get_orders( $args );
		$matched     = array();

		foreach ( (array) $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				continue;
			}
			$user_id = (int) $order->get_user_id();
			if ( $user_id <= 0 ) {
				continue;
			}

			if ( $product_ids ) {
				$hit = false;
				foreach ( $order->get_items() as $item ) {
					$pid = (int) $item->get_product_id();
					$vid = (int) $item->get_variation_id();
					if ( ( $pid && isset( $product_ids[ $pid ] ) ) || ( $vid && isset( $product_ids[ $vid ] ) ) ) {
						$hit = true;
						break;
					}
				}
				if ( ! $hit ) {
					continue;
				}
			}

			if ( '' !== $note_needle ) {
				if ( ! self::order_notes_contain( $order, $note_needle ) ) {
					continue;
				}
			}

			$matched[] = $user_id;
		}

		return array_values( array_unique( $matched ) );
	}

	private static function order_notes_contain( WC_Order $order, $needle ) {
		$needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( $needle ) : strtolower( $needle );
		$notes  = wc_get_order_notes(
			array(
				'order_id' => $order->get_id(),
				'limit'    => 100,
			)
		);
		foreach ( (array) $notes as $note ) {
			$content = isset( $note->content ) ? (string) $note->content : '';
			$hay     = function_exists( 'mb_strtolower' ) ? mb_strtolower( $content ) : strtolower( $content );
			if ( false !== strpos( $hay, $needle ) ) {
				return true;
			}
		}
		return false;
	}
}

add_filter( 'cron_schedules', array( 'BookApp_API_Notification_Runner', 'register_cron_interval' ) );
