<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Book details from Google Books for the chat, when the store has none.
 * Looked up once per book and stored as product meta (found or not), so a
 * second customer asking for the same details costs no request. The product
 * description is never overwritten.
 */
class BookApp_API_Book_Info {

	const META     = '_bookapp_ext_info';
	const RETRY    = 30 * DAY_IN_SECONDS; // A book Google does not know is asked again after this long.
	const ENDPOINT = 'https://www.googleapis.com/books/v1/volumes';

	/**
	 * @return array|null Stored or freshly fetched details, or null when none exist or the lookup failed.
	 */
	public static function get( WC_Product $product ) {
		$id     = $product->get_id();
		$stored = get_post_meta( $id, self::META, true );
		if ( is_array( $stored ) && isset( $stored['fetched_at'] ) ) {
			if ( empty( $stored['none'] ) ) {
				return $stored;
			}
			if ( time() - (int) $stored['fetched_at'] < self::RETRY ) {
				return null;
			}
		}

		$found = self::fetch( $product );
		if ( is_wp_error( $found ) ) {
			return null; // Quota or network problem: not stored, so the next ask retries.
		}
		$record = $found ? $found : array( 'none' => 1 );
		$record['fetched_at'] = time();
		update_post_meta( $id, self::META, $record );
		return $found ? $record : null;
	}

	/** @return array|null|WP_Error Details, null when no matching book, WP_Error on request failure. */
	private static function fetch( WC_Product $product ) {
		$key = BookApp_API_AI_Settings::get()['google_books_key'];
		if ( '' === $key ) {
			return new WP_Error( 'bookapp_no_google_key', 'Google Books key is not set.' );
		}

		$parts  = preg_split( '/\s+[–—-]\s+/u', html_entity_decode( $product->get_name(), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$title  = trim( (string) $parts[0] );
		$terms  = get_the_terms( $product->get_id(), 'pa_writer' );
		$author = is_array( $terms ) && $terms ? $terms[0]->name : ( isset( $parts[1] ) ? $parts[1] : '' );
		if ( '' === $title ) {
			return null;
		}

		$response = wp_remote_get(
			add_query_arg(
				array(
					'q'          => trim( $title . ' ' . $author ),
					'maxResults' => 5,
					'key'        => $key,
				),
				self::ENDPOINT
			),
			array( 'timeout' => 10 )
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'bookapp_google_books_failed', 'Google Books request failed.' );
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		$best  = null;
		$score = 0;
		foreach ( isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array() as $item ) {
			$info = isset( $item['volumeInfo'] ) && is_array( $item['volumeInfo'] ) ? $item['volumeInfo'] : array();
			$s    = self::match_score( $title, $author, $info );
			if ( $s > $score ) {
				$score = $s;
				$best  = $info;
			}
		}
		if ( ! $best || $score < 70 ) {
			return null;
		}

		$description = isset( $best['description'] ) ? trim( wp_strip_all_tags( (string) $best['description'] ) ) : '';
		$record      = array(
			'source'      => 'Google Books',
			'title'       => isset( $best['title'] ) ? sanitize_text_field( $best['title'] ) : '',
			'authors'     => isset( $best['authors'] ) ? array_map( 'sanitize_text_field', array_slice( (array) $best['authors'], 0, 4 ) ) : array(),
			'publisher'   => isset( $best['publisher'] ) ? sanitize_text_field( $best['publisher'] ) : '',
			'published'   => isset( $best['publishedDate'] ) ? sanitize_text_field( $best['publishedDate'] ) : '',
			'pages'       => isset( $best['pageCount'] ) ? absint( $best['pageCount'] ) : 0,
			'categories'  => isset( $best['categories'] ) ? array_map( 'sanitize_text_field', array_slice( (array) $best['categories'], 0, 4 ) ) : array(),
			'description' => mb_substr( $description, 0, 1200 ),
		);
		// A match without any useful field is as good as no match.
		if ( '' === $record['description'] && ! $record['pages'] && '' === $record['published'] && ! $record['categories'] ) {
			return null;
		}
		return $record;
	}

	/** 0-100: how likely the Google volume is this very book (title and author). */
	private static function match_score( $title, $author, array $info ) {
		$wanted = self::fold( $title );
		$found  = self::fold( isset( $info['title'] ) ? $info['title'] : '' );
		if ( '' === $wanted || '' === $found ) {
			return 0;
		}
		similar_text( $wanted, $found, $percent );
		if ( false !== mb_strpos( $found, $wanted ) || false !== mb_strpos( $wanted, $found ) ) {
			$percent = max( $percent, 85 );
		}

		$author = self::fold( $author );
		if ( '' !== $author && ! empty( $info['authors'] ) ) {
			$overlap = false;
			foreach ( preg_split( '/\s+/u', $author ) as $word ) {
				if ( mb_strlen( $word ) > 2 && false !== mb_strpos( self::fold( implode( ' ', (array) $info['authors'] ) ), $word ) ) {
					$overlap = true;
					break;
				}
			}
			if ( ! $overlap ) {
				return 0; // Same title, different author: another book.
			}
		}
		return (int) $percent;
	}

	private static function fold( $text ) {
		$text = BookApp_API_Algolia::normalize( $text );
		$text = preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower( $text ) );
		return trim( preg_replace( '/\s+/u', ' ', (string) $text ) );
	}
}
