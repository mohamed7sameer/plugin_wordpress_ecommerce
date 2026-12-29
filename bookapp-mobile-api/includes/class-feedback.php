<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Feedback sent from the app's Feedback button. Stored as a private post type
 * with its own "ملاحظات التطبيق" menu in wp-admin. Guests may send too.
 */
class BookApp_API_Feedback {

	const TYPE = 'bookapp_feedback';
	const MIN  = 3;
	const MAX  = 2000;

	const TYPES = array(
		'bug'        => 'مشكلة',
		'suggestion' => 'اقتراح',
		'complaint'  => 'شكوى',
		'other'      => 'أخرى',
	);

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'manage_' . self::TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . self::TYPE . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_action( 'add_meta_boxes_' . self::TYPE, array( __CLASS__, 'box' ) );
	}

	public static function register() {
		register_post_type(
			self::TYPE,
			array(
				'labels'              => array(
					'name'          => 'ملاحظات التطبيق',
					'singular_name' => 'ملاحظة',
					'edit_item'     => 'الملاحظة',
					'not_found'     => 'مفيش ملاحظات لسه',
				),
				'public'              => false,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'menu_position'       => 61,
				'menu_icon'           => 'dashicons-feedback',
				'supports'            => array( 'title', 'editor' ),
				'capabilities'        => array( 'create_posts' => 'do_not_allow' ),
				'map_meta_cap'        => true,
			)
		);
	}

	public static function routes() {
		register_rest_route( BOOKAPP_API_NS, '/feedback', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'submit' ), 'permission_callback' => '__return_true' ) );
	}

	public static function submit( WP_REST_Request $request ) {
		$p    = BookApp_API_Helpers::json_params( $request );
		$text = isset( $p['message'] ) && is_string( $p['message'] ) ? trim( sanitize_textarea_field( $p['message'] ) ) : '';
		if ( mb_strlen( $text ) < self::MIN ) {
			return BookApp_API_Helpers::error( 'bookapp_missing_fields', 'Message is required (3 characters or more).', 400 );
		}
		if ( mb_strlen( $text ) > self::MAX ) {
			return BookApp_API_Helpers::error( 'bookapp_message_too_long', 'Message must be 2000 characters or fewer.', 400 );
		}
		$type = isset( $p['type'] ) && is_string( $p['type'] ) && '' !== $p['type'] ? sanitize_key( $p['type'] ) : 'other';
		if ( ! isset( self::TYPES[ $type ] ) ) {
			return BookApp_API_Helpers::error( 'bookapp_invalid_type', 'Type must be bug, suggestion, complaint or other.', 400 );
		}

		$user  = wp_get_current_user();
		$email = $user->exists() ? $user->user_email : '';
		if ( '' === $email && ! empty( $p['email'] ) ) {
			$email = is_string( $p['email'] ) ? sanitize_email( $p['email'] ) : '';
			if ( ! is_email( $email ) ) {
				return BookApp_API_Helpers::error( 'bookapp_invalid_email', 'Email is not valid.', 400 );
			}
		}

		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$sender = $user->exists() ? 'u' . $user->ID : 'ip' . $ip;

		// A retry after a lost response must not save the same message twice.
		$same = 'bookapp_fb_same_' . md5( $sender . '|' . $type . '|' . $text );
		$id   = (int) get_transient( $same );
		if ( $id ) {
			return self::reply( $id );
		}

		$bucket = 'bookapp_fb_' . md5( $sender ) . '_' . (int) floor( time() / HOUR_IN_SECONDS );
		$count  = (int) get_transient( $bucket );
		if ( $count >= 5 ) {
			return BookApp_API_Helpers::error( 'bookapp_too_many', 'Too many messages. Try again later.', 429 );
		}

		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => self::TYPE,
					'post_status'  => 'private',
					'post_title'   => mb_substr( $text, 0, 60 ),
					'post_content' => $text,
					'meta_input'   => array(
						'_feedback_type'  => $type,
						'_customer_id'    => (int) $user->ID,
						'_customer_name'  => $user->exists() ? $user->display_name : '',
						'_customer_email' => $email,
						'_app_platform'   => mb_substr( sanitize_text_field( (string) $request->get_header( 'x_bookapp_platform' ) ), 0, 20 ),
						'_app_version'    => mb_substr( sanitize_text_field( (string) $request->get_header( 'x_bookapp_version' ) ), 0, 20 ),
					),
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return BookApp_API_Helpers::error( 'bookapp_save_failed', 'Could not save the message.', 500 );
		}
		set_transient( $bucket, $count + 1, HOUR_IN_SECONDS );
		set_transient( $same, $id, 10 * MINUTE_IN_SECONDS );
		return self::reply( $id );
	}

	private static function reply( $id ) {
		return rest_ensure_response(
			array(
				'ok'      => true,
				'id'      => (int) $id,
				'message' => 'Feedback received.',
			)
		);
	}

	public static function columns( $cols ) {
		return array(
			'cb'       => $cols['cb'],
			'title'    => 'الملاحظة',
			'kind'     => 'النوع',
			'customer' => 'المرسل',
			'app'      => 'التطبيق',
			'date'     => 'التاريخ',
		);
	}

	public static function column( $col, $post_id ) {
		if ( 'kind' === $col ) {
			echo esc_html( self::type_label( $post_id ) );
		} elseif ( 'customer' === $col ) {
			$uid   = (int) get_post_meta( $post_id, '_customer_id', true );
			$email = (string) get_post_meta( $post_id, '_customer_email', true );
			if ( $uid ) {
				echo '<a href="' . esc_url( get_edit_user_link( $uid ) ) . '">' . esc_html( get_post_meta( $post_id, '_customer_name', true ) ) . '</a><br>' . esc_html( $email );
			} else {
				echo esc_html( $email ? 'زائر — ' . $email : 'زائر' );
			}
		} elseif ( 'app' === $col ) {
			echo esc_html( trim( get_post_meta( $post_id, '_app_platform', true ) . ' ' . get_post_meta( $post_id, '_app_version', true ) ) );
		}
	}

	public static function box() {
		add_meta_box(
			'bookapp_feedback_info',
			'بيانات الملاحظة',
			function ( $post ) {
				foreach ( array( 'kind' => 'النوع', 'customer' => 'المرسل', 'app' => 'التطبيق' ) as $col => $label ) {
					echo '<p><strong>' . esc_html( $label ) . ':</strong><br>';
					self::column( $col, $post->ID );
					echo '</p>';
				}
			},
			self::TYPE,
			'side'
		);
	}

	private static function type_label( $post_id ) {
		$type = (string) get_post_meta( $post_id, '_feedback_type', true );
		return self::TYPES[ $type ] ?? self::TYPES['other'];
	}
}
