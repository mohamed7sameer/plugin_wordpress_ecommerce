<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Customer complaints written in the chat. Stored as a private post type with its
 * own "الشكاوى" menu in wp-admin, and e-mailed to the address set in AI Setting
 * (site admin e-mail when empty).
 */
class BookApp_API_AI_Complaints {

	const TYPE = 'bookapp_complaint';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'manage_' . self::TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . self::TYPE . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_action( 'add_meta_boxes_' . self::TYPE, array( __CLASS__, 'box' ) );
	}

	public static function register() {
		register_post_type(
			self::TYPE,
			array(
				'labels'              => array(
					'name'          => 'الشكاوى',
					'singular_name' => 'شكوى',
					'edit_item'     => 'الشكوى',
					'not_found'     => 'مفيش شكاوى لسه',
				),
				'public'              => false,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'menu_position'       => 60,
				'menu_icon'           => 'dashicons-warning',
				'supports'            => array( 'title', 'editor' ),
				'capabilities'        => array( 'create_posts' => 'do_not_allow' ),
				'map_meta_cap'        => true,
			)
		);
	}

	public static function columns( $cols ) {
		return array(
			'cb'        => $cols['cb'],
			'title'     => 'الشكوى',
			'customer'  => 'العميل',
			'contact'   => 'التواصل',
			'date'      => 'التاريخ',
		);
	}

	public static function column( $col, $post_id ) {
		if ( 'customer' === $col ) {
			$uid = (int) get_post_meta( $post_id, '_customer_id', true );
			echo $uid ? '<a href="' . esc_url( get_edit_user_link( $uid ) ) . '">' . esc_html( get_post_meta( $post_id, '_customer_name', true ) ) . '</a>' : '—'; // phpcs:ignore WordPress.Security.EscapeOutput
		} elseif ( 'contact' === $col ) {
			echo esc_html( get_post_meta( $post_id, '_customer_email', true ) . ' ' . get_post_meta( $post_id, '_customer_phone', true ) );
		}
	}

	public static function box() {
		add_meta_box(
			'bookapp_complaint_info',
			'بيانات العميل',
			function ( $post ) {
				printf(
					'<p>%s<br>%s<br>%s</p>',
					esc_html( get_post_meta( $post->ID, '_customer_name', true ) ),
					esc_html( get_post_meta( $post->ID, '_customer_email', true ) ),
					esc_html( get_post_meta( $post->ID, '_customer_phone', true ) )
				);
			},
			self::TYPE,
			'side'
		);
	}

	/** Chat tool: save the complaint and notify the team. Logged-in customers only. */
	public static function submit( array $args ) {
		$user = wp_get_current_user();
		if ( ! $user->exists() ) {
			return array( 'error' => 'login_required' );
		}
		$text = isset( $args['message'] ) && is_string( $args['message'] ) ? sanitize_textarea_field( mb_substr( $args['message'], 0, 2000 ) ) : '';
		if ( mb_strlen( $text ) < 10 ) {
			return array( 'error' => 'message_too_short' );
		}
		$key   = 'bookapp_complaints_' . $user->ID . '_' . gmdate( 'Ymd' );
		$count = (int) get_transient( $key );
		if ( $count >= 3 ) {
			return array( 'error' => 'daily_limit', 'note' => 'The customer already sent 3 complaints today. Tell them the team has them and will follow up.' );
		}
		set_transient( $key, $count + 1, DAY_IN_SECONDS );

		$name  = $user->display_name;
		$phone = (string) get_user_meta( $user->ID, 'billing_phone', true );
		$id    = wp_insert_post(
			array(
				'post_type'    => self::TYPE,
				'post_status'  => 'private',
				'post_title'   => mb_substr( $text, 0, 60 ),
				'post_content' => $text,
				'meta_input'   => array(
					'_customer_id'    => $user->ID,
					'_customer_name'  => $name,
					'_customer_email' => $user->user_email,
					'_customer_phone' => $phone,
				),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return array( 'error' => 'save_failed' );
		}

		$to = BookApp_API_AI_Settings::get()['complaint_email'];
		$to = is_email( $to ) ? $to : get_option( 'admin_email' );
		wp_mail(
			$to,
			'شكوى جديدة من ' . $name,
			"العميل: {$name}\nالإيميل: {$user->user_email}\nالموبايل: {$phone}\n\n{$text}\n\n" . admin_url( 'post.php?post=' . $id . '&action=edit' ),
			array( 'Reply-To: ' . $user->user_email )
		);
		return array( 'status' => 'received' );
	}
}
