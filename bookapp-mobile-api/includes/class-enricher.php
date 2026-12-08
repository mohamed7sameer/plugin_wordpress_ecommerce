<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One-time (and on new products) AI enrichment of the catalogue: a handful of
 * short tags per book (subject, genre, audience, Arabic + English) stored as
 * product meta and sent to Algolia. Search then finds books by topic ("time
 * management", "تطوير الذات") without an AI call per customer search.
 */
class BookApp_API_Enricher {

	const META   = '_bookapp_tags';
	const META_AT = '_bookapp_tags_at';
	const STATE  = 'bookapp_enrich_state';
	const BATCH  = 'bookapp_enrich_batch';
	const ONE    = 'bookapp_enrich_one';
	const GROUP  = 'bookapp-enrich';
	const SIZE   = 12;

	public static function init() {
		add_action( self::BATCH, array( __CLASS__, 'run_batch' ), 10, 2 );
		add_action( self::ONE, array( __CLASS__, 'enrich_one' ), 10, 1 );
		add_action( 'woocommerce_new_product', array( __CLASS__, 'queue_new' ) );
	}

	public static function state() {
		$state = get_option( self::STATE, array() );
		return is_array( $state ) ? $state : array();
	}

	private static function set_state( array $changes ) {
		update_option( self::STATE, array_merge( self::state(), $changes ), false );
	}

	/** Products with tags / published products, for the admin status line. */
	public static function counts() {
		global $wpdb;
		return array(
			'done'  => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type = 'product' AND p.post_status = 'publish'", self::META_AT ) ), // phpcs:ignore WordPress.DB
			'total' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish'" ), // phpcs:ignore WordPress.DB
		);
	}

	/** @param bool $redo True re-tags books that already have tags. */
	public static function start( $redo = false ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return new WP_Error( 'bookapp_no_scheduler', 'Action Scheduler غير متاح.' );
		}
		if ( '' === BookApp_API_AI_Settings::provider()['key'] ) {
			return new WP_Error( 'bookapp_no_key', 'مفتاح موديل الشات مش متظبط.' );
		}
		as_unschedule_all_actions( self::BATCH, null, self::GROUP );
		$run = time();
		self::set_state(
			array(
				'running' => $run,
				'redo'    => $redo ? 1 : 0,
				'done'    => 0,
				'tokens'  => 0,
				'error'   => '',
			)
		);
		as_enqueue_async_action( self::BATCH, array( 0, $run ), self::GROUP );
		return true;
	}

	public static function stop() {
		as_unschedule_all_actions( self::BATCH, null, self::GROUP );
		self::set_state( array( 'running' => 0 ) );
	}

	public static function run_batch( $after_id, $run ) {
		global $wpdb;

		$state = self::state();
		if ( empty( $state['running'] ) || (int) $state['running'] !== (int) $run ) {
			return;
		}

		$skip = empty( $state['redo'] ) ? $wpdb->prepare( "AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s )", self::META_AT ) : ''; // phpcs:ignore WordPress.DB
		$ids  = array_map(
			'intval',
			$wpdb->get_col( // phpcs:ignore WordPress.DB
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'product' AND p.post_status = 'publish' AND p.ID > %d {$skip} ORDER BY p.ID ASC LIMIT %d", // phpcs:ignore WordPress.DB
					(int) $after_id,
					self::SIZE
				)
			)
		);

		if ( ! $ids ) {
			self::set_state( array( 'running' => 0, 'finished' => time() ) );
			return;
		}

		_prime_post_caches( $ids, true, true );
		$result = self::enrich( $ids );
		if ( is_wp_error( $result ) ) {
			self::set_state( array( 'running' => 0, 'error' => $result->get_error_message() ) );
			return;
		}
		self::set_state(
			array(
				'done'   => (int) $state['done'] + $result['saved'],
				'tokens' => (int) $state['tokens'] + $result['tokens'],
			)
		);
		as_enqueue_async_action( self::BATCH, array( max( $ids ), (int) $run ), self::GROUP );
	}

	public static function queue_new( $product_id ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::ONE, array( (int) $product_id ), self::GROUP );
		}
	}

	public static function enrich_one( $product_id ) {
		self::enrich( array( (int) $product_id ) );
	}

	/** @return array|WP_Error { saved, tokens } */
	private static function enrich( array $ids ) {
		$items = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product || $product->is_type( 'variation' ) ) {
				continue;
			}
			$text    = wp_strip_all_tags( strip_shortcodes( $product->get_short_description() . ' ' . $product->get_description() ) );
			$items[] = array(
				'id'          => $id,
				'title'       => html_entity_decode( $product->get_name(), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'categories'  => self::names( $id, 'product_cat' ),
				'description' => mb_substr( trim( preg_replace( '/\s+/u', ' ', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ), 0, 400 ),
			);
		}
		if ( ! $items ) {
			return array( 'saved' => 0, 'tokens' => 0 );
		}

		$p        = BookApp_API_AI_Settings::provider();
		$response = wp_remote_post(
			$p['url'] . 'chat/completions',
			array(
				'timeout' => 90,
				'headers' => array(
					'Authorization' => 'Bearer ' . $p['key'],
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'model'           => $p['model'],
						'response_format' => array( 'type' => 'json_object' ),
						'messages'        => array(
							array(
								'role'    => 'system',
								'content' => self::prompt(),
							),
							array(
								'role'    => 'user',
								'content' => wp_json_encode( $items, JSON_UNESCAPED_UNICODE ),
							),
						),
					)
				),
			)
		);
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$data = is_wp_error( $response ) ? array() : json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || empty( $data['choices'][0]['message']['content'] ) ) {
			error_log( 'BookApp enrich: HTTP ' . $code ); // phpcs:ignore
			return new WP_Error( 'bookapp_enrich_failed', 'فشل طلب الـ AI (HTTP ' . $code . ').' );
		}

		$content = trim( preg_replace( '/^```(?:json)?|```$/m', '', (string) $data['choices'][0]['message']['content'] ) );
		$parsed  = json_decode( $content, true );
		$rows    = isset( $parsed['items'] ) && is_array( $parsed['items'] ) ? $parsed['items'] : ( is_array( $parsed ) ? $parsed : array() );

		$saved = 0;
		foreach ( $rows as $row ) {
			$id = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
			if ( ! $id || ! in_array( $id, $ids, true ) || empty( $row['tags'] ) || ! is_array( $row['tags'] ) ) {
				continue;
			}
			$tags = array();
			foreach ( $row['tags'] as $tag ) {
				$tag = is_string( $tag ) ? trim( sanitize_text_field( $tag ) ) : '';
				if ( '' !== $tag && mb_strlen( $tag ) <= 40 ) {
					$tags[] = $tag;
				}
			}
			$tags = array_slice( array_values( array_unique( $tags ) ), 0, 15 );
			if ( ! $tags ) {
				continue;
			}
			update_post_meta( $id, self::META, $tags );
			update_post_meta( $id, self::META_AT, time() );
			BookApp_API_Algolia::queue( $id );
			++$saved;
		}
		return array(
			'saved'  => $saved,
			'tokens' => isset( $data['usage']['total_tokens'] ) ? (int) $data['usage']['total_tokens'] : 0,
		);
	}

	private static function names( $product_id, $taxonomy ) {
		$terms = taxonomy_exists( $taxonomy ) ? get_the_terms( $product_id, $taxonomy ) : array();
		return is_array( $terms ) ? wp_list_pluck( $terms, 'name' ) : array();
	}

	private static function prompt() {
		return "You tag products of an Arabic (Egypt) bookstore so customers can find them by topic.\n"
			. "Input: a JSON list of products (id, title, categories, description). Output: ONLY a JSON object {\"items\":[{\"id\":<id>,\"tags\":[...]},...]} with every id.\n"
			. "Tags: 6 to 12 short tags (1-3 words each), mostly Arabic plus 2-3 common English equivalents of the main topics.\n"
			. "Cover: the product type (رواية، شعر، سيرة ذاتية، كتاب مدرسي، مجلة، بوستر فيلم...), the subject/topic, the genre, and the likely reader (مبتدئين، أطفال، مهتمين بالإدارة...).\n"
			. "Base tags on the title, categories and description. Use general knowledge only when you are sure about the book. Never invent plots or facts. If the title says little, give fewer, safer tags.\n"
			. "Do not tag the condition or price (مستعملة، جديدة، نادر) and no filler tags (ثقافة، معرفة، قراءة ممتعة، محبي القراءة).
"
			. 'Do not put the title, author or publisher in the tags.';
	}
}
