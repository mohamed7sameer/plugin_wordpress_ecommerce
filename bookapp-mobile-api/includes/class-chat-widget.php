<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Floating chat button on the website, only for users who pass the AI gate. */
class BookApp_API_Chat_Widget {

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	public static function enqueue() {
		if ( ! BookApp_API_AI_Settings::user_has_access() || ! BookApp_API_AI_Chat::is_ready() ) {
			return;
		}
		// Never let a page that carries the widget and a user nonce be shared.
		if ( is_user_logged_in() ) {
			do_action( 'litespeed_control_set_private', 'bookapp chat' );
		}
		wp_enqueue_style( 'bookapp-chat', BOOKAPP_API_URL . 'assets/chat.css', array(), BOOKAPP_API_VERSION );
		wp_enqueue_script( 'bookapp-chat', BOOKAPP_API_URL . 'assets/chat.js', array(), BOOKAPP_API_VERSION, true );
		wp_localize_script(
			'bookapp-chat',
			'BookAppChat',
			array(
				'chat'  => esc_url_raw( rest_url( BOOKAPP_API_NS . '/ai/chat' ) ),
				'store' => esc_url_raw( rest_url( 'wc/store/v1' ) ),
				'cart'  => wc_get_cart_url(),
				'wishlist' => esc_url_raw( rest_url( BOOKAPP_API_NS . '/wishlist' ) ),
				'nonce' => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				'user'  => get_current_user_id(),
			)
		);
	}
}
