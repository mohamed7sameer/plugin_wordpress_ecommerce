<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The website chat, only for users who pass the AI gate: a floating button on
 * every page and a full-screen page at /ai-chat/ (/en/ai-chat/ in English).
 */
class BookApp_API_Chat_Widget {

	const SLUG = 'ai-chat';

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		// Matched by path, so no rewrite rules need flushing.
		add_action( 'init', array( __CLASS__, 'maybe_render_page' ), 99 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_buy_now' ), 1 );
	}

	/** "Buy now" from a chat card: add the book and land straight on checkout, never the cart. */
	public static function maybe_buy_now() {
		if ( empty( $_GET['bookapp_buy'] ) || ! function_exists( 'WC' ) || ! WC()->cart ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$product = wc_get_product( absint( $_GET['bookapp_buy'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $product && $product->is_type( 'simple' ) && $product->is_purchasable() ) {
			// Buy now ignores whatever was already in the cart.
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $product->get_id() );
			wc_clear_notices();
			wp_safe_redirect( wc_get_checkout_url() );
		} else {
			wp_safe_redirect( $product ? $product->get_permalink() : home_url( '/' ) );
		}
		exit;
	}

	private static function allowed() {
		return BookApp_API_AI_Settings::user_has_access() && BookApp_API_AI_Chat::is_ready();
	}

	private static function config() {
		return array(
			'chat'     => esc_url_raw( rest_url( BOOKAPP_API_NS . '/ai/chat' ) ),
			'store'    => esc_url_raw( rest_url( 'wc/store/v1' ) ),
			'cart'     => wc_get_cart_url(),
			'checkout' => wc_get_checkout_url(),
			'wishlist' => esc_url_raw( rest_url( BOOKAPP_API_NS . '/wishlist' ) ),
			'nonce'    => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'user'     => get_current_user_id(),
			'page'     => home_url( '/' . self::SLUG . '/' ),
			'home'     => home_url( '/' ),
			'logo'     => BOOKAPP_API_URL . 'assets/ai-logo.png?ver=' . BOOKAPP_API_VERSION,
		);
	}

	public static function enqueue() {
		if ( ! self::allowed() ) {
			return;
		}
		// Never let a page that carries the widget and a user nonce be shared.
		if ( is_user_logged_in() || BookApp_API_AI_Settings::has_link_flag() ) {
			do_action( 'litespeed_control_set_private', 'bookapp chat' );
		}
		wp_enqueue_style( 'bookapp-chat-fa', 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/solid.min.css', array(), '6.5.2' );
		wp_enqueue_style( 'bookapp-chat', BOOKAPP_API_URL . 'assets/chat.css', array(), filemtime( BOOKAPP_API_DIR . 'assets/chat.css' ) );
		wp_enqueue_script( 'bookapp-chat', BOOKAPP_API_URL . 'assets/chat.js', array(), filemtime( BOOKAPP_API_DIR . 'assets/chat.js' ), true );
		wp_localize_script( 'bookapp-chat', 'BookAppChat', self::config() );
	}

	/** Standalone page without the theme. Anyone outside the gate gets the normal 404. */
	public static function maybe_render_page() {
		$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '', PHP_URL_PATH );
		$base = trim( (string) wp_parse_url( get_option( 'home' ), PHP_URL_PATH ), '/' );
		$path = trim( substr( trim( $path, '/' ), strlen( $base ) ), '/' );
		if ( ! preg_match( '#^(?:(ar|en)/)?' . self::SLUG . '$#', $path, $m ) || ! self::allowed() ) {
			return;
		}
		$en = isset( $m[1] ) && 'en' === $m[1];

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );

		$asset = BOOKAPP_API_URL . 'assets/chat.';
		$ver   = '?ver=' . BOOKAPP_API_VERSION;
		?>
<!DOCTYPE html>
<html lang="<?php echo $en ? 'en' : 'ar'; ?>" dir="<?php echo $en ? 'ltr' : 'rtl'; ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?php echo esc_html( ( $en ? 'Book assistant' : 'مساعد الكتب' ) . ' – ' . get_bloginfo( 'name' ) ); ?></title>
<link rel="stylesheet" href="<?php echo esc_url( $asset . 'css' . $ver ); ?>">
</head>
<body class="ba-chat-page">
<script>window.BookAppChat = <?php echo wp_json_encode( array( 'full' => true ) + self::config(), JSON_HEX_TAG | JSON_HEX_AMP ); ?>;</script>
<script src="<?php echo esc_url( $asset . 'js' . $ver ); ?>"></script>
</body>
</html>
		<?php
		exit;
	}
}
