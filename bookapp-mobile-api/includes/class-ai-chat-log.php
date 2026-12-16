<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Chat log as one file per session, outside the database.
 *
 * Folder: wp-content/bookapp-ai-chat-logs/ (not web-accessible, not in git).
 * Name: {session}__{Y-m-d_His}__pending.md
 * Session is conversation_id when the client sends one. Otherwise one file
 * per visitor (or logged-in user) per UTC day.
 * A new message appends to the pending file. After that file is renamed to
 * done, the next message opens a new pending file. This class never renames
 * a file to done. Files whose session start is older than 30 days are deleted.
 * Passwords, codes and tokens are never stored.
 */
class BookApp_API_AI_Chat_Log {

	const FILES_OPT      = 'bookapp_chat_log_files';
	const DB_OPT         = 'bookapp_chat_log_db_version';
	const HOOK_CLEANUP   = 'bookapp_chat_log_cleanup';
	const RETENTION_DAYS = 30;
	const SLOW_MS        = 15000;

	/** The message being answered in this request, or null when logging is off. */
	private static $entry = null;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ), 35 );
		add_action( self::HOOK_CLEANUP, array( __CLASS__, 'cleanup' ) );
		add_action( 'init', array( __CLASS__, 'maybe_migrate' ), 36 );
	}

	public static function dir() {
		return WP_CONTENT_DIR . '/bookapp-ai-chat-logs';
	}

	public static function ensure_schedule() {
		if ( ! wp_next_scheduled( self::HOOK_CLEANUP ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK_CLEANUP );
		}
	}

	public static function enabled() {
		$s = BookApp_API_AI_Settings::get();
		return ! empty( $s['chat_log'] );
	}

	/* ---------- collecting one message ---------- */

	public static function begin( WP_REST_Request $request, array $params, $lang ) {
		self::$entry = null;
		if ( ! self::enabled() ) {
			return;
		}
		$conv = '';
		if ( isset( $params['conversation_id'] ) && is_scalar( $params['conversation_id'] ) ) {
			$conv = (string) $params['conversation_id'];
		} elseif ( $request->get_header( 'x-bookapp-conversation' ) ) {
			$conv = (string) $request->get_header( 'x-bookapp-conversation' );
		}
		$source = BookApp_API_Helpers::request_platform( $request );
		if ( '' === $source ) {
			$auth   = (string) $request->get_header( 'authorization' );
			$source = 0 === stripos( $auth, 'bearer ' ) ? 'app' : 'web';
		}
		self::$entry = array(
			'start'          => microtime( true ),
			'conversation'   => self::safe_token( $conv, 40 ),
			'source'         => $source,
			'lang'           => (string) $lang,
			'kind'           => 'model',
			'tools'          => array(),
			'rounds'         => 0,
			'tokens'         => 0,
			'model'          => '',
			'provider_error' => '',
		);
	}

	/** model | account | logout | credentials */
	public static function kind( $kind ) {
		if ( null !== self::$entry ) {
			self::$entry['kind'] = (string) $kind;
		}
	}

	public static function round( $model, $data ) {
		if ( null === self::$entry ) {
			return;
		}
		++self::$entry['rounds'];
		self::$entry['model'] = (string) $model;
		if ( is_array( $data ) && isset( $data['usage']['total_tokens'] ) ) {
			self::$entry['tokens'] += (int) $data['usage']['total_tokens'];
		}
	}

	public static function provider_error( $text ) {
		if ( null !== self::$entry ) {
			self::$entry['provider_error'] = mb_substr( (string) $text, 0, 255 );
		}
	}

	public static function tool( $name, $args, $result, $ms ) {
		if ( null === self::$entry ) {
			return;
		}
		$a = wp_json_encode( $args, JSON_UNESCAPED_UNICODE );
		self::$entry['tools'][] = array(
			'name'   => (string) $name,
			'args'   => mb_substr( (string) $a, 0, 600 ),
			'result' => self::summary( $result ),
			'ms'     => (int) $ms,
		);
	}

	/** Scalars of a tool result, lists as counts (or the short strings themselves), nested objects dropped. */
	private static function summary( $result ) {
		if ( ! is_array( $result ) ) {
			return array( 'value' => mb_substr( (string) $result, 0, 120 ) );
		}
		$out = array();
		foreach ( $result as $key => $value ) {
			if ( count( $out ) >= 15 ) {
				break;
			}
			if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
				$out[ $key ] = $value;
			} elseif ( is_string( $value ) ) {
				$out[ $key ] = mb_substr( $value, 0, 120 );
			} elseif ( is_array( $value ) && array_values( $value ) === $value ) {
				$scalars       = array_filter( $value, 'is_scalar' );
				$out[ $key ] = count( $scalars ) === count( $value ) && count( $value ) <= 8
					? array_map(
						function ( $v ) {
							return is_string( $v ) ? mb_substr( $v, 0, 60 ) : $v;
						},
						$value
					)
					: count( $value );
			} else {
				$out[ $key ] = '{…}';
			}
		}
		return $out;
	}

	/** Writes the session file. $result is what the REST call answers: an array or a WP_Error. */
	public static function finish( $message, $result ) {
		if ( null === self::$entry ) {
			return;
		}
		$e           = self::$entry;
		self::$entry = null;
		$ms          = (int) round( ( microtime( true ) - $e['start'] ) * 1000 );
		$is_error    = is_wp_error( $result );
		$reply       = ( ! $is_error && isset( $result['reply'] ) ) ? (string) $result['reply'] : '';
		$secret      = ! $is_error && ! empty( $result['redact'] );
		$text        = $secret ? '[مخفي: باسورد أو كود]' : mb_substr( trim( sanitize_textarea_field( (string) $message ) ), 0, 2000 );

		$actions = array();
		if ( ! $is_error && ! empty( $result['actions'] ) && is_array( $result['actions'] ) ) {
			foreach ( $result['actions'] as $action ) {
				$actions[] = is_array( $action ) && isset( $action['type'] ) ? sanitize_key( $action['type'] ) : '?';
			}
		}
		if ( ! $is_error && ! empty( $result['login'] ) ) {
			$actions[] = 'login';
		}
		if ( ! $is_error && ! empty( $result['logout'] ) ) {
			$actions[] = 'logout';
		}

		$flags = array();
		if ( $is_error ) {
			$flags[] = 'error';
		}
		if ( '' !== $e['provider_error'] ) {
			$flags[] = 'provider';
		}
		foreach ( $e['tools'] as $t ) {
			$r = $t['result'];
			if ( ! empty( $r['error'] ) && ! in_array( $r['error'], array( 'login_required', 'no_history' ), true ) ) {
				$flags[] = 'tool_error';
			}
			if ( ! empty( $r['not_found'] ) || ( isset( $r['returned'] ) && 0 === $r['returned'] ) || ( isset( $r['exact_match'] ) && false === $r['exact_match'] ) ) {
				$flags[] = 'not_found';
			}
		}
		if ( ! $is_error && 'model' === $e['kind'] && '' === trim( $reply ) ) {
			$flags[] = 'empty_reply';
		}
		if ( $ms > self::SLOW_MS ) {
			$flags[] = 'slow';
		}

		$user_id = get_current_user_id();
		$ip      = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ua      = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$visitor = $user_id ? '' : substr( md5( wp_salt( 'auth' ) . $ip . $ua ), 0, 12 );
		$created = current_time( 'mysql', true );

		self::store(
			array(
				'session'        => self::session_id( $e['conversation'], $user_id, $visitor, substr( $created, 0, 10 ) ),
				'created_at'     => $created,
				'user_id'        => $user_id,
				'visitor'        => $visitor,
				'source'         => $e['source'],
				'lang'           => $e['lang'],
				'kind'           => $e['kind'],
				'status'         => $is_error ? 'error' : 'ok',
				'error_code'     => $is_error ? substr( $result->get_error_code(), 0, 64 ) : '',
				'flags'          => implode( ',', array_unique( $flags ) ),
				'message'        => $text,
				'reply'          => mb_substr( $reply, 0, 4000 ),
				'tools'          => $e['tools'],
				'products'       => ( ! $is_error && ! empty( $result['products'] ) && is_array( $result['products'] ) ) ? count( $result['products'] ) : 0,
				'actions'        => substr( implode( ',', $actions ), 0, 255 ),
				'rounds'         => min( 255, $e['rounds'] ),
				'tokens'         => $e['tokens'],
				'model'          => substr( $e['model'], 0, 64 ),
				'provider_error' => $e['provider_error'],
				'duration_ms'    => $ms,
			)
		);
	}

	/* ---------- files ---------- */

	/**
	 * conversation_id when present. Otherwise user{id}_{day} or guest{hash}_{day}.
	 */
	private static function session_id( $conversation, $user_id, $visitor, $day ) {
		$conversation = self::safe_token( $conversation, 40 );
		if ( '' !== $conversation ) {
			return $conversation;
		}
		$day = self::safe_token( $day, 10 );
		if ( (int) $user_id ) {
			return 'user' . (int) $user_id . '_' . $day;
		}
		$visitor = self::safe_token( $visitor, 12 );
		return 'guest' . ( '' !== $visitor ? $visitor : 'unknown' ) . '_' . $day;
	}

	private static function safe_token( $value, $max ) {
		$value = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $value );
		return substr( $value, 0, $max );
	}

	private static function store( array $record ) {
		if ( ! self::ensure_dir() ) {
			return;
		}
		$lock = self::lock();
		if ( ! $lock ) {
			return;
		}
		$path = self::target_path( $record['session'] );
		$fh   = fopen( $path, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( $fh ) {
			$stat = fstat( $fh );
			if ( $stat && 0 === (int) $stat['size'] ) {
				fwrite( $fh, self::header( $record ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			}
			fwrite( $fh, self::block( $record ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		self::unlock( $lock );
	}

	/** Pending file for this session, or a new one when the previous file was renamed to done. */
	private static function target_path( $session ) {
		$safe    = self::safe_token( $session, 80 );
		$matches = glob( self::dir() . '/' . $safe . '__*__pending.md' );
		if ( is_array( $matches ) && $matches ) {
			sort( $matches, SORT_STRING );
			return $matches[ count( $matches ) - 1 ];
		}
		return self::dir() . '/' . $safe . '__' . gmdate( 'Y-m-d_His' ) . '__pending.md';
	}

	private static function header( array $record ) {
		return '# BookApp AI chat' . "\n"
			. 'session: ' . $record['session'] . "\n"
			. 'started: ' . $record['created_at'] . " UTC\n\n";
	}

	private static function block( array $record ) {
		$who = (int) $record['user_id'] ? 'user #' . (int) $record['user_id'] : 'guest ' . $record['visitor'];
		$out = "---\n"
			. 'time: ' . $record['created_at'] . " UTC\n"
			. 'who: ' . $who . "\n"
			. 'source: ' . $record['source'] . ' · lang: ' . $record['lang'] . ' · kind: ' . $record['kind'] . ' · status: ' . $record['status'] . "\n"
			. 'flags: ' . ( '' !== $record['flags'] ? $record['flags'] : '-' ) . "\n";
		if ( '' !== $record['error_code'] ) {
			$out .= 'error: ' . $record['error_code'] . "\n";
		}
		if ( '' !== $record['provider_error'] ) {
			$out .= 'provider: ' . $record['provider_error'] . "\n";
		}
		$out .= 'duration_ms: ' . (int) $record['duration_ms']
			. ' · rounds: ' . (int) $record['rounds']
			. ' · tokens: ' . (int) $record['tokens']
			. ' · products: ' . (int) $record['products'] . "\n";
		if ( '' !== $record['model'] ) {
			$out .= 'model: ' . $record['model'] . "\n";
		}
		if ( '' !== $record['actions'] ) {
			$out .= 'actions: ' . $record['actions'] . "\n";
		}
		$out .= "\nquestion:\n" . $record['message'] . "\n\nreply:\n" . $record['reply'] . "\n\n";
		$out .= self::tools_text( $record['tools'] );
		return $out . "\n";
	}

	private static function tools_text( $tools ) {
		if ( is_string( $tools ) ) {
			$decoded = json_decode( $tools, true );
			$tools   = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $tools ) || ! $tools ) {
			return "tools: -\n";
		}
		$lines = "tools:\n";
		foreach ( $tools as $tool ) {
			if ( ! is_array( $tool ) ) {
				continue;
			}
			$name   = isset( $tool['name'] ) ? $tool['name'] : '?';
			$ms     = isset( $tool['ms'] ) ? (int) $tool['ms'] : 0;
			$args   = isset( $tool['args'] ) ? $tool['args'] : '';
			$result = isset( $tool['result'] ) ? wp_json_encode( $tool['result'], JSON_UNESCAPED_UNICODE ) : '';
			$lines .= '- ' . $name . ' (' . $ms . "ms)\n  args: " . $args . "\n  result: " . $result . "\n";
		}
		return $lines;
	}

	private static function ensure_dir() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$ht = $dir . '/.htaccess';
		if ( ! file_exists( $ht ) ) {
			file_put_contents( $ht, "Require all denied\nDeny from all\nOptions -Indexes\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return true;
	}

	private static function lock() {
		$fh = fopen( self::dir() . '/.write.lock', 'cb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh || ! flock( $fh, LOCK_EX ) ) {
			if ( $fh ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			return null;
		}
		return $fh;
	}

	private static function unlock( $fh ) {
		flock( $fh, LOCK_UN );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	public static function cleanup() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$cutoff = time() - self::RETENTION_DAYS * DAY_IN_SECONDS;
		$files  = glob( $dir . '/*.md' );
		if ( ! is_array( $files ) ) {
			return;
		}
		foreach ( $files as $file ) {
			$started = self::started_unix( basename( $file ) );
			if ( null !== $started && $started < $cutoff ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
	}

	/** Session start from the filename, UTC. Null when the name is not one of ours. */
	private static function started_unix( $basename ) {
		if ( ! preg_match( '/__(\d{4}-\d{2}-\d{2})_(\d{6})__(?:pending|done)\.md$/', $basename, $m ) ) {
			return null;
		}
		$stamp = $m[1] . ' ' . substr( $m[2], 0, 2 ) . ':' . substr( $m[2], 2, 2 ) . ':' . substr( $m[2], 4, 2 );
		$dt    = DateTime::createFromFormat( 'Y-m-d H:i:s', $stamp, new DateTimeZone( 'UTC' ) );
		return $dt ? $dt->getTimestamp() : null;
	}

	/* ---------- one-time move off the database ---------- */

	public static function maybe_migrate() {
		if ( '1' === (string) get_option( self::FILES_OPT, '' ) ) {
			return;
		}
		if ( ! self::ensure_dir() ) {
			return;
		}
		$lock = self::lock();
		if ( ! $lock ) {
			return;
		}
		if ( '1' === (string) get_option( self::FILES_OPT, '' ) ) {
			self::unlock( $lock );
			return;
		}
		if ( self::migrate_table() ) {
			update_option( self::FILES_OPT, '1', false );
			delete_option( self::DB_OPT );
		}
		self::unlock( $lock );
	}

	/**
	 * Copy wp_bookapp_chat_log into pending session files, then drop the table.
	 * Returns false when the copy did not finish, so the next request retries.
	 */
	private static function migrate_table() {
		global $wpdb;
		$table = $wpdb->prefix . 'bookapp_chat_log';
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
			return false;
		}
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $found !== $table ) {
			return true;
		}
		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! is_array( $rows ) ) {
			return false;
		}

		$groups = array();
		foreach ( $rows as $row ) {
			$day     = substr( (string) $row['created_at'], 0, 10 );
			$session = self::session_id( $row['conversation_id'], $row['user_id'], $row['visitor'], $day );
			$groups[ $session ][] = $row;
		}

		$ready = 0;
		foreach ( $groups as $session => $items ) {
			$stamp = self::stamp_from_mysql( $items[0]['created_at'] );
			if ( '' === $stamp ) {
				return false;
			}
			$path = self::dir() . '/' . self::safe_token( $session, 80 ) . '__' . $stamp . '__pending.md';
			if ( file_exists( $path ) && filesize( $path ) > 0 ) {
				++$ready;
				continue;
			}
			$body = self::header(
				array(
					'session'    => $session,
					'created_at' => $items[0]['created_at'],
				)
			);
			foreach ( $items as $row ) {
				$body .= self::block( self::record_from_row( $row ) );
			}
			$written = file_put_contents( $path, $body, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === $written || $written < 1 ) {
				return false;
			}
			++$ready;
		}
		if ( $ready < count( $groups ) ) {
			return false;
		}

		$dropped = $wpdb->query( "DROP TABLE {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return false !== $dropped;
	}

	private static function record_from_row( array $row ) {
		return array(
			'session'        => '',
			'created_at'     => (string) $row['created_at'],
			'user_id'        => (int) $row['user_id'],
			'visitor'        => (string) $row['visitor'],
			'source'         => (string) $row['source'],
			'lang'           => (string) $row['lang'],
			'kind'           => (string) $row['kind'],
			'status'         => (string) $row['status'],
			'error_code'     => (string) $row['error_code'],
			'flags'          => (string) $row['flags'],
			'message'        => (string) $row['message'],
			'reply'          => (string) $row['reply'],
			'tools'          => (string) $row['tools'],
			'products'       => (int) $row['products'],
			'actions'        => (string) $row['actions'],
			'rounds'         => (int) $row['rounds'],
			'tokens'         => (int) $row['tokens'],
			'model'          => (string) $row['model'],
			'provider_error' => (string) $row['provider_error'],
			'duration_ms'    => (int) $row['duration_ms'],
		);
	}

	private static function stamp_from_mysql( $mysql ) {
		$dt = DateTime::createFromFormat( 'Y-m-d H:i:s', (string) $mysql, new DateTimeZone( 'UTC' ) );
		return $dt ? $dt->format( 'Y-m-d_His' ) : '';
	}
}
