<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * شاشة المنتجات (Product Layout) — مبنية على كومبوننتس products_section فقط.
 * مطابقة لفكرة الهوم الجديدة لكن نوع واحد بس. التخزين في option منفصل تمامًا
 * عن الهوم (bookapp_home_components) ولا يلمسها.
 * الـ endpoint: GET /wp-json/bookapp/v2/product-layout
 */
class BookApp_API_Products_Builder {

	const OPTION = 'bookapp_products_components';

	/**
	 * النوع الوحيد المسموح في الشاشة دي.
	 */
	public static function types() {
		return array( 'products_section', 'recently_viewed_products' );
	}

	/**
	 * سيكشنات افتراضية — بتظهر لحد أول حفظ من صفحة Product Builder.
	 */
	public static function defaults() {
		return array(
			array(
				'type'    => 'products_section',
				'enabled' => 1,
				'data'    => array(
					'title'         => array( 'ar' => 'تخفيضات متجر كتب اي حاجة', 'en' => 'On sale' ),
					'button'        => array( 'ar' => 'عرض الكل', 'en' => 'View all' ),
					'sort_by'       => 'newest',
					'action_type'   => 'sale',
					'action_target' => '',
					'limit'         => 10,
				),
			),
			array(
				'type'    => 'products_section',
				'enabled' => 1,
				'data'    => array(
					'title'         => array( 'ar' => 'المنتجات المميزة', 'en' => 'Featured products' ),
					'button'        => array( 'ar' => 'عرض الكل', 'en' => 'View all' ),
					'sort_by'       => 'newest',
					'action_type'   => 'featured',
					'action_target' => '',
					'limit'         => 10,
				),
			),
			array(
				'type'    => 'products_section',
				'enabled' => 1,
				'data'    => array(
					'title'         => array( 'ar' => 'إصدارات حديثة', 'en' => 'New releases' ),
					'button'        => array( 'ar' => 'عرض الكل', 'en' => 'View all' ),
					'sort_by'       => 'newest',
					'action_type'   => 'category',
					'action_target' => '198',
					'limit'         => 10,
				),
			),
		);
	}

	public static function get() {
		$saved = get_option( self::OPTION, null );
		return is_array( $saved ) ? $saved : self::defaults();
	}

	/**
	 * نفس شكل رد الهوم الجديدة: { lang, components: [ { component, data } ] }.
	 * بيعيد استخدام باني سيكشن المنتجات من BookApp_API_Home_V2 حرفيًا — بما فيه
	 * منطق إخفاء التيرمز/المنتجات المخفية من التطبيق.
	 */
	public static function payload( $lang, $guest_key ) {
		$components = self::get();
		$wish       = BookApp_API_Lists::wishlist_ids( $guest_key );
		$compare    = BookApp_API_Lists::compare_ids( $guest_key );

		$out = array();
		foreach ( $components as $component ) {
			if ( empty( $component['type'] ) || ! in_array( $component['type'], self::types(), true ) ) {
				continue;
			}
			if ( isset( $component['enabled'] ) && ! $component['enabled'] ) {
				continue;
			}
			$type = $component['type'];
			$data = isset( $component['data'] ) && is_array( $component['data'] ) ? $component['data'] : array();

			if ( 'recently_viewed_products' === $type ) {
				$built = BookApp_API_Home_V2::recently_viewed_payload( $data, $lang );
			} else {
				$built = BookApp_API_Home_V2::products_section_payload( $data, $lang, $wish, $compare );
			}

			// null = السيكشن مرتبط بتيرم مخفي من التطبيق → يتشال بالكامل.
			if ( null !== $built ) {
				$out[] = array(
					'component' => $type,
					'data'      => $built,
				);
			}
		}

		return array(
			'lang'       => $lang,
			'components' => $out,
		);
	}
}
