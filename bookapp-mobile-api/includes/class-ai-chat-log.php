<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Chat log: one row per chat message (question, answer, tool calls, errors, timing)
 * so problems can be found and fixed. Kept 90 days. Passwords, codes and tokens
 * are never stored: messages the account flow marks as secret are hidden, and only
 * the reply text is kept, never the login payload.
 *
 * Admin screen: AI Setting → سجل الشات. Also readable with WP-CLI:
 * wp db query "SELECT * FROM wp_bookapp_chat_log WHERE flags <> '' ORDER BY id DESC LIMIT 20"
 */
class BookApp_API_AI_Chat_Log {

	const DB_VERSION     = 1;
	const DB_OPT         = 'bookapp_chat_log_db_version';
	const HOOK_CLEANUP   = 'bookapp_chat_log_cleanup';
	const RETENTION_DAYS = 90;
	const PAGE           = 'bookapp-ai-log';
	const PER_PAGE       = 50;
	const SLOW_MS        = 15000;

	/** The message being answered in this request, or null when logging is off. */
	private static $entry = null;

	public static function init() {
		self::maybe_upgrade();
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ), 35 );
		add_action( self::HOOK_CLEANUP, array( __CLASS__, 'cleanup' ) );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		}
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'bookapp_chat_log';
	}

	public static function maybe_upgrade() {
		if ( (int) get_option( self::DB_OPT, 0 ) >= self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			conversation_id varchar(40) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			visitor varchar(16) NOT NULL DEFAULT '',
			source varchar(16) NOT NULL DEFAULT '',
			lang varchar(8) NOT NULL DEFAULT '',
			kind varchar(16) NOT NULL DEFAULT '',
			status varchar(8) NOT NULL DEFAULT 'ok',
			error_code varchar(64) NOT NULL DEFAULT '',
			flags varchar(120) NOT NULL DEFAULT '',
			message text NOT NULL,
			reply text NOT NULL,
			tools longtext NOT NULL,
			products smallint(5) unsigned NOT NULL DEFAULT 0,
			actions varchar(255) NOT NULL DEFAULT '',
			rounds tinyint(3) unsigned NOT NULL DEFAULT 0,
			tokens int(10) unsigned NOT NULL DEFAULT 0,
			model varchar(64) NOT NULL DEFAULT '',
			provider_error varchar(255) NOT NULL DEFAULT '',
			duration_ms int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY conversation_id (conversation_id),
			KEY user_id (user_id),
			KEY flags (flags)
		) {$charset};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		update_option( self::DB_OPT, self::DB_VERSION, false );
	}

	public static function ensure_schedule() {
		if ( ! wp_next_scheduled( self::HOOK_CLEANUP ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK_CLEANUP );
		}
	}

	public static function cleanup() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s LIMIT 5000", gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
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
			'conversation'   => substr( preg_replace( '/[^A-Za-z0-9_\-]/', '', $conv ), 0, 40 ),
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
				$scalars = array_filter( $value, 'is_scalar' );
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

	/** Writes the row. $result is what the REST call answers: an array or a WP_Error. */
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

		global $wpdb;
		$user_id = get_current_user_id();
		$ip      = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ua      = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'created_at'      => current_time( 'mysql', true ),
				'conversation_id' => $e['conversation'],
				'user_id'         => $user_id,
				// Guests are told apart by a salted hash, never by their raw IP.
				'visitor'         => $user_id ? '' : substr( md5( wp_salt( 'auth' ) . $ip . $ua ), 0, 12 ),
				'source'          => $e['source'],
				'lang'            => $e['lang'],
				'kind'            => $e['kind'],
				'status'          => $is_error ? 'error' : 'ok',
				'error_code'      => $is_error ? substr( $result->get_error_code(), 0, 64 ) : '',
				'flags'           => implode( ',', array_unique( $flags ) ),
				'message'         => $text,
				'reply'           => mb_substr( $reply, 0, 4000 ),
				'tools'           => (string) wp_json_encode( $e['tools'], JSON_UNESCAPED_UNICODE ),
				'products'        => ( ! $is_error && ! empty( $result['products'] ) && is_array( $result['products'] ) ) ? count( $result['products'] ) : 0,
				'actions'         => substr( implode( ',', $actions ), 0, 255 ),
				'rounds'          => min( 255, $e['rounds'] ),
				'tokens'          => $e['tokens'],
				'model'           => substr( $e['model'], 0, 64 ),
				'provider_error'  => $e['provider_error'],
				'duration_ms'     => $ms,
			)
		);
	}

	/* ---------- admin screen ---------- */

	public static function menu() {
		add_submenu_page( BookApp_API_AI_Settings::PAGE, 'سجل الشات', 'سجل الشات', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	const FLAG_LABELS = array(
		'error'       => 'خطأ',
		'provider'    => 'مزوّد الـ AI',
		'tool_error'  => 'أداة فشلت',
		'not_found'   => 'مالقاش',
		'empty_reply' => 'رد فاضي',
		'slow'        => 'بطيء',
	);

	private static function flag_badges( $flags ) {
		$out = '';
		foreach ( array_filter( explode( ',', (string) $flags ) ) as $f ) {
			$label = isset( self::FLAG_LABELS[ $f ] ) ? self::FLAG_LABELS[ $f ] : $f;
			$bg    = in_array( $f, array( 'error', 'provider', 'tool_error' ), true ) ? '#d63638' : '#dba617';
			$out  .= '<span style="display:inline-block;background:' . $bg . ';color:#fff;border-radius:3px;padding:0 5px;margin:1px;font-size:11px">' . esc_html( $label ) . '</span>';
		}
		return $out;
	}

	private static function who( $row ) {
		if ( (int) $row->user_id ) {
			$u = get_userdata( (int) $row->user_id );
			return $u ? $u->user_email : '#' . (int) $row->user_id;
		}
		return 'زائر ' . $row->visitor;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wpdb;
		$table = self::table();
		$base  = admin_url( 'admin.php?page=' . self::PAGE );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$conv = isset( $_GET['conv'] ) ? preg_replace( '/[^A-Za-z0-9_\-]/', '', wp_unslash( $_GET['conv'] ) ) : '';
		$id   = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		echo '<div class="wrap" dir="rtl"><h1>سجل الشات</h1>';
		if ( ! self::enabled() ) {
			echo '<div class="notice notice-warning"><p>تسجيل الشات مقفول. شغّله من «AI Setting».</p></div>';
		}

		if ( $conv || $id ) {
			$rows = $conv
				? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE conversation_id = %s ORDER BY id ASC LIMIT 200", $conv ) ) // phpcs:ignore WordPress.DB
				: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
			echo '<p><a href="' . esc_url( $base ) . '">← رجوع للسجل</a></p>';
			if ( $conv ) {
				echo '<p>محادثة <code>' . esc_html( $conv ) . '</code></p>';
			}
			foreach ( $rows as $row ) {
				self::render_detail( $row );
			}
			if ( ! $rows ) {
				echo '<p>مفيش حاجة.</p>';
			}
			echo '</div>';
			return;
		}

		$problems = ! empty( $_GET['problems'] );
		$search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$who      = isset( $_GET['who'] ) ? sanitize_text_field( wp_unslash( $_GET['who'] ) ) : '';
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable

		$where = array( '1=1' );
		$args  = array();
		if ( $problems ) {
			$where[] = "flags <> ''";
		}
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '(message LIKE %s OR reply LIKE %s OR tools LIKE %s OR error_code LIKE %s)';
			array_push( $args, $like, $like, $like, $like );
		}
		if ( '' !== $who ) {
			$user = is_email( $who ) ? get_user_by( 'email', $who ) : ( ctype_digit( $who ) ? get_userdata( (int) $who ) : false );
			if ( $user ) {
				$where[] = 'user_id = %d';
				$args[]  = $user->ID;
			} else {
				$where[] = 'visitor = %s';
				$args[]  = $who;
			}
		}
		$sql_where = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}";
		$list_sql  = "SELECT id, created_at, conversation_id, user_id, visitor, source, lang, kind, status, error_code, flags, message, reply, products, rounds, tokens, duration_ms FROM {$table} WHERE {$sql_where} ORDER BY id DESC LIMIT %d OFFSET %d";
		$total     = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB
		$rows      = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $args, array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) ) ) ); // phpcs:ignore WordPress.DB

		$since = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$day   = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, SUM(flags <> '') AS bad, SUM(status = 'error') AS err, AVG(duration_ms) AS ms, SUM(tokens) AS tok FROM {$table} WHERE created_at >= %s", $since ) ); // phpcs:ignore WordPress.DB
		if ( $day ) {
			printf(
				'<p>آخر 24 ساعة: <b>%d</b> رسالة، <b>%d</b> فيها مشكلة، <b>%d</b> خطأ، متوسط الرد <b>%s</b> ثانية، <b>%s</b> توكن.</p>',
				(int) $day->n,
				(int) $day->bad,
				(int) $day->err,
				esc_html( number_format( (float) $day->ms / 1000, 1 ) ),
				esc_html( number_format( (int) $day->tok ) )
			);
		}

		echo '<form method="get" style="margin:10px 0"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		echo '<input type="search" name="s" placeholder="بحث في الرسائل والأدوات" value="' . esc_attr( $search ) . '"> ';
		echo '<input type="text" name="who" placeholder="إيميل / رقم يوزر / كود زائر" dir="ltr" value="' . esc_attr( $who ) . '"> ';
		echo '<label><input type="checkbox" name="problems" value="1" ' . checked( $problems, true, false ) . '> المشاكل بس</label> ';
		echo '<button class="button">فلترة</button></form>';

		echo '<table class="widefat striped"><thead><tr><th>الوقت</th><th>مين</th><th>من</th><th>الرسالة</th><th>الرد</th><th>المشاكل</th><th>كروت</th><th>ثواني</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$time = get_date_from_gmt( $row->created_at, 'Y-m-d H:i:s' );
			echo '<tr>';
			echo '<td style="white-space:nowrap">' . esc_html( $time ) . '</td>';
			echo '<td>' . esc_html( self::who( $row ) ) . '</td>';
			echo '<td>' . esc_html( $row->source . ' · ' . $row->lang . ( 'model' !== $row->kind ? ' · ' . $row->kind : '' ) ) . '</td>';
			echo '<td>' . esc_html( mb_substr( $row->message, 0, 120 ) ) . '</td>';
			echo '<td>' . esc_html( 'error' === $row->status ? $row->error_code : mb_substr( $row->reply, 0, 120 ) ) . '</td>';
			echo '<td>' . self::flag_badges( $row->flags ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td>' . (int) $row->products . '</td>';
			echo '<td>' . esc_html( number_format( $row->duration_ms / 1000, 1 ) ) . '</td>';
			echo '<td style="white-space:nowrap"><a href="' . esc_url( add_query_arg( 'id', (int) $row->id, $base ) ) . '">تفاصيل</a>';
			if ( '' !== $row->conversation_id ) {
				echo ' · <a href="' . esc_url( add_query_arg( 'conv', $row->conversation_id, $base ) ) . '">المحادثة</a>';
			}
			echo '</td></tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="9">مفيش رسائل.</td></tr>';
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<p>' . paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput
				array(
					'base'    => add_query_arg( 'paged', '%#%' ),
					'format'  => '',
					'current' => $paged,
					'total'   => $pages,
				)
			) . ' (' . (int) $total . ')</p>';
		}
		echo '<p class="description">السجل بيتمسح تلقائي بعد ' . (int) self::RETENTION_DAYS . ' يوم. الباسوردات والأكواد مش بتتسجل.</p></div>';
	}

	private static function render_detail( $row ) {
		$tools = json_decode( (string) $row->tools, true );
		echo '<div style="background:#fff;border:1px solid #c3c4c7;padding:12px;margin:12px 0">';
		echo '<p><b>' . esc_html( get_date_from_gmt( $row->created_at, 'Y-m-d H:i:s' ) ) . '</b> — ' . esc_html( self::who( $row ) ) . ' — ' . esc_html( $row->source . ' · ' . $row->lang . ' · ' . $row->kind ) . ' ' . self::flag_badges( $row->flags ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<p><b>العميل:</b><br>' . nl2br( esc_html( $row->message ) ) . '</p>';
		if ( 'error' === $row->status ) {
			echo '<p style="color:#d63638"><b>خطأ:</b> <code>' . esc_html( $row->error_code ) . '</code></p>';
		}
		echo '<p><b>الرد:</b><br>' . nl2br( esc_html( $row->reply ) ) . '</p>';
		if ( '' !== $row->provider_error ) {
			echo '<p style="color:#d63638"><b>مزوّد الـ AI:</b> <code dir="ltr">' . esc_html( $row->provider_error ) . '</code></p>';
		}
		if ( is_array( $tools ) && $tools ) {
			echo '<table class="widefat" dir="ltr" style="margin:8px 0"><thead><tr><th>tool</th><th>args</th><th>result</th><th>ms</th></tr></thead><tbody>';
			foreach ( $tools as $t ) {
				echo '<tr><td><code>' . esc_html( $t['name'] ) . '</code></td><td><code>' . esc_html( $t['args'] ) . '</code></td><td><code>' . esc_html( wp_json_encode( $t['result'], JSON_UNESCAPED_UNICODE ) ) . '</code></td><td>' . (int) $t['ms'] . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		printf(
			'<p class="description" dir="ltr">id %d · model %s · rounds %d · tokens %d · %d cards · actions %s · %d ms · conversation %s</p>',
			(int) $row->id,
			esc_html( $row->model ),
			(int) $row->rounds,
			(int) $row->tokens,
			(int) $row->products,
			esc_html( '' !== $row->actions ? $row->actions : '-' ),
			(int) $row->duration_ms,
			esc_html( '' !== $row->conversation_id ? $row->conversation_id : '-' )
		);
		echo '</div>';
	}
}
