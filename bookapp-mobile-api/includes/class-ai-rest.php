<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * GET bookapp/v1/ai/status, POST bookapp/v1/ai/chat and GET bookapp/v1/search.
 * All are per user (tester gate), so they are never page cached.
 */
class BookApp_API_AI_REST {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			BOOKAPP_API_NS,
			'/ai/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			BOOKAPP_API_NS,
			'/ai/chat',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'chat' ),
				'permission_callback' => array( __CLASS__, 'allowed' ),
			)
		);
		register_rest_route(
			BOOKAPP_API_NS,
			'/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'search' ),
				'permission_callback' => array( __CLASS__, 'allowed' ),
			)
		);
	}

	private static function no_cache() {
		do_action( 'litespeed_control_set_nocache', 'bookapp ai' );
		nocache_headers();
	}

	public static function allowed() {
		self::no_cache();
		if ( BookApp_API_AI_Settings::user_has_access() ) {
			return true;
		}
		// Look like a missing route to everyone outside the test group.
		return BookApp_API_Helpers::error( 'rest_no_route', 'No route was found matching the URL and request method.', 404 );
	}

	public static function status() {
		self::no_cache();
		$access = BookApp_API_AI_Settings::user_has_access();
		return rest_ensure_response(
			array(
				'search' => $access && BookApp_API_Algolia::is_ready(),
				'chat'   => $access && BookApp_API_AI_Chat::is_ready(),
			)
		);
	}

	public static function chat( WP_REST_Request $request ) {
		$lang = BookApp_API_Helpers::request_lang( $request );
		if ( ! BookApp_API_AI_Chat::is_ready() ) {
			return BookApp_API_Helpers::error( 'bookapp_chat_unavailable', 'Chat is not available yet.', 503 );
		}
		$params  = BookApp_API_Helpers::json_params( $request );
		$message = isset( $params['message'] ) && is_string( $params['message'] ) ? $params['message'] : '';
		BookApp_API_AI_Chat_Log::begin( $request, is_array( $params ) ? $params : array(), $lang );
		$result = BookApp_API_AI_Chat::reply(
			$message,
			isset( $params['history'] ) ? $params['history'] : array(),
			(string) ( $request->get_header( 'cart-token' ) ? $request->get_header( 'cart-token' ) : ( isset( $params['cart_token'] ) && is_string( $params['cart_token'] ) ? $params['cart_token'] : '' ) )
		);
		BookApp_API_AI_Chat_Log::finish( $message, $result );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	public static function search( WP_REST_Request $request ) {
		$lang = BookApp_API_Helpers::request_lang( $request );

		if ( ! BookApp_API_Algolia::is_ready() ) {
			return BookApp_API_Helpers::error( 'bookapp_search_unavailable', 'Search is not available yet.', 503 );
		}

		$result = BookApp_API_Algolia::search(
			array(
				'q'         => sanitize_text_field( (string) $request->get_param( 'q' ) ),
				'author'    => absint( $request->get_param( 'author' ) ),
				'publisher' => absint( $request->get_param( 'publisher' ) ),
				'category'  => absint( $request->get_param( 'category' ) ),
				'brand'     => absint( $request->get_param( 'brand' ) ),
				'sort'      => sanitize_key( (string) $request->get_param( 'sort' ) ),
				'page'      => $request->get_param( 'page' ) ? absint( $request->get_param( 'page' ) ) : 1,
				'per_page'  => $request->get_param( 'per_page' ) ? absint( $request->get_param( 'per_page' ) ) : 20,
			)
		);
		if ( is_wp_error( $result ) ) {
			// Provider messages stay in the admin screen, not in the app.
			return BookApp_API_Helpers::error( 'bookapp_search_failed', 'Search failed. Try again.', 502 );
		}

		// The index can lag a few seconds behind stock changes.
		$ids = array();
		foreach ( $result['ids'] as $id ) {
			$product = wc_get_product( $id );
			if ( $product && 'publish' === $product->get_status() && 'outofstock' !== $product->get_stock_status() ) {
				$ids[] = $id;
			}
		}

		$guest = BookApp_API_Guest::current_key( $request, false );

		return rest_ensure_response(
			array(
				'items'       => BookApp_API_Helpers::products_by_ids( $ids, $lang, BookApp_API_Lists::wishlist_ids( $guest ), BookApp_API_Lists::compare_ids( $guest ) ),
				'total'       => $result['total'],
				'page'        => $result['page'],
				'per_page'    => $result['per_page'],
				'total_pages' => $result['total_pages'],
			)
		);
	}
}
