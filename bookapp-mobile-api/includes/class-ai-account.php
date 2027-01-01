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

	/** { nonce, user, name, token, expires_in }: nonce for the browser cookie session, token (JWT) for the app. */
	private static function login_payload( WP_User $user, $nonce ) {
		$jwt = BookApp_API_Auth::issue_token( $user->ID );
		return array(
			'nonce'      => $nonce,
			'user'       => $user->ID,
			'name'       => $user->display_name,
			'token'      => isset( $jwt['token'] ) ? $jwt['token'] : '',
			'expires_in' => YEAR_IN_SECONDS,
		);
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
		return self::login_payload( $user, $nonce );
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
		$sent = self::send_otp( $user );
		return is_wp_error( $sent ) ? $sent : rest_ensure_response( array( 'sent' => true ) );
	}

	/** @return true|WP_Error */
	public static function send_otp( WP_User $user, $login = false ) {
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
			$site . ( $login ? ' - كود تسجيل الدخول' : ' - كود تغيير كلمة المرور' ),
			$login
				? "كود الدخول: {$code}\nصالح لمدة 10 دقائق. لو ما طلبتش الدخول تجاهل الرسالة.\n\nYour login code: {$code} (valid 10 minutes)."
				: "كود التأكيد: {$code}\nصالح لمدة 10 دقائق. لو ما طلبتش تغيير كلمة المرور تجاهل الرسالة.\n\nYour password change code: {$code} (valid 10 minutes)."
		);
		return true;
	}

	/** Old password or e-mailed code check (the code counts an attempt each time). */
	public static function proof_ok( WP_User $user, $old, $otp ) {
		if ( '' !== $old ) {
			return wp_check_password( $old, $user->user_pass, $user->ID );
		}
		if ( '' !== $otp ) {
			$saved = get_user_meta( $user->ID, self::OTP_META, true );
			if ( is_array( $saved ) && $saved['expires'] > time() && $saved['attempts'] < 5 ) {
				$saved['attempts']++;
				update_user_meta( $user->ID, self::OTP_META, $saved );
				return wp_check_password( $otp, $saved['hash'] );
			}
		}
		return false;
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
		$otp = isset( $p['otp'] ) ? preg_replace( '/\D/', '', self::ascii_digits( $p['otp'] ) ) : '';
		$ok  = self::proof_ok( $user, $old, $otp );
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

	// ---------------------------------------------------------------
	// Conversational login / password flows (no forms). The state lives on the server for 10 minutes.
	// ---------------------------------------------------------------

	const FLOW_TTL = 600;

	private static function flow_key() {
		$uid = get_current_user_id();
		$ua  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
		return 'bookapp_ai_flow_' . ( $uid ? 'u' . $uid : 'g' . md5( self::ip() . $ua ) );
	}

	public static function flow_start( $step, $extra = array() ) {
		set_transient( self::flow_key(), array_merge( array( 'step' => $step ), $extra ), self::FLOW_TTL );
	}

	private static function flow_clear() {
		delete_transient( self::flow_key() );
	}

	private static function out( $text, $redact = false, $extra = array() ) {
		return array_merge(
			array(
				'reply'    => $text,
				'products' => array(),
				'actions'  => array(),
				'links'    => array(),
				'redact'   => $redact,
			),
			$extra
		);
	}

	/** Customer by e-mail or login name, or null. */
	private static function customer_by( $login ) {
		$login = trim( (string) $login );
		if ( '' === $login ) {
			return null;
		}
		$user = is_email( $login ) ? get_user_by( 'email', $login ) : get_user_by( 'login', $login );
		return $user && self::is_customer( $user ) ? $user : null;
	}

	/** E-mail a login code. Looks the same from outside whether the account exists or not. */
	private static function send_login_code( $login ) {
		if ( ! self::within( 'lcsend' . self::ip(), 5, HOUR_IN_SECONDS ) ) {
			return false; // per device, so saying so reveals nothing about any account
		}
		$user = self::customer_by( $login );
		if ( $user ) {
			$sent = self::send_otp( $user, true );
			if ( is_wp_error( $sent ) ) {
				return false; // 3 codes an hour for this account: say so, do not pretend a code was sent
			}
		}
		return true;
	}

	/** Arabic-Indic and Persian digits to ASCII. */
	private static function ascii_digits( $s ) {
		return strtr( (string) $s, array( '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9' ) );
	}

	/** True when the text is just a code (digits, maybe spaces or dashes), as opposed to a normal message. */
	private static function looks_like_code( $s ) {
		return (bool) preg_match( '/^\d{3,10}$/', preg_replace( '/[\s\-]/', '', self::ascii_digits( $s ) ) );
	}

	/** Log in with the e-mailed code. @return array|false */
	private static function login_with_code( $login, $code ) {
		if ( ! self::within( 'lccheck' . self::ip(), 10 ) ) {
			return false;
		}
		$user = self::customer_by( $login );
		$code = preg_replace( '/\D/', '', self::ascii_digits( $code ) );
		if ( ! $user || '' === $code || ! self::proof_ok( $user, '', $code ) ) {
			return false;
		}
		delete_user_meta( $user->ID, self::OTP_META );
		$nonce = self::start_session( $user );
		do_action( 'wp_login', $user->user_login, $user );
		return self::login_payload( $user, $nonce );
	}

	/** E-mail the customer a reset link. Always looks the same from outside. */
	private static function send_reset( $login ) {
		$login = trim( (string) $login );
		if ( '' === $login || ! self::within( 'reset' . self::ip(), 3, HOUR_IN_SECONDS ) || ! self::within( 'resetl' . strtolower( $login ), 2, HOUR_IN_SECONDS ) ) {
			return;
		}
		$user = is_email( $login ) ? get_user_by( 'email', $login ) : get_user_by( 'login', $login );
		if ( ! $user || ! self::is_customer( $user ) ) {
			return;
		}
		$_POST['user_login'] = $user->user_login;
		if ( class_exists( 'WC_Shortcode_My_Account' ) && method_exists( 'WC_Shortcode_My_Account', 'retrieve_password' ) ) {
			WC_Shortcode_My_Account::retrieve_password();
		} else {
			retrieve_password( $user->user_login );
		}
		unset( $_POST['user_login'] );
		if ( function_exists( 'wc_clear_notices' ) ) {
			wc_clear_notices();
		}
	}

	/** E-mail a registration code and remember its hash in the flow state. */
	private static function reg_send_code( $email ) {
		$code = (string) wp_rand( 100000, 999999 );
		self::flow_start( 'reg_code', array( 'email' => $email, 'hash' => wp_hash_password( $code ), 'attempts' => 0 ) );
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		wp_mail(
			$email,
			$site . ' - كود تأكيد الإيميل',
			"كود تأكيد إنشاء الحساب: {$code}\nصالح لمدة 10 دقائق. لو ما طلبتش حساب تجاهل الرسالة.\n\nYour sign-up code: {$code} (valid 10 minutes)."
		);
		return self::out( 'بعتنا كود على ' . $email . '. اكتبه هنا (لو ما وصلش شوف الـ Spam أو قول «ابعتلي كود جديد»).' );
	}

	/** Handle a message that belongs to an account conversation. @return array|null null = not for us. */
	public static function converse( $message ) {
		$msg      = trim( (string) $message );
		$logged   = is_user_logged_in();
		$st       = get_transient( self::flow_key() );
		$step     = is_array( $st ) && ! empty( $st['step'] ) ? $st['step'] : '';
		$user_lbl = '(?:اسم\s*المستخدم|المستخدم|يوزر\s*نيم|يوزرنيم|يوزر|username|user\s*name|user|الايميل|الإيميل|ايميل|إيميل|e-?mail)';
		$pw_lbl   = '(?:password|passwd|pwd|pass|باسورد|الباسورد|بسورد|كلمة\s*(?:ال)?(?:مرور|سر)|كود|الكود|code|otp)(?:\s+(?:جديد|الجديد|القديم|الحالي|الجديدة|الحالية|new|old))?';
		$strip    = function ( $s, $labels ) {
			return trim( preg_replace( '/^(?:' . $labels . ')\s*(?:هو|هي|[:=：])\s*/iu', '', $s ) );
		};

		if ( $step && preg_match( '/^(?:الغ[يى]|إلغاء|الغاء|كنسل|cancel|سيبك|خلاص|مش عاوز)[\s.!،]*$/iu', $msg ) ) {
			self::flow_clear();
			return self::out( 'تمام، لغيت العملية.' );
		}

		// Starting words work with or without a running flow.
		$words = preg_split( '/\s+/u', $msg );
		$short = count( $words ) <= 9;
		if ( $short && ! $logged && preg_match( '/(?:نسيت|مش\s*فاكر|ضاع|ضيّعت|ضيعت|مش\s*معاي?ا?|مش\s*عارف).{0,20}(?:الباسورد|باسورد|كلمة|الرقم\s*السري)|forgot.{0,12}password|reset.{0,12}password/iu', $msg ) ) {
			self::flow_start( 'forgot_user' );
			return self::out( 'مفيش مشكلة. اكتب الإيميل أو اسم المستخدم بتاعك وأنا ببعتلك كود على إيميلك تدخل بيه.' );
		}
		if ( $short && ! $logged && preg_match( '/(?:(?:سجل|سجّل|تسجيل|اعمل|اعملي|أعمل|انشئ|أنشئ|إنشاء|انشاء|فتح|افتح)(?:ني|لي)?\s*(?:لي\s*)?(?:ال)?حساب|(?:معنديش|معنداش|ماعنديش|ماعندیش|معنديش|ملياش|مليش|ما\s*عنديش|مفيش\s*عندي|ليس\s*لدي)\s*(?:أي\s*|اي\s*)?حساب|(?:create|make|open|register)\b.{0,12}\baccount|\bsign\s*-?up\b|\bregister\b)/iu', $msg ) ) {
			self::flow_start( 'reg_email' );
			return self::out( 'تمام، هعملك حساب جديد هنا. اكتب الإيميل بتاعك وهبعتلك كود تأكيد عليه.' );
		}
		if ( ! $step && $short ) {
			if ( ! $logged && preg_match( '/(?<!\p{L})(?:[اأ]?سجّ?ل(?:ني)?|تسجيل|ادخل(?:ني)?|أدخل(?:ني)?)\s*(?:ال)?دخول|\blog\s*-?in\b|\bsign\s*-?in\b/iu', $msg ) ) {
				self::flow_start( 'login_user' );
				return self::out( 'تمام. اكتب اسم المستخدم أو الإيميل بتاعك.' );
			}
			if ( $logged && preg_match( '/(?:غي[ّ]?ر|عد[ّ]?ل|اغير|أغير|تغيير|تعديل)\s*(?:ال)?(?:باسورد|كلمة\s*(?:ال)?(?:مرور|سر))|change.{0,10}password/iu', $msg ) ) {
				self::flow_start( 'pw_proof' );
				return self::out( 'علشان أغيّر كلمة المرور اكتب كلمة المرور الحالية، أو قول «ابعتلي كود» وأبعتلك كود على إيميلك.' );
			}
		}
		if ( ! $step ) {
			return null;
		}

		// A normal sentence inside a one-word step means the customer moved on.
		$one_word = function ( $v ) {
			return '' !== $v && ! preg_match( '/\s/u', $v ) && mb_strlen( $v ) <= 100;
		};

		// «مش فاكرها» while asked for the password names no «باسورد», so the check above misses it.
		if ( ! $logged && ( 'login_user' === $step || 'login_pass' === $step ) && preg_match( '/^(?:مش\s*فاكر|نسيت)(?:ا?ها|ه)?[\s.!،]*$/u', $msg ) ) {
			self::flow_start( 'forgot_user' );
			return self::out( 'مفيش مشكلة. اكتب الإيميل أو اسم المستخدم بتاعك وأنا ببعتلك كود على إيميلك تدخل بيه.' );
		}

		switch ( $step ) {
			case 'login_user':
				$v = $strip( $msg, $user_lbl );
				if ( ! $one_word( $v ) ) {
					self::flow_clear();
					return null;
				}
				self::flow_start( 'login_pass', array( 'user' => $v ) );
				return self::out( 'تمام، دلوقتي اكتب كلمة المرور.' );

			case 'login_pass':
				if ( $logged || ! $one_word( $strip( $msg, $pw_lbl ) ) ) {
					self::flow_clear();
					return null;
				}
				self::flow_clear(); // the guest key; a successful login switches the key to the user's.
				$done = self::attempt( isset( $st['user'] ) ? $st['user'] : '', $strip( $msg, $pw_lbl ) );
				if ( is_wp_error( $done ) ) {
					if ( 'bookapp_too_many' === $done->get_error_code() ) {
						self::flow_clear();
						return self::out( 'محاولات كتير، استنى شوية وجرّب تاني.', true );
					}
					self::flow_start( 'login_user' );
					return self::out( 'اليوزر أو كلمة المرور غلط. اكتب اسم المستخدم تاني، أو قول «نسيت الباسورد».', true );
				}
				self::flow_clear();
				return self::out( 'أهلًا بيك ' . $done['name'] . '، اتسجّل دخولك ✓', true, array( 'login' => $done ) );

			case 'forgot_user':
				$v = $strip( $msg, $user_lbl );
				if ( ! $one_word( $v ) ) {
					self::flow_clear();
					return null;
				}
				if ( ! self::send_login_code( $v ) ) {
					self::flow_clear();
					return self::out( 'طلبت أكواد كتير. استنى ساعة وجرّب تاني.' );
				}
				self::flow_start( 'login_code', array( 'user' => $v ) );
				return self::out( 'لو في حساب بالبيانات دي، بعتنا لك كود على إيميلك. اكتب الكود هنا وهسجّل دخولك. (ولو عاوز رابط تغيّر منه كلمة المرور قول «ابعتلي رابط»).' );

			case 'login_code':
				if ( $logged ) {
					self::flow_clear();
					return null;
				}
				if ( preg_match( '/رابط|link/iu', $msg ) && count( $words ) <= 4 ) {
					self::send_reset( isset( $st['user'] ) ? $st['user'] : '' );
					self::flow_clear();
					return self::out( 'لو في حساب بالبيانات دي، بعتنا لك رابط على إيميلك تختار منه كلمة مرور جديدة ✓' );
				}
				if ( preg_match( '/كود جديد|ابعت.{0,10}كود|مجاش|وصلش|موصل|ما\s*وصل|مفيش.{0,15}وصل|new code|resend/iu', $msg ) && count( $words ) <= 5 ) {
					if ( ! self::send_login_code( isset( $st['user'] ) ? $st['user'] : '' ) ) {
						return self::out( 'وصلت للحد الأقصى من الأكواد. استنى ساعة وجرّب تاني، أو اكتب الكود اللي وصلك قبل كده.' );
					}
					return self::out( 'بعتنا كود جديد لو الحساب موجود. استخدم أحدث كود وصلك، القديم اتلغى.' );
				}
				if ( ! self::looks_like_code( $strip( $msg, $pw_lbl ) ) ) {
					self::flow_clear(); // an ordinary message: the customer moved on, so it is not a code attempt
					return null;
				}
				self::flow_clear();
				$done = self::login_with_code( isset( $st['user'] ) ? $st['user'] : '', $strip( $msg, $pw_lbl ) );
				if ( ! $done ) {
					self::flow_start( 'login_code', array( 'user' => isset( $st['user'] ) ? $st['user'] : '' ) );
					return self::out( 'الكود غلط أو انتهت صلاحيته. اكتبه تاني، أو قول «ابعتلي كود جديد».', true );
				}
				self::flow_clear();
				return self::out( 'أهلًا بيك ' . $done['name'] . '، اتسجّل دخولك ✓', true, array( 'login' => $done ) );

			case 'reg_email':
				$v = $strip( $msg, $user_lbl );
				if ( $logged || ! $one_word( $v ) ) {
					self::flow_clear();
					return null;
				}
				$email = sanitize_email( $v );
				if ( ! is_email( $email ) ) {
					return self::out( 'الإيميل ده شكله مش صح. اكتبه تاني (مثال: name@example.com).' );
				}
				if ( ! self::within( 'regsend' . self::ip(), 5, HOUR_IN_SECONDS ) ) {
					self::flow_clear();
					return self::out( 'طلبت أكواد كتير. استنى ساعة وجرّب تاني.' );
				}
				if ( email_exists( $email ) ) {
					self::flow_start( 'login_user' );
					return self::out( 'الإيميل ده عليه حساب بالفعل. اكتب كلمة المرور بتاعتك للدخول (أو قول «نسيت الباسورد»).' );
				}
				return self::reg_send_code( $email );

			case 'reg_code':
				if ( $logged ) {
					self::flow_clear();
					return null;
				}
				if ( preg_match( '/كود جديد|ابعت.{0,10}كود|مجاش|وصلش|موصل|ما\s*وصل|مفيش.{0,15}وصل|new code|resend/iu', $msg ) && count( $words ) <= 5 ) {
					if ( ! self::within( 'regsend' . self::ip(), 5, HOUR_IN_SECONDS ) ) {
						return self::out( 'وصلت للحد الأقصى من الأكواد. استنى ساعة وجرّب تاني.' );
					}
					return self::reg_send_code( isset( $st['email'] ) ? $st['email'] : '' );
				}
				if ( ! self::looks_like_code( $strip( $msg, $pw_lbl ) ) ) {
					self::flow_clear();
					return null;
				}
				$code = preg_replace( '/\D/', '', self::ascii_digits( $msg ) );
				$att  = isset( $st['attempts'] ) ? (int) $st['attempts'] + 1 : 1;
				if ( empty( $st['hash'] ) || ! wp_check_password( $code, $st['hash'] ) ) {
					if ( $att >= 5 ) {
						self::flow_clear();
						return self::out( 'الكود غلط أكتر من مرة. قول «سجلني» وابدأ من الأول.', true );
					}
					$st['attempts'] = $att;
					set_transient( self::flow_key(), $st, self::FLOW_TTL );
					return self::out( 'الكود غلط أو انتهت صلاحيته. اكتبه تاني، أو قول «ابعتلي كود جديد».', true );
				}
				self::flow_start( 'reg_pass', array( 'email' => $st['email'] ) );
				return self::out( 'الإيميل اتأكد ✓ اكتب كلمة المرور اللي عاوزها (8 حروف على الأقل).', true );

			case 'reg_pass':
				$pass = $strip( $msg, $pw_lbl );
				if ( $logged || empty( $st['email'] ) || ! $one_word( $pass ) ) {
					self::flow_clear();
					return null;
				}
				if ( strlen( $pass ) < 8 ) {
					return self::out( 'لازم 8 حروف على الأقل. اكتبها تاني.', true );
				}
				if ( email_exists( $st['email'] ) ) {
					self::flow_clear();
					return self::out( 'الإيميل ده اتسجل قبل كده. قول «سجلني دخول» وادخل بيه.', true );
				}
				$uid = wc_create_new_customer( $st['email'], '', $pass );
				self::flow_clear();
				if ( is_wp_error( $uid ) ) {
					return self::out( 'معرفتش أكمل التسجيل دلوقتي. جرّب تاني بعد شوية.', true );
				}
				$user  = get_userdata( $uid );
				$nonce = self::start_session( $user );
				do_action( 'wp_login', $user->user_login, $user );
				return self::out( 'اتعمل حسابك واتسجّل دخولك ✓ أهلًا بيك!', true, array( 'login' => self::login_payload( $user, $nonce ) ) );

			case 'pw_proof':
				if ( ! $logged ) {
					self::flow_clear();
					return null;
				}
				if ( preg_match( '/كود|otp|ابعت|code/iu', $msg ) && count( $words ) <= 4 ) {
					$sent = self::send_otp( wp_get_current_user() );
					if ( is_wp_error( $sent ) ) {
						self::flow_clear();
						return self::out( 'طلبت أكواد كتير، جرّب بعد ساعة.' );
					}
					self::flow_start( 'pw_code' );
					return self::out( 'بعتنا لك كود على إيميلك. اكتبه هنا.' );
				}
				if ( ! $one_word( $strip( $msg, $pw_lbl ) ) ) {
					self::flow_clear();
					return null;
				}
				if ( ! self::proof_ok( wp_get_current_user(), $strip( $msg, $pw_lbl ), '' ) ) {
					return self::out( 'كلمة المرور الحالية غلط. جرّب تاني أو قول «ابعتلي كود».', true );
				}
				self::flow_start( 'pw_new' );
				return self::out( 'تمام. اكتب كلمة المرور الجديدة (8 حروف على الأقل).', true );

			case 'pw_code':
				if ( ! $logged ) {
					self::flow_clear();
					return null;
				}
				if ( ! self::looks_like_code( $strip( $msg, $pw_lbl ) ) ) {
					self::flow_clear();
					return null;
				}
				if ( ! self::proof_ok( wp_get_current_user(), '', preg_replace( '/\D/', '', self::ascii_digits( $msg ) ) ) ) {
					return self::out( 'الكود غلط أو انتهت صلاحيته. اكتبه تاني، أو قول «ابعتلي كود» لكود جديد.', true );
				}
				self::flow_start( 'pw_new' );
				return self::out( 'الكود صح. اكتب كلمة المرور الجديدة (8 حروف على الأقل).', true );

			case 'pw_new':
				if ( ! $logged ) {
					self::flow_clear();
					return null;
				}
				$new = $strip( $msg, $pw_lbl );
				if ( ! $one_word( $new ) ) {
					self::flow_clear();
					return null;
				}
				if ( strlen( $new ) < 8 ) {
					return self::out( 'لازم 8 حروف على الأقل. اكتبها تاني.', true );
				}
				$user = wp_get_current_user();
				delete_user_meta( $user->ID, self::OTP_META );
				wp_update_user( array( 'ID' => $user->ID, 'user_pass' => $new ) );
				$nonce = self::start_session( get_userdata( $user->ID ) );
				self::flow_clear();
				return self::out( 'اتغيّرت كلمة المرور ✓', true, array( 'login' => self::login_payload( $user, $nonce ) ) );
		}
		self::flow_clear();
		return null;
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
