<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Transient / object-cache responses for heavy public BookApp GETs.
 * Shared catalog is cached (empty wishlist/compare), then personal flags are patched per request.
 */
class BookApp_API_Response_Cache {

	const GROUP_PREFIX = 'bookapp_api_';
	const TTL          = 600; // 10 minutes.

	public static function init() {
		add_action( 'update_option_' . BookApp_API_Home_V2::OPTION, array( __CLASS__, 'flush_all' ), 10, 0 );
		add_action( 'update_option_' . BookApp_API_Products_Builder::OPTION, array( __CLASS__, 'flush_all' ), 10, 0 );
		add_action( 'update_option_bookapp_home', array( __CLASS__, 'flush_all' ), 10, 0 );
		add_action( 'update_option_bookapp_app_settings', array( __CLASS__, 'flush_all' ), 10, 0 );
		add_action( 'save_post_product', array( __CLASS__, 'flush_all' ), 20, 0 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'flush_all' ), 20, 0 );
		add_action( 'edited_product_cat', array( __CLASS__, 'flush_all' ), 20, 0 );
		add_action( 'edited_product_tag', array( __CLASS__, 'flush_all' ), 20, 0 );
	}

	public static function key( $endpoint, $lang ) {
		$lang = sanitize_key( (string) $lang );
		if ( ! in_array( $lang, array( 'ar', 'en' ), true ) ) {
			$lang = 'ar';
		}
		$ver = defined( 'BOOKAPP_API_VERSION' ) ? BOOKAPP_API_VERSION : '1';
		return self::GROUP_PREFIX . $endpoint . '_' . $lang . '_v' . $ver;
	}

	public static function get( $endpoint, $lang ) {
		$cached = get_transient( self::key( $endpoint, $lang ) );
		return is_array( $cached ) ? $cached : null;
	}

	public static function set( $endpoint, $lang, array $payload ) {
		set_transient( self::key( $endpoint, $lang ), $payload, self::TTL );
	}

	public static function flush_all() {
		foreach ( array( 'home_v2', 'product_layout', 'home_v1', 'settings' ) as $endpoint ) {
			foreach ( array( 'ar', 'en' ) as $lang ) {
				delete_transient( self::key( $endpoint, $lang ) );
			}
		}
	}

	/**
	 * Build (or reuse) a shared catalog payload, then apply this guest's wishlist/compare flags.
	 *
	 * @param string   $endpoint Cache bucket (home_v2|product_layout|home_v1).
	 * @param string   $lang     ar|en.
	 * @param string   $guest    Guest key.
	 * @param callable $builder  function( string $lang ): array — must use empty wish/compare.
	 * @return array{0: array, 1: string} Payload + HIT|MISS.
	 */
	public static function remember_catalog( $endpoint, $lang, $guest, $builder ) {
		$payload = self::get( $endpoint, $lang );
		$hit     = is_array( $payload );
		if ( ! $hit ) {
			$payload = call_user_func( $builder, $lang );
			if ( is_array( $payload ) ) {
				self::set( $endpoint, $lang, $payload );
			}
		}

		if ( ! is_array( $payload ) ) {
			return array( array(), 'MISS' );
		}

		$wish    = BookApp_API_Lists::wishlist_ids( $guest );
		$compare = BookApp_API_Lists::compare_ids( $guest );
		$payload = self::apply_list_flags( $payload, $wish, $compare );

		return array( $payload, $hit ? 'HIT' : 'MISS' );
	}

	/**
	 * Patch in_wishlist / in_compare on nested product cards without rebuilding the catalog.
	 */
	public static function apply_list_flags( array $payload, array $wish, array $compare ) {
		$wish    = array_map( 'intval', $wish );
		$compare = array_map( 'intval', $compare );

		// v2 / product-layout
		if ( ! empty( $payload['components'] ) && is_array( $payload['components'] ) ) {
			foreach ( $payload['components'] as &$component ) {
				if ( empty( $component['data'] ) || ! is_array( $component['data'] ) ) {
					continue;
				}
				$data = &$component['data'];
				if ( ! empty( $data['products'] ) && is_array( $data['products'] ) ) {
					foreach ( $data['products'] as &$product ) {
						$product = self::patch_product_node( $product, $wish, $compare );
					}
					unset( $product );
				}
				if ( ! empty( $data['items'] ) && is_array( $data['items'] ) ) {
					foreach ( $data['items'] as &$item ) {
						if ( isset( $item['id'] ) && ( array_key_exists( 'in_wishlist', $item ) || isset( $item['prices'] ) ) ) {
							$item = self::patch_product_node( $item, $wish, $compare );
						}
					}
					unset( $item );
				}
				unset( $data );
			}
			unset( $component );
		}

		// v1 home
		if ( ! empty( $payload['sections'] ) && is_array( $payload['sections'] ) ) {
			foreach ( $payload['sections'] as &$section ) {
				if ( empty( $section['products'] ) || ! is_array( $section['products'] ) ) {
					continue;
				}
				foreach ( $section['products'] as &$product ) {
					$product = self::patch_product_node( $product, $wish, $compare );
				}
				unset( $product );
			}
			unset( $section );
		}

		return $payload;
	}

	private static function patch_product_node( $node, array $wish, array $compare ) {
		if ( ! is_array( $node ) || empty( $node['id'] ) ) {
			return $node;
		}
		$id = (int) $node['id'];
		if ( array_key_exists( 'in_wishlist', $node ) ) {
			$node['in_wishlist'] = in_array( $id, $wish, true );
		}
		if ( array_key_exists( 'in_compare', $node ) ) {
			$node['in_compare'] = in_array( $id, $compare, true );
		}
		return $node;
	}
}
