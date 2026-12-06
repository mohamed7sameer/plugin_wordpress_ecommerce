<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Catalog filters for the mobile app (brands scoped to a category).
 */
class BookApp_API_Catalog {

	/**
	 * GET /catalog/filters?category={id}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function filters( WP_REST_Request $request ) {
		if ( ! taxonomy_exists( 'product_brand' ) ) {
			return BookApp_API_Helpers::error( 'bookapp_brands_unavailable', 'Product brands taxonomy is not available.', 501 );
		}

		$category_id = absint( $request->get_param( 'category' ) );
		$category    = null;

		if ( $category_id ) {
			$term = get_term( $category_id, 'product_cat' );
			if ( ! $term || is_wp_error( $term ) ) {
				return BookApp_API_Helpers::error( 'bookapp_category_missing', 'Category not found.', 404 );
			}
			if ( BookApp_API_Visibility::is_term_hidden( $term->term_id ) ) {
				return BookApp_API_Helpers::error( 'bookapp_category_missing', 'Category not found.', 404 );
			}

			$category = array(
				'id'    => (int) $term->term_id,
				'name'  => $term->name,
				'slug'  => $term->slug,
				'count' => self::visible_product_count_for_category( (int) $term->term_id ),
			);
		}

		$brands = self::brand_facets( $category_id );

		return rest_ensure_response(
			array(
				'category' => $category,
				'brands'   => $brands,
			)
		);
	}

	/**
	 * Brands that have at least one visible in-stock product (optionally inside a category).
	 *
	 * @param int $category_id Product category term ID, or 0 for all.
	 * @return array
	 */
	public static function brand_facets( $category_id = 0 ) {
		global $wpdb;

		$category_id = absint( $category_id );
		$hide_key    = BookApp_API_Visibility::META;

		$joins  = '';
		$params = array( $hide_key );

		if ( $category_id ) {
			$cat_ids = self::category_tree_ids( $category_id );
			if ( empty( $cat_ids ) ) {
				return array();
			}
			$placeholders = implode( ',', array_fill( 0, count( $cat_ids ), '%d' ) );
			$joins        = "
				INNER JOIN {$wpdb->term_relationships} tr_cat ON p.ID = tr_cat.object_id
				INNER JOIN {$wpdb->term_taxonomy} tt_cat
					ON tr_cat.term_taxonomy_id = tt_cat.term_taxonomy_id
					AND tt_cat.taxonomy = 'product_cat'
					AND tt_cat.term_id IN ( {$placeholders} )
			";
			$params = array_merge( array( $hide_key ), $cat_ids );
		}

		$query = "
			SELECT t.term_id, t.name, t.slug, COUNT(DISTINCT p.ID) AS product_count
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} stock
				ON p.ID = stock.post_id
				AND stock.meta_key = '_stock_status'
				AND stock.meta_value IN ( 'instock', 'onbackorder' )
			LEFT JOIN {$wpdb->postmeta} hide
				ON p.ID = hide.post_id
				AND hide.meta_key = %s
			INNER JOIN {$wpdb->term_relationships} tr_brand ON p.ID = tr_brand.object_id
			INNER JOIN {$wpdb->term_taxonomy} tt_brand
				ON tr_brand.term_taxonomy_id = tt_brand.term_taxonomy_id
				AND tt_brand.taxonomy = 'product_brand'
			INNER JOIN {$wpdb->terms} t ON t.term_id = tt_brand.term_id
			{$joins}
			WHERE p.post_type = 'product'
				AND p.post_status = 'publish'
				AND ( hide.meta_id IS NULL OR hide.meta_value <> '1' )
			GROUP BY t.term_id, t.name, t.slug
			HAVING product_count > 0
			ORDER BY product_count DESC, t.name ASC
		";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- dynamic IN list for category tree.
		$sql  = call_user_func_array( array( $wpdb, 'prepare' ), array_merge( array( $query ), $params ) );
		$rows = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $row ) {
			$term_id = (int) $row->term_id;
			$image   = BookApp_API_Helpers::term_image_url( $term_id );
			$out[]   = array(
				'id'    => $term_id,
				'name'  => $row->name,
				'slug'  => $row->slug,
				'count' => (int) $row->product_count,
				'image' => $image ? $image : null,
			);
		}

		return $out;
	}

	/**
	 * Category term + all descendants.
	 *
	 * @param int $category_id Term ID.
	 * @return int[]
	 */
	public static function category_tree_ids( $category_id ) {
		$category_id = absint( $category_id );
		if ( ! $category_id ) {
			return array();
		}

		$ids = array( $category_id );
		$children = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'child_of'   => $category_id,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		if ( ! is_wp_error( $children ) && $children ) {
			$ids = array_merge( $ids, array_map( 'intval', $children ) );
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Visible in-stock product count for a category (matches Store API list filters).
	 *
	 * @param int $category_id Term ID.
	 * @return int
	 */
	public static function visible_product_count_for_category( $category_id ) {
		global $wpdb;

		$cat_ids = self::category_tree_ids( $category_id );
		if ( empty( $cat_ids ) ) {
			return 0;
		}

		$hide_key     = BookApp_API_Visibility::META;
		$placeholders = implode( ',', array_fill( 0, count( $cat_ids ), '%d' ) );
		$params       = array_merge( array( $hide_key ), $cat_ids );

		$query = "
			SELECT COUNT(DISTINCT p.ID)
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} stock
				ON p.ID = stock.post_id
				AND stock.meta_key = '_stock_status'
				AND stock.meta_value IN ( 'instock', 'onbackorder' )
			LEFT JOIN {$wpdb->postmeta} hide
				ON p.ID = hide.post_id
				AND hide.meta_key = %s
			INNER JOIN {$wpdb->term_relationships} tr_cat ON p.ID = tr_cat.object_id
			INNER JOIN {$wpdb->term_taxonomy} tt_cat
				ON tr_cat.term_taxonomy_id = tt_cat.term_taxonomy_id
				AND tt_cat.taxonomy = 'product_cat'
				AND tt_cat.term_id IN ( {$placeholders} )
			WHERE p.post_type = 'product'
				AND p.post_status = 'publish'
				AND ( hide.meta_id IS NULL OR hide.meta_value <> '1' )
		";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- dynamic IN list for category tree.
		$sql = call_user_func_array( array( $wpdb, 'prepare' ), array_merge( array( $query ), $params ) );

		return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}
