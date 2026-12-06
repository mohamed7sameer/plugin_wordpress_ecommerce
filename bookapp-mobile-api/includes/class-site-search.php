<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Website product search (results page + WoodMart live search) through Algolia,
 * for users who pass the AI Setting gate. Everyone else, and any failure,
 * keeps the normal WordPress search.
 */
class BookApp_API_Site_Search {

	const FLAG  = 'bookapp_algolia';
	const LIMIT = 1000;

	public static function init() {
		// After WooCommerce has set its catalog ordering (priority 10).
		add_action( 'pre_get_posts', array( __CLASS__, 'main_query' ), 99 );
		add_filter( 'woodmart_ajax_search_args', array( __CLASS__, 'live_search' ), 99, 2 );
		// Remove the SQL text matching (core + theme) for queries Algolia answered.
		add_filter( 'posts_search', array( __CLASS__, 'strip_sql' ), 9999, 2 );
		add_filter( 'posts_search_orderby', array( __CLASS__, 'strip_sql' ), 9999, 2 );
	}

	/** @return int[]|null Null means "leave the search as it is". */
	private static function ids( $term ) {
		$term = sanitize_text_field( (string) $term );
		if ( '' === $term || ! BookApp_API_AI_Settings::user_has_access() || ! BookApp_API_Algolia::is_ready() ) {
			return null;
		}
		$ids = BookApp_API_Algolia::search_ids( $term, self::LIMIT );
		if ( is_wp_error( $ids ) ) {
			return null;
		}
		// An empty post__in would match everything.
		return $ids ? $ids : array( 0 );
	}

	public static function main_query( $query ) {
		if ( is_admin() || ! $query->is_main_query() || ! $query->is_search() || ! in_array( 'product', (array) $query->get( 'post_type' ), true ) ) {
			return;
		}
		$ids = self::ids( $query->get( 's' ) );
		if ( null === $ids ) {
			return;
		}
		do_action( 'litespeed_control_set_nocache', 'bookapp search' );

		$query->set( self::FLAG, 1 );
		$query->set( 'post__in', $ids );

		// Keep an ordering the visitor picked; otherwise use Algolia relevance.
		$chosen = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( '' === $chosen || 'relevance' === $chosen ) {
			$query->set( 'orderby', 'post__in' );
		}
	}

	public static function live_search( $args, $post_type ) {
		if ( 'product' !== $post_type || empty( $args['s'] ) ) {
			return $args;
		}
		$ids = self::ids( $args['s'] );
		if ( null === $ids ) {
			return $args;
		}
		$args[ self::FLAG ] = 1;
		$args['post__in']   = $ids;
		$args['orderby']    = 'post__in';
		return $args;
	}

	public static function strip_sql( $sql, $query ) {
		return $query->get( self::FLAG ) ? '' : $sql;
	}
}
