<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stops a hard rewrite flush from saving an empty .htaccess block.
 *
 * Elementor hides permalink_structure while it builds a preview URL. A flush
 * in that window makes WordPress write the WordPress markers with no rules.
 */
class BookApp_API_Rewrite_Guard {

	public static function init() {
		add_filter( 'flush_rewrite_rules_hard', array( __CLASS__, 'skip_masked_hard_flush' ) );
		add_filter( 'mod_rewrite_rules', array( __CLASS__, 'keep_stored_rules' ), 99 );
	}

	/**
	 * Permalink structure saved in the database, ignoring pre_option filters.
	 *
	 * @return string
	 */
	private static function stored_structure() {
		$options = wp_load_alloptions();
		if ( ! isset( $options['permalink_structure'] ) ) {
			return '';
		}
		return (string) $options['permalink_structure'];
	}

	/**
	 * @param bool $hard Whether WordPress wants to rewrite .htaccess.
	 * @return bool
	 */
	public static function skip_masked_hard_flush( $hard ) {
		if ( ! $hard ) {
			return $hard;
		}
		$stored = self::stored_structure();
		if ( '' !== $stored && (string) get_option( 'permalink_structure' ) !== $stored ) {
			return false;
		}
		return $hard;
	}

	/**
	 * @param string $rules mod_rewrite rules about to be written.
	 * @return string
	 */
	public static function keep_stored_rules( $rules ) {
		static $busy = false;

		if ( $busy ) {
			return $rules;
		}

		$stored = self::stored_structure();
		if ( '' === $stored || ( is_string( $rules ) && false !== strpos( $rules, 'RewriteRule' ) ) ) {
			return $rules;
		}

		global $wp_rewrite;
		if ( ! $wp_rewrite instanceof WP_Rewrite ) {
			return $rules;
		}

		$busy = true;
		$wp_rewrite->permalink_structure = $stored;
		$rules = $wp_rewrite->mod_rewrite_rules();
		$busy = false;

		return $rules;
	}
}
