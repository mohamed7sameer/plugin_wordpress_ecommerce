<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * OTP sign-up and OTP password reset for the next app version.
 *
 * The older routes stay as they are: POST /auth/register still returns a token
 * immediately, and POST /auth/forgot-password still e-mails a reset link.
 * These routes do not create the account, and do not return a token, until the
 * 6-digit code is accepted.
 */
class BookApp_API_Auth_OTP {

	const CODE_TTL      = 600;
	const MAX_ATTEMPTS  = 5;
	const NAME_MAX      = 30;
	const RESET_META    = '_bookapp_reset_otp';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		$pub = '__return_true';
		register_rest_route( BOOKAPP_API_NS, '/auth/register-otp', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'register_start' ), 'permission_callback' => $pub ) );
		register_rest_route( BOOKAPP_API_NS, '/auth/register-otp/resend', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'register_resend' ), 'permission_callback' => $pub ) );
		register_rest_route( BOOKAPP_API_NS, '/auth/register-otp/verify', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'register_verify' ), 'permission_callback' => $pub ) );
		register_rest_route( BOOKAPP_API_NS, '/auth/forgot-password-otp', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'forgot' ), 'permission_callback' => $pub ) );
		register_rest_route( BOOKAPP_API_NS, '/auth/reset-password-otp', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'reset' ), 'permission_callback' => $pub ) );
	}

	/** New passwords: 6+ chars, a letter, a number, and a symbol. Login still accepts older passwords. */
	public static function password_ok( $password ) {
		$password = (string) $password;
		if ( strlen( $password ) < 6 ) {
			return false;
		}
		if ( ! preg_match( '/\p{L}/u', $password ) || ! preg_match( '/\d/', $password ) ) {
			return false;
		}
		return (bool) preg_match( '/[^\p{L}\p{N}\s]/u', $password );
	}

	public static function name_ok( $name ) {
		return mb_strlen( (string) $name ) <= self::NAME_MAX;
	}

	public static function weak_password() {
		return BookApp_API_Helpers::error( 'bookapp_weak_password', 'Password must be at least 6 characters and include a letter, a number, and a symbol.', 400 );
	}

	public static function long_name() {
		return BookApp_API_Helpers::error( 'bookapp_name_too_long', 'First name and last name must be 30 characters or fewer.', 400 );
	}

	public static function register_start( WP_REST_Request $request ) {
		$p     = BookApp_API_Helpers::json_params( $request );
		$email = isset( $p['email'] ) ? sanitize_email( $p['email'] ) : '';
		$pass  = isset( $p['password'] ) ? (string) $p['password'] : '';
		$first = isset( $p['first_name'] ) ? sanitize_text_field( $p['first_name'] ) : '';
		$last  = isset( $p['last_name'] ) ? sanitize_text_field( $p['last_name'] ) : '';
		$phone = isset( $p['phone'] ) ? sanitize_text_field( $p['phone'] ) : '';

		if ( ! is_email( $email ) || '' === $pass || '' === $first || '' === $last ) {
			return BookApp_API_Helpers::error( 'bookapp_missing_fields', 'Email, password, first name and last name are required.', 400 );
		}
		if ( ! self::password_ok( $pass ) ) {
			return self::weak_password();
		}
		if ( ! self::name_ok( $first ) || ! self::name_ok( $last ) ) {
			return self::long_name();
		}
		if ( email_exists( $email ) ) {
			return BookApp_API_Helpers::error( 'bookapp_email_exists', 'Email already registered.', 409 );
		}
		if ( ! self::within( 'reg' . self::ip(), 5, HOUR_IN_SECONDS ) ) {
			return BookApp_API_Helpers::error( 'bookapp_too_many', 'Too many codes requested.', 429 );
		}

		$stored = self::store_pending( $email, $pass, $first, $last, $phone );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		return rest_ensure_response(
			array(
				'ok'         => true,
				'expires_in' => self::CODE_TTL,
				'message'    => 'A confirmation code was sent to the e-mail.',
			)
		);
	}

	public static function register_resend( WP_REST_Request $request ) {
		$p     = BookApp_API_Helpers::json_params( $request );
		$email = isset( $p['email'] ) ? sanitize_email( $p['email'] ) : '';
		if ( ! is_email( $email ) ) {
			return BookApp_API_Helpers::error( 'bookapp_missing_fields', 'Email is required.', 400 );
		}
		$pending = get_transient( self::pending_key( $email ) );
		if ( ! is_array( $pending ) ) {
			return BookApp_API_Helpers::error( 'bookapp_otp_expired', 'Start registration again.', 400 );
		}
		if ( ! self::within( 'reg' . self::ip(), 5, HOUR_IN_SECONDS ) ) {
			return BookApp_API_Helpers::error( 'bookapp_too_many', 'Too many codes requested.', 429 );
		}
		$code = self::new_code();
		$pending['hash']     = wp_hash_password( $code );
		$pending['attempts'] = 0;
		$pending['expires']  = time() + self::CODE_TTL;
		set_transient( self::pending_key( $email ), $pending, self::CODE_TTL );
		if ( ! self::mail_code( $email, $code, true ) ) {
			return BookApp_API_Helpers::error( 'bookapp_mail_failed', 'Could not send the confirmation e-mail.', 502 );
		}
		return rest_ensure_response(
			array(
				'ok'         => true,
				'expires_in' => self::CODE_TTL,
				'message'    => 'A confirmation code was sent to the e-mail.',
			)
		);
	}

	public static function register_verify( WP_REST_Request $request ) {
		$p     = BookApp_API_Helpers::json_params( $request );
		$email = isset( $p['email'] ) ? sanitize_email( $p['email'] ) : '';
		$code  = isset( $p['code'] ) ? self::digits( $p['code'] ) : '';
		if ( ! is_email( $email ) || '' === $code ) {
			return BookApp_API_Helpers::error( 'bookapp_missing_fields', 'Email and code are required.', 400 );
		}
		if ( ! self::within( 'regv' . self::ip(), 10 ) ) {
			return BookApp_API_Helpers::error( 'bookapp_too_many', 'Too many attempts.', 429 );
		}

		$pending = get_transient( self::pending_key( $email ) );
		if ( ! is_array( $pending ) || empty( $pending['hash'] ) || empty( $pending['expires'] ) || $pending['expires'] < time() ) {
			return BookApp_API_Helpers::error( 'bookapp_otp_expired', 'The code is wrong or expired.', 400 );
		}
		$pending['attempts'] = isset( $pending['attempts'] ) ? (int) $pending['attempts'] + 1 : 1;
		if ( $pending['attempts'] > self::MAX_ATTEMPTS || ! wp_check_password( $code, $pending['hash'] ) ) {
			if ( $pending['attempts'] >= self::MAX_ATTEMPTS ) {
				delete_transient( self::pending_key( $email ) );
			} else {
				set_transient( self::pending_key( $email ), $pending, max( 1, $pending['expires'] - time() ) );
			}
			return BookApp_API_Helpers::error( 'bookapp_invalid_code', 'The code is wrong or expired.', 400 );
		}
		if ( email_exists( $email ) ) {
			delete_transient( self::pending_key( $email ) );
			return BookApp_API_Helpers::error( 'bookapp_email_exists', 'Email already registered.', 409 );
		}

		$password = self::open( isset( $pending['pass'] ) ? $pending['pass'] : '' );
		if ( '' === $password ) {
			delete_transient( self::pending_key( $email ) );
			return BookApp_API_Helpers::error( 'bookapp_otp_expired', 'Start registration again.', 400 );
		}
		$user_id = wc_create_new_customer(
			$email,
			'',
			$password,
			array(
				'first_name' => $pending['first_name'],
				'last_name'  => $pending['last_name'],
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		if ( ! empty( $pending['phone'] ) ) {
			update_user_meta( $user_id, 'billing_phone', $pending['phone'] );
		}
		delete_transient( self::pending_key( $email ) );

		wp_set_current_user( $user_id );
		$guest = BookApp_API_Guest::current_key( $request, false );
		if ( $guest ) {
			BookApp_API_Guest::merge_into_user( $guest, $user_id );
		}
		$token = BookApp_API_Auth::issue_token( $user_id );
		return rest_ensure_response(
			array(
				'token'      => $token['token'],
				'expires_in' => $token['expires_in'] ?? YEAR_IN_SECONDS,
				'user'       => BookApp_API_Auth::user_payload( get_user_by( 'id', $user_id ) ),
			)
		);
	}

	public static function forgot( WP_REST_Request $request ) {
		$p     = BookApp_API_Helpers::json_params( $request );
		$login = isset( $p['email'] ) ? sanitize_text_field( $p['email'] ) : '';
		$reply = array(
			'ok'      => true,
			'message' => 'If the account exists, a code was sent.',
		);
		if ( '' === $login ) {
			return BookApp_API_Helpers::error( 'bookapp_missing_fields', 'Email is required.', 400 );
		}
		if ( ! self::within( 'fp' . self::ip(), 5, HOUR_IN_SECONDS ) ) {
			return rest_ensure_response( $reply );
		}
		$user = is_email( $login ) ? get_user_by( 'email', $login ) : get_user_by( 'login', $login );
		if ( $user && self::is_customer( $user ) && self::within( 'fpu' . $user->ID, 3, HOUR_IN_SECONDS ) ) {
			$code = self::new_code();
			update_user_meta(
				$user->ID,
				self::RESET_META,
				array(
					'hash'     => wp_hash_password( $code ),
					'expires'  => time() + self::CODE_TTL,
					'attempts' => 0,
				)
			);
			self::mail_code( $user->user_email, $code, false );
		}
		return rest_ensure_response( $reply );
	}

	public static function reset( WP_REST_Request $request ) {
		$p        = BookApp_API_Helpers::json_params( $request );
		$login    = isset( $p['email'] ) ? sanitize_text_field( $p['email'] ) : '';
		$code     = isset( $p['code'] ) ? self::digits( $p['code'] ) : '';
		$password = isset( $p['password'] ) ? (string) $p['password'] : '';
		if ( '' === $login || '' === $code || '' === $password ) {
			return BookApp_API_Helpers::error( 'bookapp_missing_fields', 'Email, code and password are required.', 400 );
		}
		if ( ! self::password_ok( $password ) ) {
			return self::weak_password();
		}
		if ( ! self::within( 'rst' . self::ip(), 10 ) ) {
			return BookApp_API_Helpers::error( 'bookapp_too_many', 'Too many attempts.', 429 );
		}

		$user  = is_email( $login ) ? get_user_by( 'email', $login ) : get_user_by( 'login', $login );
		$saved = ( $user && self::is_customer( $user ) ) ? get_user_meta( $user->ID, self::RESET_META, true ) : null;
		$ok    = false;
		if ( is_array( $saved ) && ! empty( $saved['hash'] ) && ! empty( $saved['expires'] ) && $saved['expires'] >= time() && (int) $saved['attempts'] < self::MAX_ATTEMPTS ) {
			$saved['attempts'] = (int) $saved['attempts'] + 1;
			update_user_meta( $user->ID, self::RESET_META, $saved );
			$ok = wp_check_password( $code, $saved['hash'] );
		}
		if ( ! $ok ) {
			return BookApp_API_Helpers::error( 'bookapp_invalid_code', 'The code is wrong or expired.', 400 );
		}

		delete_user_meta( $user->ID, self::RESET_META );
		reset_password( $user, $password );
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/** @return true|WP_Error */
	private static function store_pending( $email, $password, $first, $last, $phone ) {
		$code = self::new_code();
		set_transient(
			self::pending_key( $email ),
			array(
				'hash'       => wp_hash_password( $code ),
				'expires'    => time() + self::CODE_TTL,
				'attempts'   => 0,
				'pass'       => self::seal( $password ),
				'first_name' => $first,
				'last_name'  => $last,
				'phone'      => $phone,
			),
			self::CODE_TTL
		);
		if ( ! self::mail_code( $email, $code, true ) ) {
			delete_transient( self::pending_key( $email ) );
			return BookApp_API_Helpers::error( 'bookapp_mail_failed', 'Could not send the confirmation e-mail.', 502 );
		}
		return true;
	}

	private static function mail_code( $email, $code, $signup ) {
		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = $signup ? $site . ' - كود تأكيد الإيميل' : $site . ' - كود إعادة تعيين كلمة المرور';
		$minutes = (int) ( self::CODE_TTL / 60 );
		$title   = $signup ? 'تأكيد الإيميل' : 'إعادة تعيين كلمة المرور';
		$intro   = $signup ? 'استخدم الكود ده في التطبيق عشان تكمل إنشاء حسابك.' : 'استخدم الكود ده في التطبيق عشان تعمل كلمة مرور جديدة.';
		$ignore  = $signup ? 'لو ما طلبتش تعمل حساب، تجاهل الرسالة.' : 'لو ما طلبتش تغيير كلمة المرور، تجاهل الرسالة وكلمة المرور هتفضل زي ما هي.';
		$english = $signup ? 'Use this code to finish creating your account.' : 'Use this code to set a new password.';

		$text = "{$title}\n\n{$intro}\n\n{$code}\n\nالكود صالح لمدة {$minutes} دقائق. ما تشاركوش مع أي حد.\n{$ignore}\n\n{$english} It expires in {$minutes} minutes.\n\n{$site}";
		$html = self::mail_html( $site, $title, $intro, $code, $minutes, $ignore, $english );

		$alt = static function ( $mailer ) use ( $text ) {
			$mailer->AltBody = $text;
		};
		add_action( 'phpmailer_init', $alt );
		$sent = wp_mail( $email, $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
		remove_action( 'phpmailer_init', $alt );
		return (bool) $sent;
	}

	/** The code is plain selectable text (no image, no spaces between digits) so it copies cleanly. */
	private static function mail_html( $site, $title, $intro, $code, $minutes, $ignore, $english ) {
		$icon = get_site_icon_url( 128 );
		$logo = $icon ? '<img src="' . esc_url( $icon ) . '" width="56" height="56" alt="" style="display:block;margin:0 auto 10px;border-radius:12px;">' : '';
		$font = "font-family:Tahoma,Arial,sans-serif;";

		return '<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $title ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#f4f5f7;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f7;"><tr><td align="center" style="padding:24px 12px;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" dir="rtl" style="max-width:440px;background:#ffffff;border-radius:14px;' . $font . 'color:#1f2430;text-align:center;">'
			. '<tr><td style="padding:28px 24px 8px;">' . $logo . '<div style="font-size:14px;line-height:1.6;color:#6b7280;">' . esc_html( $site ) . '</div></td></tr>'
			. '<tr><td style="padding:8px 24px 0;"><div style="font-size:20px;font-weight:bold;line-height:1.5;">' . esc_html( $title ) . '</div>'
			. '<div style="font-size:15px;line-height:1.8;color:#4b5563;padding-top:8px;">' . esc_html( $intro ) . '</div></td></tr>'
			. '<tr><td style="padding:18px 24px;"><div dir="ltr" style="background:#eef2ff;border:1px dashed #4f46e5;border-radius:10px;padding:16px 8px;font-family:Consolas,Menlo,Courier,monospace;font-size:34px;font-weight:bold;letter-spacing:6px;color:#1f2430;-webkit-user-select:all;user-select:all;">' . esc_html( $code ) . '</div></td></tr>'
			. '<tr><td style="padding:0 24px;font-size:13px;line-height:1.8;color:#4b5563;">الكود صالح لمدة ' . (int) $minutes . ' دقائق. ما تشاركوش مع أي حد.<br>' . esc_html( $ignore ) . '</td></tr>'
			. '<tr><td dir="ltr" style="padding:18px 24px 28px;font-size:12px;line-height:1.7;color:#9ca3af;">' . esc_html( $english ) . '<br>It expires in ' . (int) $minutes . ' minutes. Do not share it.</td></tr>'
			. '</table></td></tr></table></body></html>';
	}

	private static function seal( $plain ) {
		$key = hash( 'sha256', wp_salt( 'auth' ), true );
		$iv  = random_bytes( 16 );
		$raw = openssl_encrypt( (string) $plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
		return base64_encode( $iv . $raw );
	}

	private static function open( $sealed ) {
		$bin = base64_decode( (string) $sealed, true );
		if ( ! is_string( $bin ) || strlen( $bin ) < 17 ) {
			return '';
		}
		$key  = hash( 'sha256', wp_salt( 'auth' ), true );
		$plain = openssl_decrypt( substr( $bin, 16 ), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, substr( $bin, 0, 16 ) );
		return is_string( $plain ) ? $plain : '';
	}

	private static function pending_key( $email ) {
		return 'bookapp_reg_otp_' . md5( strtolower( $email ) );
	}

	private static function new_code() {
		return (string) wp_rand( 100000, 999999 );
	}

	private static function digits( $value ) {
		$value = strtr( (string) $value, array( '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9' ) );
		return preg_replace( '/\D/', '', $value );
	}

	private static function is_customer( WP_User $user ) {
		return ! user_can( $user, 'edit_posts' ) && ! user_can( $user, 'manage_woocommerce' ) && ! user_can( $user, 'manage_options' );
	}

	private static function ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	private static function within( $bucket, $limit, $ttl = 600 ) {
		$key   = 'bookapp_otp_' . md5( $bucket ) . '_' . (int) floor( time() / $ttl );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, $ttl );
		return true;
	}
}
