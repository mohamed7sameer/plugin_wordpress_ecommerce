<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * FCM HTTP v1 — إعدادات Service Account + توكنات الأجهزة + الإرسال.
 */
class BookApp_API_FCM {

	const OPTION       = 'bookapp_fcm_settings';
	const TOKENS_META  = '_bookapp_fcm_tokens';
	const ACCESS_TRANSIENT = 'bookapp_fcm_access_token';

	public static function init() {
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
			add_action( 'admin_init', array( __CLASS__, 'save' ) );
		}
	}

	public static function defaults() {
		return array(
			'project_id'   => '',
			'client_email' => '',
			'private_key'  => '',
			'configured'   => false,
		);
	}

	public static function get() {
		$opt = get_option( self::OPTION, array() );
		if ( ! is_array( $opt ) ) {
			$opt = array();
		}
		$out = array_merge( self::defaults(), $opt );
		$out['configured'] = ( '' !== $out['project_id'] && '' !== $out['client_email'] && '' !== $out['private_key'] );
		return $out;
	}

	public static function is_ready() {
		$s = self::get();
		return ! empty( $s['configured'] );
	}

	public static function menu() {
		add_submenu_page(
			'bookapp-app',
			'إعدادات FCM',
			'إشعارات FCM',
			'manage_options',
			'bookapp-fcm',
			array( __CLASS__, 'render' )
		);
	}

	public static function save() {
		if ( empty( $_POST['bookapp_fcm_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bookapp_fcm_nonce'] ) ), 'bookapp_fcm_save' ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$current = self::get();

		if ( ! empty( $_POST['bookapp_fcm_clear'] ) ) {
			update_option( self::OPTION, self::defaults(), false );
			delete_transient( self::ACCESS_TRANSIENT );
			add_settings_error( 'bookapp_fcm', 'cleared', 'تم مسح إعدادات FCM.', 'updated' );
			return;
		}

		$project_id   = isset( $_POST['bookapp_fcm_project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['bookapp_fcm_project_id'] ) ) : $current['project_id'];
		$client_email = isset( $_POST['bookapp_fcm_client_email'] ) ? sanitize_email( wp_unslash( $_POST['bookapp_fcm_client_email'] ) ) : $current['client_email'];
		$private_key  = $current['private_key'];

		if ( ! empty( $_FILES['bookapp_fcm_json']['tmp_name'] ) && is_uploaded_file( $_FILES['bookapp_fcm_json']['tmp_name'] ) ) {
			$raw  = file_get_contents( $_FILES['bookapp_fcm_json']['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$data = json_decode( (string) $raw, true );
			if ( ! is_array( $data ) || empty( $data['project_id'] ) || empty( $data['client_email'] ) || empty( $data['private_key'] ) ) {
				add_settings_error( 'bookapp_fcm', 'bad_json', 'ملف Service Account غير صالح. لازم يحتوي project_id و client_email و private_key.', 'error' );
				return;
			}
			$project_id   = sanitize_text_field( $data['project_id'] );
			$client_email = sanitize_email( $data['client_email'] );
			$private_key  = (string) $data['private_key'];
		} elseif ( isset( $_POST['bookapp_fcm_private_key'] ) && '' !== trim( (string) wp_unslash( $_POST['bookapp_fcm_private_key'] ) ) ) {
			$private_key = (string) wp_unslash( $_POST['bookapp_fcm_private_key'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}

		update_option(
			self::OPTION,
			array(
				'project_id'   => $project_id,
				'client_email' => $client_email,
				'private_key'  => $private_key,
			),
			false
		);
		delete_transient( self::ACCESS_TRANSIENT );
		add_settings_error( 'bookapp_fcm', 'saved', 'تم حفظ إعدادات FCM.', 'updated' );
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		settings_errors( 'bookapp_fcm' );
		$s = self::get();
		?>
		<div class="wrap">
			<h1>إعدادات Firebase Cloud Messaging</h1>
			<p>استخدم <strong>FCM HTTP v1</strong> عبر Service Account JSON من Firebase Console → Project settings → Service accounts → Generate new private key.</p>
			<p>الحالة:
				<?php if ( $s['configured'] ) : ?>
					<span style="color:#008a20;font-weight:600">مفعّل</span>
					— Project: <code><?php echo esc_html( $s['project_id'] ); ?></code>
					— Service account: <code><?php echo esc_html( $s['client_email'] ); ?></code>
				<?php else : ?>
					<span style="color:#b32d2e;font-weight:600">غير مفعّل</span> — ارفع ملف JSON أو املأ الحقول.
				<?php endif; ?>
			</p>
			<form method="post" enctype="multipart/form-data">
				<?php wp_nonce_field( 'bookapp_fcm_save', 'bookapp_fcm_nonce' ); ?>
				<table class="form-table">
					<tr>
						<th>رفع Service Account JSON</th>
						<td>
							<input type="file" name="bookapp_fcm_json" accept="application/json,.json">
							<p class="description">الطريقة الأسهل. هيملأ project_id و client_email و private_key تلقائيًا.</p>
						</td>
					</tr>
					<tr>
						<th><label for="bookapp_fcm_project_id">Project ID</label></th>
						<td><input class="regular-text" id="bookapp_fcm_project_id" name="bookapp_fcm_project_id" value="<?php echo esc_attr( $s['project_id'] ); ?>"></td>
					</tr>
					<tr>
						<th><label for="bookapp_fcm_client_email">Client email</label></th>
						<td><input class="regular-text" type="email" id="bookapp_fcm_client_email" name="bookapp_fcm_client_email" value="<?php echo esc_attr( $s['client_email'] ); ?>"></td>
					</tr>
					<tr>
						<th><label for="bookapp_fcm_private_key">Private key</label></th>
						<td>
							<textarea class="large-text code" rows="6" id="bookapp_fcm_private_key" name="bookapp_fcm_private_key" placeholder="<?php echo $s['configured'] ? esc_attr( '•••• محفوظ — اتركه فاضي للإبقاء، أو الصق مفتاح جديد' ) : ''; ?>"></textarea>
							<p class="description">سيبه فاضي لو المفتاح محفوظ ومش عايز تغيّره.</p>
						</td>
					</tr>
				</table>
				<?php submit_button( 'حفظ الإعدادات' ); ?>
				<p>
					<button type="submit" name="bookapp_fcm_clear" value="1" class="button button-link-delete" onclick="return confirm('مسح إعدادات FCM؟');">مسح الإعدادات</button>
				</p>
			</form>
			<hr>
			<p><strong>للموبايل:</strong> بعد تسجيل الدخول (JWT) سجّل توكن الجهاز على <code>POST /wp-json/bookapp/v1/devices/fcm</code>. يمكن أكتر من جهاز لنفس اليوزر.</p>
		</div>
		<?php
	}

	/* ---------- Device tokens ---------- */

	public static function get_user_tokens( $user_id ) {
		$raw = get_user_meta( (int) $user_id, self::TOKENS_META, true );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) || empty( $row['token'] ) ) {
				continue;
			}
			$item = array(
				'token'      => (string) $row['token'],
				'platform'   => isset( $row['platform'] ) ? (string) $row['platform'] : '',
				'updated_at' => isset( $row['updated_at'] ) ? (string) $row['updated_at'] : '',
			);
			if ( ! empty( $row['p256dh'] ) ) {
				$item['p256dh'] = (string) $row['p256dh'];
			}
			if ( ! empty( $row['auth'] ) ) {
				$item['auth'] = (string) $row['auth'];
			}
			$out[] = $item;
		}
		return $out;
	}

	public static function client_tokens( $rows ) {
		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			unset( $row['p256dh'], $row['auth'] );
			$out[] = $row;
		}
		return $out;
	}

	public static function register_token( $user_id, $token, $platform = '' ) {
		$token    = trim( (string) $token );
		$platform = strtolower( sanitize_key( $platform ) );
		if ( 'iphone' === $platform || 'ipad' === $platform ) {
			$platform = 'ios';
		}
		if ( ! in_array( $platform, array( 'android', 'ios', 'web', '' ), true ) ) {
			$platform = '';
		}
		return self::upsert_token(
			$user_id,
			array(
				'token'    => $token,
				'platform' => $platform,
			)
		);
	}

	/**
	 * Browser Web Push subscription. The endpoint is stored as the token.
	 *
	 * @return array|WP_Error
	 */
	public static function register_web_push( $user_id, $endpoint, $p256dh, $auth ) {
		$endpoint = esc_url_raw( trim( (string) $endpoint ) );
		$p256dh   = preg_replace( '/[^A-Za-z0-9\-_]/', '', (string) $p256dh );
		$auth     = preg_replace( '/[^A-Za-z0-9\-_]/', '', (string) $auth );
		if ( '' === $endpoint || 0 !== strpos( $endpoint, 'https://' ) ) {
			return new WP_Error( 'bookapp_invalid_web_push', 'Invalid push endpoint.', array( 'status' => 400 ) );
		}
		if ( strlen( $p256dh ) < 20 || strlen( $auth ) < 10 ) {
			return new WP_Error( 'bookapp_invalid_web_push', 'Invalid push keys.', array( 'status' => 400 ) );
		}
		return self::upsert_token(
			$user_id,
			array(
				'token'    => $endpoint,
				'platform' => 'web',
				'p256dh'   => $p256dh,
				'auth'     => $auth,
			)
		);
	}

	/**
	 * @param array $incoming token, platform, and optional p256dh/auth.
	 * @return array|WP_Error
	 */
	private static function upsert_token( $user_id, array $incoming ) {
		$token = isset( $incoming['token'] ) ? trim( (string) $incoming['token'] ) : '';
		if ( '' === $token || strlen( $token ) < 20 ) {
			return new WP_Error( 'bookapp_invalid_fcm_token', 'Invalid FCM token.', array( 'status' => 400 ) );
		}
		$list  = self::get_user_tokens( $user_id );
		$found = false;
		$now   = gmdate( 'c' );
		foreach ( $list as &$row ) {
			if ( strlen( $row['token'] ) === strlen( $token ) && hash_equals( $row['token'], $token ) ) {
				$row['platform']   = ! empty( $incoming['platform'] ) ? (string) $incoming['platform'] : $row['platform'];
				$row['updated_at'] = $now;
				if ( ! empty( $incoming['p256dh'] ) ) {
					$row['p256dh'] = (string) $incoming['p256dh'];
				}
				if ( ! empty( $incoming['auth'] ) ) {
					$row['auth'] = (string) $incoming['auth'];
				}
				$found = true;
				break;
			}
		}
		unset( $row );
		if ( ! $found ) {
			$row = array(
				'token'      => $token,
				'platform'   => isset( $incoming['platform'] ) ? (string) $incoming['platform'] : '',
				'updated_at' => $now,
			);
			if ( ! empty( $incoming['p256dh'] ) ) {
				$row['p256dh'] = (string) $incoming['p256dh'];
			}
			if ( ! empty( $incoming['auth'] ) ) {
				$row['auth'] = (string) $incoming['auth'];
			}
			$list[] = $row;
		}
		if ( count( $list ) > 20 ) {
			$list = array_slice( $list, -20 );
		}
		update_user_meta( (int) $user_id, self::TOKENS_META, array_values( $list ) );
		self::detach_from_other_users( $user_id, $token );
		return self::get_user_tokens( $user_id );
	}

	/**
	 * A token belongs to one device, so only the account signed in on it now keeps it.
	 * Without this, a user who logged out without unregistering keeps getting the
	 * next user's notifications.
	 */
	private static function detach_from_other_users( $user_id, $token ) {
		$q = new WP_User_Query(
			array(
				'meta_query' => array(
					array(
						'key'     => self::TOKENS_META,
						'value'   => $token,
						'compare' => 'LIKE',
					),
				),
				'exclude'    => array( (int) $user_id ),
				'fields'     => 'ID',
				'number'     => 50,
			)
		);
		foreach ( (array) $q->get_results() as $uid ) {
			self::unregister_token( (int) $uid, $token );
		}
	}

	public static function unregister_token( $user_id, $token ) {
		$token = trim( (string) $token );
		$list  = self::get_user_tokens( $user_id );
		$next  = array();
		foreach ( $list as $row ) {
			if ( strlen( $row['token'] ) !== strlen( $token ) || ! hash_equals( $row['token'], $token ) ) {
				$next[] = $row;
			}
		}
		update_user_meta( (int) $user_id, self::TOKENS_META, $next );
		return $next;
	}

	public static function remove_token_everywhere( $token ) {
		$token = trim( (string) $token );
		if ( '' === $token ) {
			return;
		}
		$q = new WP_User_Query(
			array(
				'meta_key'     => self::TOKENS_META,
				'meta_compare' => 'EXISTS',
				'fields'       => 'ID',
				'number'       => 5000,
			)
		);
		foreach ( (array) $q->get_results() as $uid ) {
			self::unregister_token( (int) $uid, $token );
		}
	}

	/**
	 * @return int[] user IDs that have at least one FCM token.
	 */
	public static function user_ids_with_tokens( $offset = 0, $limit = 100 ) {
		global $wpdb;
		$offset = max( 0, (int) $offset );
		$limit  = max( 1, min( 500, (int) $limit ) );
		$key    = self::TOKENS_META;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value != '' AND meta_value != 'a:0:{}' ORDER BY user_id ASC LIMIT %d OFFSET %d",
				$key,
				$limit,
				$offset
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	public static function count_users_with_tokens() {
		global $wpdb;
		$key = self::TOKENS_META;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value != '' AND meta_value != 'a:0:{}'",
				$key
			)
		);
	}

	/* ---------- Send ---------- */

	public static function send_to_token( $token, $payload ) {
		if ( ! self::is_ready() ) {
			return new WP_Error( 'bookapp_fcm_not_configured', 'FCM is not configured.' );
		}
		$access = self::access_token();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$settings = self::get();
		$url      = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode( $settings['project_id'] ) . '/messages:send';

		$message = array(
			'token' => $token,
			'notification' => array(
				'title' => (string) ( $payload['title'] ?? '' ),
				'body'  => (string) ( $payload['body'] ?? '' ),
			),
			'data' => array(
				'deeplink' => (string) ( $payload['deeplink'] ?? '' ),
				'title'    => (string) ( $payload['title'] ?? '' ),
				'body'     => (string) ( $payload['body'] ?? '' ),
			),
		);
		if ( ! empty( $payload['notification_id'] ) ) {
			$message['data']['notification_id'] = (string) $payload['notification_id'];
		}
		if ( ! empty( $payload['image'] ) ) {
			$message['notification']['image'] = (string) $payload['image'];
			$message['data']['image']         = (string) $payload['image'];
		}
		// Android / APNs extras for image + click.
		$message['android'] = array(
			'notification' => array(
				'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
			),
		);
		if ( ! empty( $payload['image'] ) ) {
			$message['android']['notification']['image'] = (string) $payload['image'];
		}
		$message['apns'] = array(
			'payload' => array(
				'aps' => array(
					'sound' => 'default',
				),
			),
		);
		if ( ! empty( $payload['image'] ) ) {
			$message['apns']['fcm_options'] = array( 'image' => (string) $payload['image'] );
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( array( 'message' => $message ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}

		$err_status = '';
		$err_msg    = 'FCM send failed.';
		if ( is_array( $body ) && ! empty( $body['error'] ) ) {
			$err_msg    = isset( $body['error']['message'] ) ? (string) $body['error']['message'] : $err_msg;
			$err_status = isset( $body['error']['status'] ) ? (string) $body['error']['status'] : '';
			if ( ! empty( $body['error']['details'] ) && is_array( $body['error']['details'] ) ) {
				foreach ( $body['error']['details'] as $detail ) {
					if ( ! empty( $detail['errorCode'] ) ) {
						$err_status = (string) $detail['errorCode'];
						break;
					}
				}
			}
		}

		$wp_err = new WP_Error(
			'bookapp_fcm_send_failed',
			$err_msg,
			array(
				'status'     => $code,
				'fcm_status' => $err_status,
			)
		);

		if ( in_array( $err_status, array( 'UNREGISTERED', 'INVALID_ARGUMENT', 'NOT_FOUND' ), true )
			|| false !== stripos( $err_msg, 'Requested entity was not found' )
			|| false !== stripos( $err_msg, 'registration-token-not-registered' ) ) {
			self::remove_token_everywhere( $token );
		}

		return $wp_err;
	}

	private static function access_token() {
		$cached = get_transient( self::ACCESS_TRANSIENT );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		$s = self::get();
		if ( ! $s['configured'] ) {
			return new WP_Error( 'bookapp_fcm_not_configured', 'FCM is not configured.' );
		}

		$now = time();
		$jwt_header = self::b64url( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
		$jwt_claim  = self::b64url(
			wp_json_encode(
				array(
					'iss'   => $s['client_email'],
					'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
					'aud'   => 'https://oauth2.googleapis.com/token',
					'iat'   => $now,
					'exp'   => $now + 3600,
				)
			)
		);
		$unsigned = $jwt_header . '.' . $jwt_claim;
		$key      = openssl_pkey_get_private( $s['private_key'] );
		if ( ! $key ) {
			return new WP_Error( 'bookapp_fcm_bad_key', 'Invalid FCM private key.' );
		}
		$signature = '';
		$ok        = openssl_sign( $unsigned, $signature, $key, OPENSSL_ALGO_SHA256 );
		if ( ! $ok ) {
			return new WP_Error( 'bookapp_fcm_sign_failed', 'Could not sign FCM JWT.' );
		}
		$assertion = $unsigned . '.' . self::b64url( $signature );

		$response = wp_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 20,
				'body'    => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $assertion,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( empty( $data['access_token'] ) ) {
			$msg = isset( $data['error_description'] ) ? (string) $data['error_description'] : 'OAuth token request failed.';
			return new WP_Error( 'bookapp_fcm_oauth_failed', $msg );
		}
		$token = (string) $data['access_token'];
		$ttl   = isset( $data['expires_in'] ) ? max( 60, (int) $data['expires_in'] - 60 ) : 3300;
		set_transient( self::ACCESS_TRANSIENT, $token, $ttl );
		return $token;
	}

	private static function b64url( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}
}
