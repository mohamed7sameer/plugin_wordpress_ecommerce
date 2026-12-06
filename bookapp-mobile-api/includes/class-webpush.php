<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Browser Web Push (RFC 8291 / VAPID). Used when the test page — or any browser —
 * subscribes with PushManager. Campaigns send here as well as to FCM tokens.
 */
class BookApp_API_WebPush {

	const OPTION = 'bookapp_webpush_vapid';

	public static function public_key() {
		$keys = self::keys();
		if ( is_wp_error( $keys ) ) {
			return $keys;
		}
		return $keys['public'];
	}

	/**
	 * @param array $row token (endpoint), p256dh, auth.
	 * @param array $payload title, body, image, deeplink, notification_id.
	 * @return true|WP_Error
	 */
	public static function send( array $row, array $payload ) {
		$endpoint = isset( $row['token'] ) ? (string) $row['token'] : '';
		$p256dh   = isset( $row['p256dh'] ) ? (string) $row['p256dh'] : '';
		$auth     = isset( $row['auth'] ) ? (string) $row['auth'] : '';
		if ( '' === $endpoint || '' === $p256dh || '' === $auth ) {
			return new WP_Error( 'bookapp_invalid_web_push', 'Web push subscription is incomplete.' );
		}
		$keys = self::keys();
		if ( is_wp_error( $keys ) ) {
			return $keys;
		}

		$body = wp_json_encode(
			array(
				'title'           => (string) ( $payload['title'] ?? '' ),
				'body'            => (string) ( $payload['body'] ?? '' ),
				'image'           => (string) ( $payload['image'] ?? '' ),
				'deeplink'        => (string) ( $payload['deeplink'] ?? '' ),
				'notification_id' => isset( $payload['notification_id'] ) ? (string) $payload['notification_id'] : '',
			)
		);
		$encrypted = self::encrypt( $body, $p256dh, $auth );
		if ( is_wp_error( $encrypted ) ) {
			return $encrypted;
		}
		$jwt = self::vapid_jwt( $endpoint, $keys );
		if ( is_wp_error( $jwt ) ) {
			return $jwt;
		}

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization'   => 'vapid t=' . $jwt . ',k=' . $keys['public'],
					'Content-Type'    => 'application/octet-stream',
					'Content-Encoding'=> 'aes128gcm',
					'TTL'             => '86400',
					'Urgency'         => 'high',
				),
				'body'    => $encrypted,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}
		if ( in_array( $code, array( 404, 410 ), true ) && class_exists( 'BookApp_API_FCM' ) ) {
			BookApp_API_FCM::remove_token_everywhere( $endpoint );
		}
		$raw = (string) wp_remote_retrieve_body( $response );
		return new WP_Error( 'bookapp_web_push_failed', 'Web push failed (' . $code . '). ' . $raw, array( 'status' => 502 ) );
	}

	/**
	 * @return array|WP_Error
	 */
	private static function keys() {
		$stored = get_option( self::OPTION, array() );
		if ( is_array( $stored ) && ! empty( $stored['public'] ) && ! empty( $stored['private_pem'] ) ) {
			return $stored;
		}
		$key = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_EC,
				'curve_name'       => 'prime256v1',
			)
		);
		if ( ! $key ) {
			return new WP_Error( 'bookapp_web_push_key', 'Could not create a VAPID key.', array( 'status' => 500 ) );
		}
		$details = openssl_pkey_get_details( $key );
		if ( empty( $details['ec']['x'] ) || empty( $details['ec']['y'] ) ) {
			return new WP_Error( 'bookapp_web_push_key', 'Could not read the VAPID key.', array( 'status' => 500 ) );
		}
		$public = self::b64url( "\x04" . self::pad32( $details['ec']['x'] ) . self::pad32( $details['ec']['y'] ) );
		$pem    = '';
		if ( ! openssl_pkey_export( $key, $pem ) ) {
			return new WP_Error( 'bookapp_web_push_key', 'Could not export the VAPID key.', array( 'status' => 500 ) );
		}
		$stored = array(
			'public'      => $public,
			'private_pem' => $pem,
		);
		update_option( self::OPTION, $stored, false );
		return $stored;
	}

	/**
	 * @return string|WP_Error binary body
	 */
	private static function encrypt( $payload, $user_public_b64, $auth_b64 ) {
		$user_public = self::b64url_decode( $user_public_b64 );
		$auth        = self::b64url_decode( $auth_b64 );
		if ( 65 !== strlen( $user_public ) || '' === $auth ) {
			return new WP_Error( 'bookapp_invalid_web_push', 'Invalid subscription key.' );
		}

		$local = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_EC,
				'curve_name'       => 'prime256v1',
			)
		);
		if ( ! $local ) {
			return new WP_Error( 'bookapp_web_push_encrypt', 'Could not create an encryption key.' );
		}
		$details = openssl_pkey_get_details( $local );
		$local_public = "\x04" . self::pad32( $details['ec']['x'] ) . self::pad32( $details['ec']['y'] );
		$local_pem    = '';
		openssl_pkey_export( $local, $local_pem );

		$shared = openssl_pkey_derive( self::public_pem( $user_public ), $local_pem, 32 );
		if ( false === $shared ) {
			$shared = openssl_pkey_derive( self::public_pem( $user_public ), $local_pem );
		}
		if ( ! is_string( $shared ) || '' === $shared ) {
			return new WP_Error( 'bookapp_web_push_encrypt', 'Could not derive the shared secret.' );
		}
		$shared = self::pad32( $shared );

		$salt = random_bytes( 16 );
		$ikm  = self::hkdf( $auth, $shared, 'WebPush: info' . "\0" . $user_public . $local_public, 32 );
		$cek  = self::hkdf( $salt, $ikm, 'Content-Encoding: aes128gcm' . "\0", 16 );
		$nonce = self::hkdf( $salt, $ikm, 'Content-Encoding: nonce' . "\0", 12 );

		$plain = $payload . "\x02";
		$tag   = '';
		$cipher = openssl_encrypt( $plain, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16 );
		if ( false === $cipher || '' === $tag ) {
			return new WP_Error( 'bookapp_web_push_encrypt', 'Could not encrypt the notification.' );
		}

		return $salt . pack( 'N', 4096 ) . chr( 65 ) . $local_public . $cipher . $tag;
	}

	/**
	 * @return string|WP_Error
	 */
	private static function vapid_jwt( $endpoint, array $keys ) {
		$parts = wp_parse_url( $endpoint );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return new WP_Error( 'bookapp_invalid_web_push', 'Invalid push endpoint.' );
		}
		$aud = $parts['scheme'] . '://' . $parts['host'];
		if ( ! empty( $parts['port'] ) ) {
			$aud .= ':' . $parts['port'];
		}
		$header  = self::b64url( wp_json_encode( array( 'typ' => 'JWT', 'alg' => 'ES256' ) ) );
		$claims  = self::b64url(
			wp_json_encode(
				array(
					'aud' => $aud,
					'exp' => time() + ( 12 * HOUR_IN_SECONDS ),
					'sub' => 'mailto:notifications@books.ay7aaga.com',
				)
			)
		);
		$unsigned = $header . '.' . $claims;
		$der      = '';
		$ok       = openssl_sign( $unsigned, $der, $keys['private_pem'], OPENSSL_ALGO_SHA256 );
		if ( ! $ok ) {
			return new WP_Error( 'bookapp_web_push_sign', 'Could not sign the VAPID token.' );
		}
		$raw = self::der_to_raw( $der );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		return $unsigned . '.' . self::b64url( $raw );
	}

	private static function hkdf( $salt, $ikm, $info, $length ) {
		$prk = hash_hmac( 'sha256', $ikm, $salt, true );
		return substr( hash_hmac( 'sha256', $info . chr( 1 ), $prk, true ), 0, $length );
	}

	private static function public_pem( $raw65 ) {
		$der = hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' ) . $raw65;
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
	}

	private static function pad32( $bin ) {
		if ( strlen( $bin ) > 32 ) {
			$bin = substr( $bin, -32 );
		}
		return str_pad( $bin, 32, "\0", STR_PAD_LEFT );
	}

	private static function b64url( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	private static function b64url_decode( $data ) {
		$pad = strlen( $data ) % 4;
		if ( $pad ) {
			$data .= str_repeat( '=', 4 - $pad );
		}
		$raw = base64_decode( strtr( $data, '-_', '+/' ), true );
		return is_string( $raw ) ? $raw : '';
	}

	/**
	 * @return string|WP_Error 64-byte R||S
	 */
	private static function der_to_raw( $der ) {
		$pos = 0;
		$len = strlen( $der );
		if ( $len < 8 || 0x30 !== ord( $der[ $pos++ ] ) ) {
			return new WP_Error( 'bookapp_web_push_sign', 'Bad VAPID signature.' );
		}
		$seq = ord( $der[ $pos++ ] );
		if ( $seq & 0x80 ) {
			$pos += ( $seq & 0x7f );
		}
		$read = function () use ( $der, &$pos, $len ) {
			if ( $pos >= $len || 0x02 !== ord( $der[ $pos++ ] ) ) {
				return '';
			}
			$n = ord( $der[ $pos++ ] );
			$v = substr( $der, $pos, $n );
			$pos += $n;
			return self::pad32( $v );
		};
		$r = $read();
		$s = $read();
		if ( 32 !== strlen( $r ) || 32 !== strlen( $s ) ) {
			return new WP_Error( 'bookapp_web_push_sign', 'Bad VAPID signature.' );
		}
		return $r . $s;
	}
}
