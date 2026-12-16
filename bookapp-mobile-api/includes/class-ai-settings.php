<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * «AI Setting»: OpenAI / Gemini + Algolia keys, and who may use the AI features.
 * Secrets stay server side and are never printed back or returned by the API.
 */
class BookApp_API_AI_Settings {

	const OPTION = 'bookapp_ai';
	const PAGE   = 'bookapp-ai';

	public static function init() {
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
			add_action( 'admin_post_bookapp_ai_save', array( __CLASS__, 'save' ) );
			add_action( 'admin_post_bookapp_ai_action', array( __CLASS__, 'action' ) );
		}
		add_action( 'init', array( __CLASS__, 'link_flag' ), 1 );
	}

	const LINK_COOKIE = 'bookapp_ai_link';

	/**
	 * Visiting any page with ?ai=true turns the AI on for that browser (cookie),
	 * logged in or not, so the chat and search REST calls pass the gate too.
	 * ?ai=false turns it off again.
	 */
	public static function link_flag() {
		if ( is_admin() || ! isset( $_GET['ai'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$v = strtolower( sanitize_text_field( wp_unslash( $_GET['ai'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! headers_sent() ) {
			if ( in_array( $v, array( 'true', '1' ), true ) ) {
				setcookie( self::LINK_COOKIE, '1', time() + MONTH_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), true );
				$_COOKIE[ self::LINK_COOKIE ] = '1';
			} elseif ( in_array( $v, array( 'false', '0' ), true ) ) {
				setcookie( self::LINK_COOKIE, '', time() - HOUR_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), true );
				unset( $_COOKIE[ self::LINK_COOKIE ] );
			}
		}
		// The response sets a cookie, so it must never be a shared cached page.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'bookapp ai link' );
	}

	public static function has_link_flag() {
		return isset( $_COOKIE[ self::LINK_COOKIE ] ) && '1' === $_COOKIE[ self::LINK_COOKIE ];
	}

	public static function defaults() {
		return array(
			'enabled'        => 1,
			'access'         => 'testers',
			'testers'        => '',
			'complaint_email' => '',
			'chat_log'       => 1,
			'provider'       => 'openai',
			'openai_key'     => '',
			'openai_model'   => 'gpt-4o-mini',
			'gemini_key'     => '',
			'gemini_model'   => 'gemini-2.5-flash',
			'algolia_app_id' => '',
			'algolia_key'    => '',
			'algolia_index'  => 'bookapp_products',
			'google_books_key' => '',
		);
	}

	public static function get() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * The chat model provider in use: url, key and model. Gemini is called through
	 * its OpenAI-compatible endpoint, so both share the same request format.
	 */
	public static function provider() {
		$s = self::get();
		if ( 'gemini' === $s['provider'] ) {
			return array(
				'name'  => 'gemini',
				'label' => 'Gemini',
				'url'   => 'https://generativelanguage.googleapis.com/v1beta/openai/',
				'key'   => $s['gemini_key'],
				'model' => $s['gemini_model'],
			);
		}
		return array(
			'name'  => 'openai',
			'label' => 'OpenAI',
			'url'   => 'https://api.openai.com/v1/',
			'key'   => $s['openai_key'],
			'model' => $s['openai_model'],
		);
	}

	public static function tester_emails() {
		$parts = preg_split( '/[\s,;]+/', strtolower( (string) self::get()['testers'] ) );
		return array_values( array_filter( $parts ) );
	}

	/**
	 * Single gate for every AI feature (website and app).
	 */
	public static function user_has_access( $user_id = null ) {
		$s = self::get();
		if ( empty( $s['enabled'] ) ) {
			return false;
		}
		if ( 'everyone' === $s['access'] ) {
			return true;
		}
		if ( null === $user_id && self::has_link_flag() ) {
			return true;
		}
		$user = get_userdata( null === $user_id ? get_current_user_id() : (int) $user_id );
		return $user && in_array( strtolower( $user->user_email ), self::tester_emails(), true );
	}

	public static function menu() {
		add_menu_page( 'AI Setting', 'AI Setting', 'manage_options', self::PAGE, array( __CLASS__, 'render' ), 'dashicons-superhero', 59 );
	}

	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Forbidden', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'bookapp_ai_save' );

		$in  = isset( $_POST['ai'] ) ? (array) wp_unslash( $_POST['ai'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$old = self::get();
		$new = $old;

		$new['enabled'] = empty( $in['enabled'] ) ? 0 : 1;
		$new['access']  = ( isset( $in['access'] ) && 'everyone' === $in['access'] ) ? 'everyone' : 'testers';
		$new['testers'] = isset( $in['testers'] ) ? sanitize_textarea_field( $in['testers'] ) : '';
		$new['chat_log']        = empty( $in['chat_log'] ) ? 0 : 1;
		$new['complaint_email'] = isset( $in['complaint_email'] ) && is_email( $in['complaint_email'] ) ? sanitize_email( $in['complaint_email'] ) : '';

		$new['provider'] = ( isset( $in['provider'] ) && 'gemini' === $in['provider'] ) ? 'gemini' : 'openai';

		foreach ( array( 'openai_model', 'gemini_model', 'algolia_app_id', 'algolia_index' ) as $key ) {
			$new[ $key ] = isset( $in[ $key ] ) ? preg_replace( '/[^A-Za-z0-9._:-]/', '', (string) $in[ $key ] ) : '';
		}
		foreach ( array( 'openai_model', 'gemini_model' ) as $key ) {
			if ( '' === $new[ $key ] ) {
				$new[ $key ] = self::defaults()[ $key ];
			}
		}
		if ( '' === $new['algolia_index'] ) {
			$new['algolia_index'] = self::defaults()['algolia_index'];
		}

		// Secret fields are write only: empty keeps the stored value.
		foreach ( array( 'openai_key', 'gemini_key', 'algolia_key', 'google_books_key' ) as $key ) {
			$value = isset( $in[ $key ] ) ? trim( sanitize_text_field( $in[ $key ] ) ) : '';
			if ( '' !== $value ) {
				$new[ $key ] = $value;
			}
			if ( ! empty( $in[ 'clear_' . $key ] ) ) {
				$new[ $key ] = '';
			}
		}

		update_option( self::OPTION, $new, false );
		self::redirect( 'تم حفظ الإعدادات.' );
	}

	public static function action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Forbidden', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'bookapp_ai_action' );

		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'reindex' === $do ) {
			$result = BookApp_API_Algolia::start_reindex();
			self::redirect( is_wp_error( $result ) ? $result->get_error_message() : 'بدأت الفهرسة في الخلفية. حدّث الصفحة لمتابعة التقدم.', is_wp_error( $result ) );
		}
		if ( 'enrich' === $do || 'enrich_redo' === $do ) {
			$result = BookApp_API_Enricher::start( 'enrich_redo' === $do );
			self::redirect( is_wp_error( $result ) ? $result->get_error_message() : 'بدأ توليد التاجات في الخلفية. بعد ما يخلص اعمل «فهرسة كل المنتجات».', is_wp_error( $result ) );
		}
		if ( 'enrich_stop' === $do ) {
			BookApp_API_Enricher::stop();
			self::redirect( 'اتوقف توليد التاجات.' );
		}
		if ( 'test_provider' === $do ) {
			$p      = self::provider();
			$result = self::test_provider();
			self::redirect( is_wp_error( $result ) ? $result->get_error_message() : 'الاتصال بـ ' . $p['label'] . ' شغّال والموديل بيرد.', is_wp_error( $result ) );
		}
		self::redirect( '' );
	}

	/** One tiny completion on the selected provider, so key, model and quota are all checked. */
	private static function test_provider() {
		$p = self::provider();
		if ( '' === $p['key'] ) {
			return new WP_Error( 'bookapp_ai_key', 'ادخل توكن ' . $p['label'] . ' واحفظ الأول.' );
		}
		$response = wp_remote_post(
			$p['url'] . 'chat/completions',
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $p['key'],
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'model'    => $p['model'],
						'messages' => array( array( 'role' => 'user', 'content' => 'ping' ) ),
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error( 'bookapp_ai_provider', $p['label'] . ' رد بكود ' . $code . ' — راجع التوكن واسم الموديل والرصيد.' );
		}
		return true;
	}

	private static function redirect( $message, $is_error = false ) {
		set_transient( 'bookapp_ai_notice_' . get_current_user_id(), array( $message, (bool) $is_error ), 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	private static function secret_row( $label, $key, $value ) {
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input type="password" class="regular-text" id="<?php echo esc_attr( $key ); ?>" name="ai[<?php echo esc_attr( $key ); ?>]" value="" autocomplete="new-password" dir="ltr"
					placeholder="<?php echo $value ? esc_attr( 'محفوظ ••••' . substr( $value, -4 ) ) : ''; ?>">
				<?php if ( $value ) : ?>
					<label><input type="checkbox" name="ai[clear_<?php echo esc_attr( $key ); ?>]" value="1"> امسح المحفوظ</label>
				<?php endif; ?>
				<p class="description">سيبه فاضي لو مش عايز تغيّره.</p>
			</td>
		</tr>
		<?php
	}

	private static function text_row( $label, $key, $value, $help = '' ) {
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input type="text" class="regular-text" id="<?php echo esc_attr( $key ); ?>" name="ai[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $value ); ?>" dir="ltr">
				<?php if ( $help ) : ?>
					<p class="description"><?php echo esc_html( $help ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	private static function action_button( $do, $label ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-inline-end:8px">
			<input type="hidden" name="action" value="bookapp_ai_action">
			<input type="hidden" name="do" value="<?php echo esc_attr( $do ); ?>">
			<?php wp_nonce_field( 'bookapp_ai_action' ); ?>
			<button class="button"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s      = self::get();
		$notice = get_transient( 'bookapp_ai_notice_' . get_current_user_id() );
		delete_transient( 'bookapp_ai_notice_' . get_current_user_id() );
		$state = BookApp_API_Algolia::state();
		$query = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		?>
		<div class="wrap" dir="rtl">
			<h1>AI Setting</h1>
			<?php if ( $notice && $notice[0] ) : ?>
				<div class="notice notice-<?php echo $notice[1] ? 'error' : 'success'; ?>"><p><?php echo esc_html( $notice[0] ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="bookapp_ai_save">
				<?php wp_nonce_field( 'bookapp_ai_save' ); ?>

				<h2>الظهور</h2>
				<table class="form-table">
					<tr>
						<th scope="row">تشغيل</th>
						<td><label><input type="checkbox" name="ai[enabled]" value="1" <?php checked( ! empty( $s['enabled'] ) ); ?>> تشغيل مزايا الذكاء الاصطناعي</label></td>
					</tr>
					<tr>
						<th scope="row">متاح لمين</th>
						<td>
							<label><input type="radio" name="ai[access]" value="testers" <?php checked( $s['access'], 'testers' ); ?>> إيميلات التجربة بس</label><br>
							<label><input type="radio" name="ai[access]" value="everyone" <?php checked( $s['access'], 'everyone' ); ?>> الكل</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="testers">إيميلات التجربة</label></th>
						<td><textarea id="testers" name="ai[testers]" rows="3" class="large-text code" dir="ltr"><?php echo esc_textarea( $s['testers'] ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><label for="complaint_email">إيميل الشكاوى</label></th>
						<td><input id="complaint_email" type="email" name="ai[complaint_email]" class="regular-text" dir="ltr" value="<?php echo esc_attr( $s['complaint_email'] ); ?>"><p class="description">الشكاوى من الشات بتظهر في قايمة «الشكاوى» وبتتبعت هنا. لو فاضي بتروح لإيميل مدير الموقع.</p></td>
					</tr>
					<tr>
						<th scope="row">سجل الشات</th>
						<td><label><input type="checkbox" name="ai[chat_log]" value="1" <?php checked( ! empty( $s['chat_log'] ) ); ?>> سجّل كل رسالة ورد (والأدوات والأخطاء) في ملف على السيرفر</label><p class="description">ملف لكل سيشن في <code>wp-content/bookapp-ai-chat-logs/</code>. اللي أقدم من شهر يتمسح. الباسوردات والأكواد مش بتتسجل.</p></td>
					</tr>
				</table>

				<h2>موديل الشات</h2>
				<table class="form-table">
					<tr>
						<th scope="row">المزوّد المستخدم</th>
						<td>
							<label><input type="radio" name="ai[provider]" value="openai" <?php checked( $s['provider'], 'openai' ); ?>> OpenAI (ChatGPT)</label><br>
							<label><input type="radio" name="ai[provider]" value="gemini" <?php checked( $s['provider'], 'gemini' ); ?>> Google Gemini</label>
						</td>
					</tr>
				</table>

				<h2>OpenAI (ChatGPT)</h2>
				<table class="form-table">
					<?php
					self::secret_row( 'التوكن (API Key)', 'openai_key', $s['openai_key'] );
					self::text_row( 'الموديل', 'openai_model', $s['openai_model'] );
					?>
				</table>

				<h2>Google Gemini</h2>
				<table class="form-table">
					<?php
					self::secret_row( 'التوكن (API Key)', 'gemini_key', $s['gemini_key'] );
					self::text_row( 'الموديل', 'gemini_model', $s['gemini_model'], 'مثال: gemini-2.5-flash أو gemini-2.5-pro. أي موديل متاح في Google AI Studio.' );
					?>
				</table>

				<h2>Google Books (تفاصيل الكتب)</h2>
				<p class="description">بيجيب وصف وعدد صفحات وسنة نشر لما العميل يسأل عن تفاصيل كتاب مالوش وصف عندنا، ويخزنها في المتجر.</p>
				<table class="form-table">
					<?php self::secret_row( 'Google Books API Key', 'google_books_key', $s['google_books_key'] ); ?>
				</table>

				<h2>Algolia (البحث)</h2>
				<table class="form-table">
					<?php
					self::text_row( 'Application ID', 'algolia_app_id', $s['algolia_app_id'] );
					self::secret_row( 'Admin API Key', 'algolia_key', $s['algolia_key'] );
					self::text_row( 'اسم الفهرس', 'algolia_index', $s['algolia_index'], 'بيتعمل تلقائيًا ومعاه نسخة _newest للترتيب بالأحدث.' );
					?>
				</table>
				<?php submit_button( 'حفظ' ); ?>
			</form>

			<h2>الأدوات</h2>
			<?php
			self::action_button( 'test_provider', 'اختبار موديل الشات (' . self::provider()['label'] . ')' );
			self::action_button( 'reindex', 'فهرسة كل المنتجات في Algolia' );
			self::action_button( 'enrich', 'توليد تاجات الموضوع للكتب اللي لسه ما اتولدلهاش' );
			self::action_button( 'enrich_redo', 'إعادة توليد التاجات لكل الكتب' );
			self::action_button( 'enrich_stop', 'إيقاف توليد التاجات' );
			$enrich = BookApp_API_Enricher::state();
			$counts = BookApp_API_Enricher::counts();
			?>
			<p>
				التاجات: <?php echo (int) $counts['done']; ?> من <?php echo (int) $counts['total']; ?> منتج.
				<?php if ( ! empty( $enrich['running'] ) ) : ?>
					شغّال دلوقتي (<?php echo (int) $enrich['done']; ?> في التشغيلة دي، <?php echo (int) $enrich['tokens']; ?> توكن).
				<?php endif; ?>
				<?php if ( ! empty( $enrich['error'] ) ) : ?>
					<br><span style="color:#b32d2e">آخر خطأ: <?php echo esc_html( $enrich['error'] ); ?></span>
				<?php endif; ?>
			</p>
			<p>
				<?php if ( ! empty( $state['running'] ) ) : ?>
					الفهرسة شغالة: <?php echo (int) $state['indexed']; ?> منتج لحد دلوقتي.
				<?php elseif ( ! empty( $state['finished'] ) ) : ?>
					آخر فهرسة: <?php echo (int) $state['indexed']; ?> منتج — <?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $state['finished'] ) ); ?>
				<?php else : ?>
					لسه ما اتعملتش فهرسة.
				<?php endif; ?>
				<?php if ( ! empty( $state['error'] ) ) : ?>
					<br><span style="color:#b32d2e">آخر خطأ: <?php echo esc_html( $state['error'] ); ?></span>
				<?php endif; ?>
			</p>

			<h2>تجربة البحث</h2>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<input type="search" name="q" class="regular-text" value="<?php echo esc_attr( $query ); ?>" placeholder="اسم كتاب أو مؤلف">
				<button class="button">بحث</button>
			</form>
			<?php
			if ( '' !== $query ) {
				$result = BookApp_API_Algolia::search( array( 'q' => $query, 'per_page' => 10 ) );
				if ( is_wp_error( $result ) ) {
					echo '<p style="color:#b32d2e">' . esc_html( $result->get_error_message() ) . '</p>';
				} else {
					echo '<p>النتائج: ' . (int) $result['total'] . '</p><ol>';
					foreach ( $result['ids'] as $id ) {
						echo '<li><a href="' . esc_url( get_permalink( $id ) ) . '" target="_blank" rel="noopener">' . esc_html( get_the_title( $id ) ) . '</a></li>';
					}
					echo '</ol>';
				}
			}
			?>
		</div>
		<?php
	}
}
