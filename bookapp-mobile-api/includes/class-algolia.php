<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Algolia indexing and search. Only products that are published, searchable,
 * in stock and shown in the app are kept in the index, so unavailable books are
 * excluded by the first query itself.
 */
class BookApp_API_Algolia {

	const STATE  = 'bookapp_algolia_state';
	const GROUP  = 'bookapp-algolia';
	const BATCH  = 'bookapp_algolia_reindex_batch';
	const SYNC   = 'bookapp_algolia_sync';
	const PAGES  = 'bookapp_algolia_pages_sync';
	const SIZE   = 200;
	const BATCH_SIZE  = 50; // Full reindex: small enough to finish inside one request.
	const MAX_RETRIES = 3;
	const CACHE_VER = 'bookapp_search_cache_ver';

	private static $queue = array();
	private static $pages_queue = array();

	public static function init() {
		add_action( self::BATCH, array( __CLASS__, 'reindex_batch' ), 10, 2 );
		// A batch that dies or times out would otherwise end the whole run.
		add_action( 'action_scheduler_failed_action', array( __CLASS__, 'retry_batch' ) );
		add_action( 'action_scheduler_failed_execution', array( __CLASS__, 'retry_batch' ) );
		add_action( 'action_scheduler_unexpected_shutdown', array( __CLASS__, 'retry_batch' ) );
		add_action( self::SYNC, array( __CLASS__, 'sync' ), 10, 1 );
		add_action( self::PAGES, array( __CLASS__, 'sync_pages' ), 10, 1 );
		add_action( 'save_post_page', array( __CLASS__, 'queue_info' ), 20, 1 );
		add_action( 'save_post_post', array( __CLASS__, 'queue_info' ), 20, 1 );
		add_action( 'shutdown', array( __CLASS__, 'flush_pages_queue' ) );

		add_action( 'woocommerce_new_product', array( __CLASS__, 'queue' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'queue' ) );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'queue' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'queue' ) );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'queue' ) );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'queue' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'queue_status' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'queue_post' ) );
		add_action( 'added_post_meta', array( __CLASS__, 'queue_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'queue_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'queue_meta' ), 10, 3 );
		add_action( 'shutdown', array( __CLASS__, 'flush_queue' ) );
	}

	public static function is_configured() {
		$s = BookApp_API_AI_Settings::get();
		return '' !== $s['algolia_app_id'] && '' !== $s['algolia_key'];
	}

	public static function state() {
		$state = get_option( self::STATE, array() );
		return is_array( $state ) ? $state : array();
	}

	private static function set_state( array $changes ) {
		update_option( self::STATE, array_merge( self::state(), $changes ), false );
	}

	/** True once a full indexing run has completed. */
	public static function is_ready() {
		return self::is_configured() && ! empty( self::state()['finished'] );
	}

	private static function index_name( $newest = false ) {
		$name = BookApp_API_AI_Settings::get()['algolia_index'];
		return $newest ? $name . '_newest' : $name;
	}

	/** Separate Algolia index for store pages and blog articles (chat store_info). */
	public static function pages_index_name() {
		return self::index_name() . '_pages';
	}

	public static function pages_ready() {
		return self::is_configured() && ! empty( self::state()['pages_finished'] );
	}

	/**
	 * @return array|WP_Error Decoded response.
	 */
	private static function request( $method, $index, $path, $body = null, $read = false ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'bookapp_search_unavailable', 'Algolia مش متظبط في AI Setting.', array( 'status' => 503 ) );
		}
		$s    = BookApp_API_AI_Settings::get();
		$host = 'https://' . strtolower( $s['algolia_app_id'] ) . ( $read ? '-dsn' : '' ) . '.algolia.net';
		$args = array(
			'method'  => $method,
			'timeout' => $read ? 10 : 30,
			'headers' => array(
				'X-Algolia-Application-Id' => $s['algolia_app_id'],
				'X-Algolia-API-Key'        => $s['algolia_key'],
				'Content-Type'             => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $host . '/1/indexes/' . rawurlencode( $index ) . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'bookapp_search_failed', $response->get_error_message(), array( 'status' => 502 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code > 299 ) {
			$message = isset( $data['message'] ) ? $data['message'] : 'HTTP ' . $code;
			return new WP_Error( 'bookapp_search_failed', 'Algolia: ' . $message, array( 'status' => 502 ) );
		}
		return is_array( $data ) ? $data : array();
	}

	/** Same folding for indexed text and for the customer's query. */
	public static function normalize( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/[\x{0610}-\x{061A}\x{0640}\x{064B}-\x{065F}\x{0670}]/u', '', $text );
		$text = strtr(
			(string) $text,
			array(
				'أ' => 'ا',
				'إ' => 'ا',
				'آ' => 'ا',
				'ٱ' => 'ا',
				'ى' => 'ي',
				'ة' => 'ه',
			)
		);
		return trim( preg_replace( '/\s+/u', ' ', $text ) );
	}

	private static function apply_index_settings() {
		$settings = array(
			'searchableAttributes' => array( 'title', 'sku', 'authors', 'publishers', 'brands', 'categories', 'tags', 'unordered(text)' ),
			'customRanking'        => array( 'desc(sales)', 'desc(date)' ),
			'attributesToRetrieve' => array( 'objectID' ),
			'attributesToHighlight' => array(),
			'queryLanguages'       => array( 'ar', 'en' ),
			'indexLanguages'       => array( 'ar' ),
			'removeWordsIfNoResults' => 'lastWords',
		);

		$result = self::request( 'PUT', self::index_name(), '/settings', $settings + array( 'replicas' => array( self::index_name( true ) ) ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return self::request(
			'PUT',
			self::index_name( true ),
			'/settings',
			$settings + array( 'ranking' => array( 'desc(date)', 'typo', 'words', 'filters', 'proximity', 'attribute', 'exact', 'custom' ) )
		);
	}

	private static function is_eligible( $product ) {
		return $product instanceof WC_Product
			&& ! $product->is_type( 'variation' )
			&& 'publish' === $product->get_status()
			&& '' === (string) $product->get_post_password()
			&& in_array( $product->get_catalog_visibility(), array( 'visible', 'search' ), true )
			&& in_array( $product->get_stock_status(), array( 'instock', 'onbackorder' ), true )
			&& ! BookApp_API_Visibility::is_product_hidden( $product->get_id() );
	}

	private static function terms( $product_id, $taxonomy ) {
		$terms = taxonomy_exists( $taxonomy ) ? get_the_terms( $product_id, $taxonomy ) : array();
		$ids   = array();
		$names = array();
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$ids[]   = (int) $term->term_id;
				$names[] = self::normalize( $term->name );
				if ( 'product_cat' === $taxonomy || 'product_brand' === $taxonomy ) {
					$ids = array_merge( $ids, array_map( 'intval', get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) ) );
				}
			}
		}
		return array( array_values( array_unique( $ids ) ), $names );
	}

	private static function record( WC_Product $product, $run ) {
		$id = $product->get_id();
		list( $author_ids, $authors )       = self::terms( $id, 'pa_writer' );
		list( $publisher_ids, $publishers ) = self::terms( $id, 'pa_publisher' );
		list( $category_ids, $categories )  = self::terms( $id, 'product_cat' );
		list( $brand_ids, $brands )         = self::terms( $id, 'product_brand' );
		$created = $product->get_date_created();
		$text    = $product->get_short_description() . ' ' . $product->get_description();

		return array(
			'objectID'      => (string) $id,
			'title'         => self::normalize( $product->get_name() ),
			'sku'           => $product->get_sku(),
			'authors'       => $authors,
			'publishers'    => $publishers,
			'categories'    => $categories,
			'brands'        => $brands,
			'tags'          => array_map( array( __CLASS__, 'normalize' ), array_filter( (array) get_post_meta( $id, BookApp_API_Enricher::META, true ) ) ),
			// Algolia rejects records over 10KB.
			'text'          => mb_substr( self::normalize( strip_shortcodes( $text ) ), 0, 1500 ),
			'author_ids'    => $author_ids,
			'publisher_ids' => $publisher_ids,
			'category_ids'  => $category_ids,
			'brand_ids'     => $brand_ids,
			'year'          => self::publication_year( $id ),
			'date'          => $created ? $created->getTimestamp() : 0,
			'sales'         => (int) $product->get_total_sales(),
			'run'           => (int) $run,
		);
	}

	/** Publication year from cached Google Books meta, or 0 when unknown. */
	private static function publication_year( $product_id ) {
		$info = get_post_meta( $product_id, BookApp_API_Book_Info::META, true );
		if ( ! is_array( $info ) || empty( $info['published'] ) || ! empty( $info['none'] ) ) {
			return 0;
		}
		if ( preg_match( '/(19|20)\d{2}/', (string) $info['published'], $m ) ) {
			$year = (int) $m[0];
			return ( $year >= 1800 && $year <= (int) gmdate( 'Y' ) + 1 ) ? $year : 0;
		}
		return 0;
	}

	/** Upsert eligible products and delete the rest. */
	private static function push( array $ids, $run ) {
		$requests = array();
		$indexed  = 0;
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( self::is_eligible( $product ) ) {
				$requests[] = array(
					'action' => 'updateObject',
					'body'   => self::record( $product, $run ),
				);
				++$indexed;
			} else {
				$requests[] = array(
					'action' => 'deleteObject',
					'body'   => array( 'objectID' => (string) $id ),
				);
			}
		}
		if ( ! $requests ) {
			return 0;
		}
		$result = self::request( 'POST', self::index_name(), '/batch', array( 'requests' => $requests ) );
		return is_wp_error( $result ) ? $result : $indexed;
	}

	public static function start_reindex() {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return new WP_Error( 'bookapp_no_scheduler', 'Action Scheduler غير متاح.' );
		}
		$result = self::apply_index_settings();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$pages = self::reindex_pages();
		if ( is_wp_error( $pages ) ) {
			return $pages;
		}
		as_unschedule_all_actions( self::BATCH, null, self::GROUP );
		$run = time();
		self::set_state(
			array(
				'running' => $run,
				'indexed' => 0,
				'error'   => '',
			)
		);
		as_enqueue_async_action( self::BATCH, array( 0, $run ), self::GROUP );
		return true;
	}

	public static function reindex_batch( $after_id, $run ) {
		global $wpdb;

		$state = self::state();
		if ( empty( $state['running'] ) || (int) $state['running'] !== (int) $run ) {
			return;
		}

		$ids = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
					(int) $after_id,
					self::BATCH_SIZE
				)
			)
		);

		if ( ! $ids ) {
			// Drop records that this run did not touch (removed or no longer eligible).
			update_option( self::CACHE_VER, time(), false );
			$result = self::request( 'POST', self::index_name(), '/deleteByQuery', array( 'filters' => 'run < ' . (int) $run ) );
			self::set_state(
				is_wp_error( $result )
					? array( 'running' => 0, 'error' => $result->get_error_message() )
					: array( 'running' => 0, 'finished' => time() )
			);
			return;
		}

		_prime_post_caches( $ids );
		$indexed = self::push( $ids, $run );
		if ( is_wp_error( $indexed ) ) {
			self::set_state( array( 'running' => 0, 'error' => $indexed->get_error_message() ) );
			return;
		}
		self::set_state( array( 'indexed' => (int) $state['indexed'] + $indexed ) );
		as_enqueue_async_action( self::BATCH, array( max( $ids ), (int) $run ), self::GROUP );
	}

	/** Queue a failed reindex batch again, a few times at most. */
	public static function retry_batch( $action_id ) {
		if ( ! class_exists( 'ActionScheduler' ) ) {
			return;
		}
		$action = ActionScheduler::store()->fetch_action( $action_id );
		if ( self::BATCH !== $action->get_hook() ) {
			return;
		}
		$args  = array_values( $action->get_args() );
		$state = self::state();
		if ( 2 !== count( $args ) || empty( $state['running'] ) || (int) $state['running'] !== (int) $args[1] ) {
			return;
		}
		$key   = 'bookapp_algolia_retry_' . (int) $args[1] . '_' . (int) $args[0];
		$tries = (int) get_transient( $key );
		if ( $tries >= self::MAX_RETRIES ) {
			self::set_state( array( 'running' => 0, 'error' => 'Reindex stopped after product ' . (int) $args[0] ) );
			return;
		}
		set_transient( $key, $tries + 1, DAY_IN_SECONDS );
		as_enqueue_async_action( self::BATCH, $args, self::GROUP );
	}

	public static function queue( $product ) {
		$product = $product instanceof WC_Product ? $product : wc_get_product( $product );
		if ( ! $product ) {
			return;
		}
		$id                  = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		self::$queue[ $id ] = $id;
	}

	public static function queue_post( $post_id ) {
		$type = get_post_type( $post_id );
		if ( 'product' === $type ) {
			self::$queue[ (int) $post_id ] = (int) $post_id;
		} elseif ( in_array( $type, array( 'page', 'post' ), true ) ) {
			self::queue_info( $post_id );
		}
	}

	public static function queue_info( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id > 0 && ! wp_is_post_revision( $post_id ) && ! wp_is_post_autosave( $post_id ) ) {
			self::$pages_queue[ $post_id ] = $post_id;
		}
	}

	public static function flush_pages_queue() {
		if ( ! self::$pages_queue || ! self::is_configured() || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		as_enqueue_async_action( self::PAGES, array( array_values( self::$pages_queue ) ), self::GROUP );
		self::$pages_queue = array();
	}

	public static function queue_status( $new_status, $old_status, $post ) {
		if ( $new_status !== $old_status ) {
			self::queue_post( $post->ID );
		}
	}

	public static function queue_meta( $meta_id, $post_id, $meta_key ) {
		if ( BookApp_API_Visibility::META === $meta_key ) {
			self::queue_post( $post_id );
		}
	}

	public static function flush_queue() {
		if ( ! self::$queue || ! self::is_configured() || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		foreach ( array_chunk( array_values( self::$queue ), self::SIZE ) as $chunk ) {
			as_enqueue_async_action( self::SYNC, array( $chunk ), self::GROUP );
		}
		self::$queue = array();
	}

	public static function sync( $ids ) {
		if ( ! self::is_configured() ) {
			return;
		}
		$state = self::state();
		$run   = ! empty( $state['running'] ) ? (int) $state['running'] : time();
		$result = self::push( array_map( 'absint', (array) $ids ), $run );
		update_option( self::CACHE_VER, time(), false ); // Drops the cached search results.
		if ( is_wp_error( $result ) ) {
			self::set_state( array( 'error' => $result->get_error_message() ) );
		}
	}

	/**
	 * Matching product IDs in relevance order, for the website search.
	 *
	 * @return int[]|WP_Error
	 */
	public static function search_ids( $term, $limit ) {
		$data = self::request(
			'POST',
			self::index_name(),
			'/query',
			array(
				'query'       => self::normalize( $term ),
				'hitsPerPage' => (int) $limit,
			),
			true
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return array_map( 'intval', wp_list_pluck( isset( $data['hits'] ) ? $data['hits'] : array(), 'objectID' ) );
	}

	/**
	 * @param array $args q, author, publisher, category, brand, sort, page, per_page.
	 * @return array|WP_Error { ids, total, page, per_page, total_pages }
	 */
	public static function search( array $args ) {
		$per_page = min( 50, max( 1, isset( $args['per_page'] ) ? (int) $args['per_page'] : 20 ) );
		$page     = max( 1, isset( $args['page'] ) ? (int) $args['page'] : 1 );

		$filters = array();
		$map     = array(
			'author'    => 'author_ids',
			'publisher' => 'publisher_ids',
			'category'  => 'category_ids',
			'brand'     => 'brand_ids',
		);
		foreach ( $map as $key => $attribute ) {
			if ( ! empty( $args[ $key ] ) ) {
				$filters[] = $attribute . '=' . (int) $args[ $key ];
			}
		}
		if ( ! empty( $args['year_from'] ) ) {
			$filters[] = 'year>=' . (int) $args['year_from'];
		}
		if ( ! empty( $args['year_to'] ) ) {
			$filters[] = 'year<=' . (int) $args['year_to'];
		}
		// Year filters must not match unknown years (0).
		if ( ! empty( $args['year_from'] ) || ! empty( $args['year_to'] ) ) {
			$filters[] = 'year>0';
		}

		$body = array(
			'query'       => self::normalize( isset( $args['q'] ) ? $args['q'] : '' ),
			'page'        => $page - 1,
			'hitsPerPage' => $per_page,
		);
		if ( $filters ) {
			$body['numericFilters'] = $filters;
		}
		if ( ! empty( $args['strict'] ) ) {
			// Every word must match: no padding with books that match only part of the phrase.
			$body['removeWordsIfNoResults'] = 'none';
			// Titles, authors, categories and topic tags only: descriptions match almost anything.
			$body['restrictSearchableAttributes'] = array( 'title', 'authors', 'publishers', 'categories', 'tags' );
		}

		$newest = isset( $args['sort'] ) && 'newest' === $args['sort'];

		// Result IDs only (stock and price are checked live by the callers); dropped whenever the index changes.
		$cache_key = 'bookapp_alg_' . md5( (int) get_option( self::CACHE_VER, 1 ) . wp_json_encode( array( $newest, $body ) ) );
		$data      = get_transient( $cache_key );
		if ( ! is_array( $data ) ) {
			$data = self::request( 'POST', self::index_name( $newest ), '/query', $body, true );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			set_transient( $cache_key, $data, 10 * MINUTE_IN_SECONDS );
		}

		$ids = array();
		foreach ( isset( $data['hits'] ) ? $data['hits'] : array() as $hit ) {
			$ids[] = (int) $hit['objectID'];
		}
		return array(
			'ids'         => $ids,
			'total'       => isset( $data['nbHits'] ) ? (int) $data['nbHits'] : count( $ids ),
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => isset( $data['nbPages'] ) ? (int) $data['nbPages'] : 1,
		);
	}

	private static function apply_pages_index_settings() {
		return self::request(
			'PUT',
			self::pages_index_name(),
			'/settings',
			array(
				'searchableAttributes'     => array( 'title', 'unordered(text)' ),
				'attributesToRetrieve'     => array( 'objectID', 'title', 'type', 'url' ),
				'attributesToHighlight'    => array( 'title', 'text' ),
				'queryLanguages'           => array( 'ar', 'en' ),
				'indexLanguages'           => array( 'ar', 'en' ),
				'removeStopWords'          => array( 'ar', 'en' ),
				'ignorePlurals'            => array( 'ar', 'en' ),
				// Customer questions include filler words (ينفع، لو) that policy pages do not repeat.
				'removeWordsIfNoResults'   => 'allOptional',
				'attributesForFaceting'    => array( 'filterOnly(run)' ),
			)
		);
	}

	/** Full rebuild of the pages/posts index used by chat store_info. */
	public static function reindex_pages() {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'bookapp_search_unavailable', 'Algolia مش متظبط في AI Setting.', array( 'status' => 503 ) );
		}
		$settings = self::apply_pages_index_settings();
		if ( is_wp_error( $settings ) ) {
			self::set_state( array( 'pages_error' => $settings->get_error_message() ) );
			return $settings;
		}
		$synonyms = self::apply_pages_synonyms();
		if ( is_wp_error( $synonyms ) ) {
			self::set_state( array( 'pages_error' => $synonyms->get_error_message() ) );
			return $synonyms;
		}
		$run = time();
		$ids = array_keys( BookApp_API_AI_Extras::info_items() );
		$indexed = self::push_pages( $ids, $run );
		if ( is_wp_error( $indexed ) ) {
			self::set_state( array( 'pages_error' => $indexed->get_error_message() ) );
			return $indexed;
		}
		$cleared = self::request( 'POST', self::pages_index_name(), '/deleteByQuery', array( 'filters' => 'run < ' . (int) $run ) );
		if ( is_wp_error( $cleared ) ) {
			self::set_state( array( 'pages_error' => $cleared->get_error_message() ) );
			return $cleared;
		}
		self::set_state(
			array(
				'pages_finished' => time(),
				'pages_indexed'  => (int) $indexed,
				'pages_error'    => '',
			)
		);
		return (int) $indexed;
	}

	public static function sync_pages( $ids ) {
		if ( ! self::is_configured() ) {
			return;
		}
		$state = self::state();
		$run   = ! empty( $state['pages_finished'] ) ? (int) $state['pages_finished'] : time();
		$result = self::push_pages( array_map( 'absint', (array) $ids ), $run );
		if ( is_wp_error( $result ) ) {
			self::set_state( array( 'pages_error' => $result->get_error_message() ) );
		}
	}

	private static function page_record( $post, $run ) {
		$text = BookApp_API_AI_Extras::info_text( $post );
		$lang = function_exists( 'pll_get_post_language' ) ? (string) pll_get_post_language( $post->ID ) : '';
		return array(
			'objectID' => (string) $post->ID,
			'title'    => self::normalize( $post->post_title ),
			'text'     => mb_substr( self::normalize( $text ), 0, 4000 ),
			'type'     => $post->post_type,
			'url'      => get_permalink( $post ),
			'lang'     => $lang,
			'date'     => get_post_time( 'U', true, $post ),
			'run'      => (int) $run,
		);
	}

	private static function push_pages( array $ids, $run ) {
		$items    = BookApp_API_AI_Extras::info_items();
		$requests = array();
		$indexed  = 0;
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( isset( $items[ $id ] ) ) {
				$requests[] = array(
					'action' => 'updateObject',
					'body'   => self::page_record( $items[ $id ], $run ),
				);
				++$indexed;
			} else {
				$requests[] = array(
					'action' => 'deleteObject',
					'body'   => array( 'objectID' => (string) $id ),
				);
			}
		}
		if ( ! $requests ) {
			return 0;
		}
		$result = self::request( 'POST', self::pages_index_name(), '/batch', array( 'requests' => $requests ) );
		return is_wp_error( $result ) ? $result : $indexed;
	}

	/** Colloquial store-policy words Algolia should treat as the same term. */
	private static function apply_pages_synonyms() {
		return self::request(
			'POST',
			self::pages_index_name(),
			'/synonyms/batch?replaceExistingSynonyms=true',
			array(
				array(
					'objectID' => 'bookapp-refund',
					'type'     => 'synonym',
					'synonyms' => array( 'ارجع', 'ارجاع', 'رجوع', 'استرجاع', 'استرداد', 'مرتجع', 'ترجيع', 'refund', 'return', 'returns' ),
				),
				array(
					'objectID' => 'bookapp-shipping',
					'type'     => 'synonym',
					'synonyms' => array( 'شحن', 'توصيل', 'shipping', 'delivery' ),
				),
				array(
					'objectID' => 'bookapp-privacy',
					'type'     => 'synonym',
					'synonyms' => array( 'خصوصيه', 'privacy' ),
				),
				array(
					'objectID' => 'bookapp-terms',
					'type'     => 'synonym',
					'synonyms' => array( 'شروط', 'terms', 'conditions' ),
				),
				array(
					'objectID' => 'bookapp-about',
					'type'     => 'synonym',
					'synonyms' => array( 'من نحن', 'about' ),
				),
				array(
					'objectID' => 'bookapp-contact',
					'type'     => 'synonym',
					'synonyms' => array( 'اتصل', 'contact' ),
				),
				array(
					'objectID' => 'bookapp-faq',
					'type'     => 'synonym',
					'synonyms' => array( 'اسئله شائعه', 'faq' ),
				),
			)
		);
	}

	/**
	 * Policy pages are stored in Arabic. Map a Latin store question onto those titles
	 * so "privacy policy" and "refund policy" hit the same pages as the Arabic words.
	 */
	public static function pages_query( $query ) {
		$query = trim( (string) $query );
		if ( '' === $query || preg_match( '/\p{Arabic}/u', $query ) ) {
			return $query;
		}
		$q    = strtolower( $query );
		$map  = array(
			'privacy policy'      => 'خصوصيه',
			'privacy'             => 'خصوصيه',
			'return policy'       => 'استرجاع استرداد',
			'refund policy'       => 'استرجاع استرداد',
			'refund'              => 'استرجاع استرداد',
			'returns'             => 'استرجاع',
			'return'              => 'استرجاع',
			'terms of use'        => 'شروط الاستخدام',
			'terms and conditions'=> 'شروط الاستخدام',
			'terms'               => 'شروط',
			'shipping'            => 'شحن توصيل',
			'delivery'            => 'توصيل شحن',
			'about us'            => 'من نحن',
			'who are you'         => 'من نحن',
			'contact us'          => 'اتصل بنا',
			'contact'             => 'اتصل بنا',
			'frequently asked'    => 'الاسئله الشائعه',
			'faq'                 => 'الاسئله الشائعه',
		);
		$bits = array();
		foreach ( $map as $en => $ar ) {
			if ( preg_match( '/\b' . preg_quote( $en, '/' ) . '\b/', $q ) ) {
				$bits[] = $ar;
			}
		}
		return $bits ? implode( ' ', array_unique( $bits ) ) : $query;
	}

	/**
	 * Search indexed store pages and articles.
	 *
	 * @return array|WP_Error { ids, total }
	 */
	public static function search_pages( $query, $limit = 5 ) {
		if ( ! self::pages_ready() ) {
			$built = self::reindex_pages();
			if ( is_wp_error( $built ) ) {
				return $built;
			}
		}
		$body = array(
			'query'       => self::normalize( self::pages_query( $query ) ),
			'hitsPerPage' => max( 1, min( 8, (int) $limit ) ),
		);
		$data = self::request( 'POST', self::pages_index_name(), '/query', $body, true );
		// New indexes can lag on the DSN host right after the first write.
		if ( is_wp_error( $data ) && false !== strpos( $data->get_error_message(), 'does not exist' ) ) {
			$data = self::request( 'POST', self::pages_index_name(), '/query', $body, false );
		}
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$ids = array();
		foreach ( isset( $data['hits'] ) ? $data['hits'] : array() as $hit ) {
			$ids[] = (int) $hit['objectID'];
		}
		return array(
			'ids'   => $ids,
			'total' => isset( $data['nbHits'] ) ? (int) $data['nbHits'] : count( $ids ),
		);
	}
}
