<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Account actions for the website chat: login, password change (old password or
 * e-mailed code) and profile read/update.
 *
 * Passwords and codes only travel from the chat form to these routes. They are
 * never sent to the AI model, which can only ask the browser to show a form.
 * Same AI gate as the chat itself.
 */
class BookApp_API_AI_Account {

	const OTP_META = '_bookapp_chat_otp';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		foreach ( array( 'login', 'logout', 'otp', 'password' ) as $route ) {
			register_rest_route(
				BOOKAPP_API_NS,
				'/ai/account/' . $route,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, $route ),
					'permission_callback' => array( 'BookApp_API_AI_REST', 'allowed' ),
				)
			);
		}
	}

	/** Count an attempt in a 10 minute window; false once the limit is passed. */
	private static function within( $bucket, $limit, $ttl = 600 ) {
		$key   = 'bookapp_acc_' . md5( $bucket ) . '_' . (int) floor( time() / $ttl );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, $ttl );
		return true;
	}

	private static function ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/** Customers only: staff must keep using the hidden login page. */
	private static function is_customer( WP_User $user ) {
		return ! user_can( $user, 'edit_posts' ) && ! user_can( $user, 'manage_woocommerce' ) && ! user_can( $user, 'manage_options' );
	}

	/** Log the browser in and return a REST nonce that already matches the new session. */
	private static function start_session( WP_User $user ) {
		$capture = function ( $cookie ) {
			$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
		};
		add_action( 'set_logged_in_cookie', $capture );
		wp_clear_auth_cookie();
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, true );
		remove_action( 'set_logged_in_cookie', $capture );
		wp_set_current_user( $user->ID );
		return wp_create_nonce( 'wp_rest' );
	}

	private static function params( WP_REST_Request $request ) {
		return BookApp_API_Helpers::json_params( $request );
	}

	/** Check the credentials and start the session. @return array|WP_Error { nonce, user, name } */
	public static function attempt( $login, $password ) {
		$login = trim( (string) $login );
		if ( '' === $login || '' === (string) $password ) {
			return BookApp_API_Helpers::error( 'bookapp_login_invalid', 'Wrong e-mail or password.', 401 );
		}
		if ( ! self::within( 'ip' . self::ip(), 10 ) || ! self::within( 'login' . strtolower( $login ), 5 ) ) {
			return BookApp_API_Helpers::error( 'bookapp_too_many', 'Too many attempts.', 429 );
		}
		$user = wp_authenticate( $login, (string) $password );
		if ( is_wp_error( $user ) || ! self::is_customer( $user ) ) {
			return BookApp_API_Helpers::error( 'bookapp_login_invalid', 'Wrong e-mail or password.', 401 );
		}
		$nonce = self::start_session( $user );
		do_action( 'wp_login', $user->user_login, $user );
		return array(
			'nonce' => $nonce,
			'user'  => $user->ID,
			'name'  => $user->display_name,
		);
	}

	public static function login( WP_REST_Request $request ) {
		$p      = self::params( $request );
		$result = self::attempt(
			isset( $p['login'] ) && is_string( $p['login'] ) ? $p['login'] : '',
			isset( $p['password'] ) && is_string( $p['password'] ) ? $p['password'] : ''
		);
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/** End the browser session (cookies). Returns a fresh guest nonce. */
	public static function logout() {
		wp_logout();
		wp_set_current_user( 0 );
		return rest_ensure_response( array( 'ok' => true, 'nonce' => wp_create_nonce( 'wp_rest' ) ) );
	}

	/** E-mail a 6-digit code to the logged-in customer. */
	public static function otp() {
		$user = wp_get_current_user();
		if ( ! $user->exists() ) {
			return BookApp_API_Helpers::error( 'bookapp_login_required', 'Log in first.', 401 );
		}
		if ( ! self::within( 'otp' . $user->ID, 3, HOUR_IN_SECONDS ) ) {
			return BookApp_API_Helpers::error( 'bookapp_too_many', 'Too many codes requested.', 429 );
		}
		$code = (string) wp_rand( 100000, 999999 );
		update_user_meta(
			$user->ID,
			self::OTP_META,
			array(
				'hash'     => wp_hash_password( $code ),
				'expires'  => time() + 10 * MINUTE_IN_SECONDS,
				'attempts' => 0,
			)
		);
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		wp_mail(
			$user->user_email,
			$site . ' - كود تغيير كلمة المرور',
			"كود التأكيد: {$code}\nصالح لمدة 10 دقائق. لو ما طلبتش تغيير كلمة المرور تجاهل الرسالة.\n\nYour password change code: {$code} (valid 10 minutes)."
		);
		return rest_ensure_response( array( 'sent' => true ) );
	}

	/** Change the password with the old password or an e-mailed code. */
	public static function password( WP_REST_Request $request ) {
		$user = wp_get_current_user();
		if ( ! $user->exists() ) {
			return BookApp_API_Helpers::error( 'bookapp_login_required', 'Log in first.', 401 );
		}
		$p   = self::params( $request );
		$new = isset( $p['new_password'] ) && is_string( $p['new_password'] ) ? $p['new_password'] : '';
		if ( strlen( $new ) < 8 ) {
			return BookApp_API_Helpers::error( 'bookapp_password_short', 'Password must be at least 8 characters.', 400 );
		}
		if ( ! self::within( 'pw' . $user->ID, 8 ) ) {
			return BookApp_API_Helpers::error( 'bookapp_too_many', 'Too many attempts.', 429 );
		}

		$old = isset( $p['old_password'] ) && is_string( $p['old_password'] ) ? $p['old_password'] : '';
		$otp = isset( $p['otp'] ) ? preg_replace( '/\D/', '', (string) $p['otp'] ) : '';
		$ok  = false;
		if ( '' !== $old ) {
			$ok = wp_check_password( $old, $user->user_pass, $user->ID );
		} elseif ( '' !== $otp ) {
			$saved = get_user_meta( $user->ID, self::OTP_META, true );
			if ( is_array( $saved ) && $saved['expires'] > time() && $saved['attempts'] < 5 ) {
				$saved['attempts']++;
				update_user_meta( $user->ID, self::OTP_META, $saved );
				$ok = wp_check_password( $otp, $saved['hash'] );
			}
		}
		if ( ! $ok ) {
			return BookApp_API_Helpers::error( 'bookapp_proof_invalid', 'Old password or code is wrong.', 403 );
		}

		delete_user_meta( $user->ID, self::OTP_META );
		wp_update_user(
			array(
				'ID'        => $user->ID,
				'user_pass' => $new,
			)
		);
		$nonce = self::start_session( get_userdata( $user->ID ) );
		return rest_ensure_response( array( 'nonce' => $nonce ) );
	}

	/** Fields the chat may read and change. E-mail and password are not among them. */
	const FIELDS = array(
		'first_name' => 'first_name',
		'last_name'  => 'last_name',
		'phone'      => 'billing_phone',
		'address_1'  => 'billing_address_1',
		'city'       => 'billing_city',
		'state'      => 'billing_state',
		'postcode'   => 'billing_postcode',
		'country'    => 'billing_country',
	);

	public static function profile() {
		$user = wp_get_current_user();
		if ( ! $user->exists() ) {
			return array( 'error' => 'login_required' );
		}
		$out = array( 'email' => $user->user_email );
		foreach ( self::FIELDS as $key => $meta ) {
			$out[ $key ] = (string) get_user_meta( $user->ID, $meta, true );
		}
		return $out;
	}

	public static function update_profile( array $args ) {
		$user = wp_get_current_user();
		if ( ! $user->exists() ) {
			return array( 'error' => 'login_required' );
		}
		$changed = array();
		foreach ( self::FIELDS as $key => $meta ) {
			if ( isset( $args[ $key ] ) && is_string( $args[ $key ] ) ) {
				$value = sanitize_text_field( mb_substr( $args[ $key ], 0, 200 ) );
				update_user_meta( $user->ID, $meta, $value );
				if ( 'first_name' === $key || 'last_name' === $key ) {
					update_user_meta( $user->ID, 'billing_' . $key, $value );
				}
				$changed[] = $key;
			}
		}
		return $changed ? array( 'status' => 'updated', 'fields' => $changed ) : array( 'error' => 'nothing_to_update' );
	}
}
