<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * إشعارات التطبيق — CPT + حقول الأدمن + لوج الأخطاء.
 */
class BookApp_API_Notifications {

	const CPT = 'bookapp_notification';

	const META_STATUS          = '_bookapp_notif_status';
	const META_START_AT        = '_bookapp_notif_start_at';
	const META_TYPE            = '_bookapp_notif_type';
	const META_PUSH_TITLE      = '_bookapp_notif_push_title';
	const META_PUSH_BODY       = '_bookapp_notif_push_body';
	const META_IMAGE           = '_bookapp_notif_image';
	const META_DEEPLINK        = '_bookapp_notif_deeplink';
	const META_FILTER_TYPE     = '_bookapp_notif_filter_type';
	const META_FILTER_IDS      = '_bookapp_notif_filter_ids';
	const META_ATTR_TAX        = '_bookapp_notif_attr_tax';
	const META_ORDER_STATUS    = '_bookapp_notif_order_status';
	const META_ORDER_NOTE      = '_bookapp_notif_order_note';
	const META_ORDER_FROM      = '_bookapp_notif_order_from';
	const META_ORDER_TO        = '_bookapp_notif_order_to';
	const META_ERROR_FILE      = '_bookapp_notif_error_file';
	const META_STATS           = '_bookapp_notif_stats';
	const META_CURSOR          = '_bookapp_notif_cursor';
	const META_TARGET_USER_IDS = '_bookapp_notif_target_user_ids';
	const META_USER_IDS        = '_bookapp_notif_user_ids';

	public static function statuses() {
		return array( 'pending', 'running', 'done', 'failed' );
	}

	public static function types() {
		return array( 'all_users', 'users', 'cart', 'order' );
	}

	public static function filter_types() {
		return array( 'none', 'products', 'category', 'brand', 'attribute' );
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_cpt' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_boxes' ) );
		add_action( 'save_post_' . self::CPT, array( __CLASS__, 'save_meta' ), 10, 2 );
		add_filter( 'manage_' . self::CPT . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . self::CPT . '_posts_custom_column', array( __CLASS__, 'column_content' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_bookapp_notif_error_log', array( __CLASS__, 'download_error_log' ) );
		add_action( 'admin_post_bookapp_notif_reset', array( __CLASS__, 'reset_to_pending' ) );
		add_action( 'wp_ajax_bookapp_notif_term_search', array( __CLASS__, 'ajax_term_search' ) );
		add_action( 'admin_notices', array( __CLASS__, 'run_now_notice' ) );
	}

	public static function register_cpt() {
		register_post_type(
			self::CPT,
			array(
				'labels'              => array(
					'name'               => 'الإشعارات',
					'singular_name'      => 'إشعار',
					'add_new'            => 'إضافة إشعار',
					'add_new_item'       => 'إضافة إشعار جديد',
					'edit_item'          => 'تعديل إشعار',
					'new_item'           => 'إشعار جديد',
					'search_items'       => 'بحث في الإشعارات',
					'not_found'          => 'مفيش إشعارات لسه.',
					'not_found_in_trash' => 'مفيش إشعارات في السلة.',
					'all_items'          => 'الإشعارات',
					'menu_name'          => 'الإشعارات',
				),
				'public'              => false,
				'show_ui'             => true,
				'show_in_menu'        => 'bookapp-app',
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'publicly_queryable'  => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'supports'            => array( 'title' ),
			)
		);
	}

	public static function assets( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || self::CPT !== $screen->post_type ) {
			return;
		}
		wp_enqueue_media();

		$wc_url = function_exists( 'WC' ) ? WC()->plugin_url() : '';
		// WC admin often registers selectWoo without select2.css — always ensure both.
		if ( $wc_url && ! wp_script_is( 'selectWoo', 'registered' ) ) {
			wp_register_script(
				'selectWoo',
				$wc_url . '/assets/js/selectWoo/selectWoo.full.min.js',
				array( 'jquery' ),
				defined( 'WC_VERSION' ) ? WC_VERSION : '1.0.6',
				true
			);
		}
		if ( $wc_url && ! wp_style_is( 'select2', 'registered' ) ) {
			wp_register_style(
				'select2',
				$wc_url . '/assets/css/select2.css',
				array(),
				defined( 'WC_VERSION' ) ? WC_VERSION : '1.0.6'
			);
		}

		$deps = array( 'jquery' );
		if ( wp_script_is( 'selectWoo', 'registered' ) ) {
			wp_enqueue_script( 'selectWoo' );
			$deps[] = 'selectWoo';
		} elseif ( wp_script_is( 'select2', 'registered' ) ) {
			wp_enqueue_script( 'select2' );
			$deps[] = 'select2';
		}
		if ( wp_style_is( 'select2', 'registered' ) ) {
			wp_enqueue_style( 'select2' );
		}

		wp_enqueue_script(
			'bookapp-notifications-admin',
			BOOKAPP_API_URL . 'assets/notifications-admin.js',
			$deps,
			BOOKAPP_API_VERSION,
			true
		);
		wp_localize_script(
			'bookapp-notifications-admin',
			'bookappNotifAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'bookapp_notif_term_search' ),
				'i18n'    => array(
					'placeholder' => 'ابحث أو اختر…',
					'searching'   => 'جاري البحث…',
					'noResults'   => 'مفيش نتائج',
				),
			)
		);
	}

	/**
	 * AJAX: بحث ترمز للكاتيجوري / البراند / attribute (حتى 10 افتراضيًا).
	 */
	public static function ajax_term_search() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => 'Forbidden' ), 403 );
		}
		check_ajax_referer( 'bookapp_notif_term_search', 'nonce' );

		$kind  = sanitize_key( (string) ( $_GET['kind'] ?? $_POST['kind'] ?? '' ) );
		$tax   = sanitize_key( (string) ( $_GET['taxonomy'] ?? $_POST['taxonomy'] ?? '' ) );
		$term  = isset( $_GET['term'] ) ? wp_unslash( (string) $_GET['term'] ) : ( isset( $_POST['term'] ) ? wp_unslash( (string) $_POST['term'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$term  = sanitize_text_field( $term );
		$limit = 10;

		$taxonomy = self::taxonomy_for_filter_kind( $kind, $tax );
		if ( ! $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
			wp_send_json( array( 'results' => array() ) );
		}

		$args = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'number'     => $limit,
			'orderby'    => 'name',
			'order'      => 'ASC',
		);
		if ( '' !== $term ) {
			$args['search'] = $term;
			$args['name__like'] = $term;
			// get_terms supports 'search' which matches name/slug.
			unset( $args['name__like'] );
		}

		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) ) {
			wp_send_json( array( 'results' => array() ) );
		}

		$results = array();
		foreach ( $terms as $t ) {
			$results[] = array(
				'id'   => (int) $t->term_id,
				'text' => $t->name . ' (#' . (int) $t->term_id . ')',
			);
		}
		wp_send_json( array( 'results' => $results ) );
	}

	public static function taxonomy_for_filter_kind( $kind, $attr_tax = '' ) {
		if ( 'category' === $kind ) {
			return 'product_cat';
		}
		if ( 'brand' === $kind ) {
			return 'product_brand';
		}
		if ( 'attribute' === $kind ) {
			$attr_tax = sanitize_key( $attr_tax );
			if ( $attr_tax && 0 === strpos( $attr_tax, 'pa_' ) && taxonomy_exists( $attr_tax ) ) {
				return $attr_tax;
			}
		}
		return '';
	}

	public static function term_option_label( $term_id, $taxonomy ) {
		$term_id = (int) $term_id;
		if ( ! $term_id || ! $taxonomy ) {
			return '';
		}
		$term = get_term( $term_id, $taxonomy );
		if ( ! $term || is_wp_error( $term ) ) {
			return '#' . $term_id;
		}
		return $term->name . ' (#' . $term_id . ')';
	}

	public static function meta_boxes() {
		add_meta_box( 'bookapp_notif_content', 'محتوى الإشعار (عربي)', array( __CLASS__, 'render_content_box' ), self::CPT, 'normal', 'high' );
		add_meta_box( 'bookapp_notif_targeting', 'الاستهداف والجدولة', array( __CLASS__, 'render_targeting_box' ), self::CPT, 'normal', 'high' );
		add_meta_box( 'bookapp_notif_status_box', 'الحالة والتنفيذ', array( __CLASS__, 'render_status_box' ), self::CPT, 'side', 'high' );
	}

	public static function get_meta( $post_id ) {
		$ids_raw = (string) get_post_meta( $post_id, self::META_FILTER_IDS, true );
		$ids     = array_values( array_filter( array_map( 'absint', preg_split( '/[\s,]+/', $ids_raw ) ) ) );
		return array(
			'status'       => self::sanitize_status( get_post_meta( $post_id, self::META_STATUS, true ) ),
			'start_at'     => (string) get_post_meta( $post_id, self::META_START_AT, true ),
			'type'         => self::sanitize_type( get_post_meta( $post_id, self::META_TYPE, true ) ),
			'push_title'   => (string) get_post_meta( $post_id, self::META_PUSH_TITLE, true ),
			'push_body'    => (string) get_post_meta( $post_id, self::META_PUSH_BODY, true ),
			'image'        => (string) get_post_meta( $post_id, self::META_IMAGE, true ),
			'deeplink'     => (string) get_post_meta( $post_id, self::META_DEEPLINK, true ),
			'filter_type'  => self::sanitize_filter_type( get_post_meta( $post_id, self::META_FILTER_TYPE, true ) ),
			'filter_ids'   => $ids,
			'filter_ids_s' => $ids_raw,
			'attr_tax'     => sanitize_key( (string) get_post_meta( $post_id, self::META_ATTR_TAX, true ) ),
			'order_status' => sanitize_key( (string) get_post_meta( $post_id, self::META_ORDER_STATUS, true ) ) ?: 'all',
			'order_note'   => (string) get_post_meta( $post_id, self::META_ORDER_NOTE, true ),
			'order_from'   => (string) get_post_meta( $post_id, self::META_ORDER_FROM, true ),
			'order_to'     => (string) get_post_meta( $post_id, self::META_ORDER_TO, true ),
			'user_ids'     => self::parse_id_list( (string) get_post_meta( $post_id, self::META_USER_IDS, true ) ),
			'user_ids_s'   => (string) get_post_meta( $post_id, self::META_USER_IDS, true ),
			'error_file'   => (string) get_post_meta( $post_id, self::META_ERROR_FILE, true ),
			'stats'        => get_post_meta( $post_id, self::META_STATS, true ),
		);
	}

	public static function sanitize_status( $v ) {
		$v = sanitize_key( (string) $v );
		return in_array( $v, self::statuses(), true ) ? $v : 'pending';
	}

	public static function sanitize_type( $v ) {
		$v = sanitize_key( (string) $v );
		return in_array( $v, self::types(), true ) ? $v : 'all_users';
	}

	public static function sanitize_filter_type( $v ) {
		$v = sanitize_key( (string) $v );
		return in_array( $v, self::filter_types(), true ) ? $v : 'none';
	}

	public static function render_content_box( $post ) {
		wp_nonce_field( 'bookapp_notif_save', 'bookapp_notif_nonce' );
		$m = self::get_meta( $post->ID );
		?>
		<table class="form-table">
			<tr>
				<th><label for="bookapp_notif_push_title">عنوان الإشعار</label></th>
				<td>
					<input type="text" class="large-text" id="bookapp_notif_push_title" name="bookapp_notif[push_title]" value="<?php echo esc_attr( $m['push_title'] ); ?>" required>
					<p class="description">عنوان البوست فوق = اسم داخلي في الأدمن. ده عنوان الإشعار اللي هيظهر لليوزر (عربي).</p>
				</td>
			</tr>
			<tr>
				<th><label for="bookapp_notif_push_body">نص الإشعار</label></th>
				<td><textarea class="large-text" rows="4" id="bookapp_notif_push_body" name="bookapp_notif[push_body]" required><?php echo esc_textarea( $m['push_body'] ); ?></textarea></td>
			</tr>
			<tr>
				<th><label for="bookapp_notif_image">صورة</label></th>
				<td>
					<input type="url" class="large-text" id="bookapp_notif_image" name="bookapp_notif[image]" value="<?php echo esc_attr( $m['image'] ); ?>" placeholder="https://...">
					<p><button type="button" class="button" id="bookapp_notif_pick_image">اختيار من المكتبة</button></p>
				</td>
			</tr>
			<tr>
				<th><label for="bookapp_notif_deeplink">Deep link</label></th>
				<td>
					<input type="text" class="large-text" id="bookapp_notif_deeplink" name="bookapp_notif[deeplink]" value="<?php echo esc_attr( $m['deeplink'] ); ?>" placeholder="bookapp://product/123">
				</td>
			</tr>
		</table>
		<?php
	}

	public static function render_targeting_box( $post ) {
		$m            = self::get_meta( $post->ID );
		$type_labels  = array(
			'all_users' => 'كل اليوزر',
			'users'     => 'يوزرات محددة (IDs)',
			'cart'      => 'سلة (WooCommerce persistent cart)',
			'order'     => 'أوردر',
		);
		$filter_labels = array(
			'none'      => 'بدون فلتر',
			'products'  => 'منتجات (IDs متعددة)',
			'category'  => 'كاتيجوري (ID واحد)',
			'brand'     => 'براند (ID واحد — product_brand)',
			'attribute' => 'Product attribute (taxonomy + term ID)',
		);
		$attrs = function_exists( 'wc_get_attribute_taxonomies' ) ? wc_get_attribute_taxonomies() : array();
		$order_statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
		?>
		<table class="form-table" id="bookapp-notif-targeting">
			<tr>
				<th><label for="bookapp_notif_type">النوع</label></th>
				<td>
					<select id="bookapp_notif_type" name="bookapp_notif[type]">
						<?php foreach ( self::types() as $t ) : ?>
							<option value="<?php echo esc_attr( $t ); ?>" <?php selected( $m['type'], $t ); ?>><?php echo esc_html( $type_labels[ $t ] ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th><label for="bookapp_notif_start_at">وقت البدء</label></th>
				<td>
					<input type="datetime-local" id="bookapp_notif_start_at" name="bookapp_notif[start_at]" value="<?php echo esc_attr( self::to_datetime_local( $m['start_at'] ) ); ?>">
					<p class="description">بتوقيت الموقع (<?php echo esc_html( wp_timezone_string() ); ?>). لو فاضي = فوري بعد الحفظ كـ pending.</p>
				</td>
			</tr>
			<tr class="bookapp-notif-row-users">
				<th><label for="bookapp_notif_user_ids">IDs اليوزرات</label></th>
				<td>
					<input type="text" class="large-text" id="bookapp_notif_user_ids" name="bookapp_notif[user_ids]" value="<?php echo esc_attr( $m['user_ids_s'] ); ?>" placeholder="12, 45, 90">
					<p class="description">أرقام اليوزر مفصولة بفاصلة. الإشعار هيتبعت لليوزرات دول بس، مش لكل اليوزرات.</p>
				</td>
			</tr>
			<tr class="bookapp-notif-row-filter">
				<th><label for="bookapp_notif_filter_type">فلتر المنتجات</label></th>
				<td>
					<select id="bookapp_notif_filter_type" name="bookapp_notif[filter_type]">
						<?php foreach ( self::filter_types() as $f ) : ?>
							<option value="<?php echo esc_attr( $f ); ?>" <?php selected( $m['filter_type'], $f ); ?>><?php echo esc_html( $filter_labels[ $f ] ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description bookapp-notif-hint-cart">سلة بدون فلتر = كل اليوزرز (حتى سلة فاضية). مع فلتر = يوزرز persistent cart اللي عندهم منتجات مطابقة.</p>
				</td>
			</tr>
			<tr class="bookapp-notif-row-ids">
				<th><label for="bookapp_notif_filter_ids">IDs المنتجات</label></th>
				<td>
					<input type="text" class="large-text" id="bookapp_notif_filter_ids" name="bookapp_notif[filter_ids]" value="<?php echo esc_attr( 'products' === $m['filter_type'] ? $m['filter_ids_s'] : '' ); ?>" placeholder="12, 34, 56">
					<p class="description">أكتر من ID مفصولين بفاصلة.</p>
				</td>
			</tr>
			<tr class="bookapp-notif-row-attr">
				<th><label for="bookapp_notif_attr_tax">Attribute taxonomy</label></th>
				<td>
					<select id="bookapp_notif_attr_tax" name="bookapp_notif[attr_tax]">
						<option value="">— اختر —</option>
						<?php foreach ( $attrs as $attr ) : ?>
							<?php
							$tax   = 'pa_' . $attr->attribute_name;
							$label = $attr->attribute_label . ' (' . $tax . ')';
							?>
							<option value="<?php echo esc_attr( $tax ); ?>" <?php selected( $m['attr_tax'], $tax ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description">مثال: pa_writer (مؤلف) أو pa_publisher (ناشر). بعد الاختيار اختَر الـ term من القائمة تحت.</p>
				</td>
			</tr>
			<tr class="bookapp-notif-row-term">
				<th><label for="bookapp_notif_filter_term">اختيار (بحث)</label></th>
				<td>
					<?php
					$selected_term = 0;
					if ( in_array( $m['filter_type'], array( 'category', 'brand', 'attribute' ), true ) && ! empty( $m['filter_ids'][0] ) ) {
						$selected_term = (int) $m['filter_ids'][0];
					}
					$selected_tax = self::taxonomy_for_filter_kind( $m['filter_type'], $m['attr_tax'] );
					$selected_lbl = $selected_term ? self::term_option_label( $selected_term, $selected_tax ) : '';
					?>
					<select id="bookapp_notif_filter_term" name="bookapp_notif[filter_term_id]" class="bookapp-notif-term-select" style="width:100%;max-width:688px" data-placeholder="ابحث أو اختر…">
						<option value=""></option>
						<?php if ( $selected_term ) : ?>
							<option value="<?php echo (int) $selected_term; ?>" selected="selected"><?php echo esc_html( $selected_lbl ); ?></option>
						<?php endif; ?>
					</select>
					<p class="description">كاتيجوري / براند / attribute: اختيار واحد فقط. القائمة بتعرض حتى 10 افتراضيًا، والبحث متاح.</p>
				</td>
			</tr>
			<tr class="bookapp-notif-row-order">
				<th><label for="bookapp_notif_order_status">حالة الأوردر</label></th>
				<td>
					<select id="bookapp_notif_order_status" name="bookapp_notif[order_status]">
						<option value="all" <?php selected( $m['order_status'], 'all' ); ?>>الكل</option>
						<?php foreach ( $order_statuses as $slug => $label ) : ?>
							<?php $key = str_replace( 'wc-', '', $slug ); ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $m['order_status'], $key ); ?>><?php echo esc_html( $label . ' (' . $key . ')' ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr class="bookapp-notif-row-order">
				<th><label for="bookapp_notif_order_note">كلمة في order notes</label></th>
				<td>
					<input type="text" class="large-text" id="bookapp_notif_order_note" name="bookapp_notif[order_note]" value="<?php echo esc_attr( $m['order_note'] ); ?>">
					<p class="description">بحث نصي داخل ملاحظات الأوردر (order notes). فاضي = بدون شرط.</p>
				</td>
			</tr>
			<tr class="bookapp-notif-row-order">
				<th>فترة الأوردرات</th>
				<td>
					<label>من <input type="date" name="bookapp_notif[order_from]" value="<?php echo esc_attr( $m['order_from'] ); ?>"></label>
					&nbsp;
					<label>إلى <input type="date" name="bookapp_notif[order_to]" value="<?php echo esc_attr( $m['order_to'] ); ?>"></label>
					<p class="description">بتوقيت الموقع. فاضي = بدون حد زمني من الجهة دي.</p>
				</td>
			</tr>
		</table>
		<?php
	}

	public static function render_status_box( $post ) {
		$m     = self::get_meta( $post->ID );
		$stats = is_array( $m['stats'] ) ? $m['stats'] : array();
		$labels = array(
			'pending' => 'Pending — في الانتظار',
			'running' => 'Running — جاري الإرسال',
			'done'    => 'Done — اكتمل',
			'failed'  => 'Failed — فشل',
		);
		$fcm_ok = class_exists( 'BookApp_API_FCM' ) && BookApp_API_FCM::is_ready();
		?>
		<p>
			<label for="bookapp_notif_status"><strong>الحالة</strong></label><br>
			<select id="bookapp_notif_status" name="bookapp_notif[status]" <?php disabled( in_array( $m['status'], array( 'running' ), true ) ); ?>>
				<?php foreach ( self::statuses() as $st ) : ?>
					<option value="<?php echo esc_attr( $st ); ?>" <?php selected( $m['status'], $st ); ?>><?php echo esc_html( $labels[ $st ] ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<?php if ( 'running' === $m['status'] ) : ?>
			<input type="hidden" name="bookapp_notif[status]" value="running">
			<p class="description">جاري التنفيذ — مش هتتغيّر الحالة يدويًا لحد ما يخلص.</p>
		<?php endif; ?>
		<p class="description">FCM:
			<?php if ( $fcm_ok ) : ?>
				<span style="color:#008a20">جاهز</span>
			<?php else : ?>
				<span style="color:#b32d2e">غير مضبوط</span> — <a href="<?php echo esc_url( admin_url( 'admin.php?page=bookapp-fcm' ) ); ?>">إعدادات FCM</a>
			<?php endif; ?>
		</p>
		<?php if ( $post->ID && in_array( $m['status'], array( 'pending', 'running' ), true ) ) : ?>
			<p>
				<button type="submit" class="button button-primary" name="bookapp_notif_run_now" value="1" onclick="return confirm('هيبدأ الإرسال دلوقتي لكل المستهدفين، من غير انتظار الكورون. متأكد؟');">تنفيذ الآن</button>
			</p>
			<p class="description">بيحفظ التغييرات ويبعت فورًا. وقت البدء المستقبلي بيتتجاهل. لو الإشعار لسه مسودة، هيتنشر الأول.</p>
		<?php endif; ?>
		<?php if ( $stats ) : ?>
			<ul style="margin:8px 0;padding-left:18px">
				<li>مستهدفين: <?php echo (int) ( $stats['targeted'] ?? 0 ); ?></li>
				<li>اتبعت: <?php echo (int) ( $stats['sent'] ?? 0 ); ?></li>
				<li>فشل أجهزة: <?php echo (int) ( $stats['failed_tokens'] ?? 0 ); ?></li>
				<li>من غير توكن: <?php echo (int) ( $stats['skipped_no_token'] ?? 0 ); ?></li>
			</ul>
		<?php endif; ?>
		<?php if ( ! empty( $m['error_file'] ) && file_exists( $m['error_file'] ) ) : ?>
			<p>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bookapp_notif_error_log&post_id=' . (int) $post->ID ), 'bookapp_notif_log_' . (int) $post->ID ) ); ?>">تحميل لوج الأخطاء</a>
			</p>
		<?php endif; ?>
		<?php if ( in_array( $m['status'], array( 'done', 'failed' ), true ) ) : ?>
			<p>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bookapp_notif_reset&post_id=' . (int) $post->ID ), 'bookapp_notif_reset_' . (int) $post->ID ) ); ?>" onclick="return confirm('إعادة الإشعار لـ pending؟');">إعادة لـ pending</a>
			</p>
		<?php endif; ?>
		<p class="description">من غير الزرار، الكورون (Action Scheduler) كل 5 دقايق. لازم الحالة pending ووقت البدء عدّى.</p>
		<?php
	}

	public static function save_meta( $post_id, $post ) {
		if ( empty( $_POST['bookapp_notif_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bookapp_notif_nonce'] ) ), 'bookapp_notif_save' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$in     = isset( $_POST['bookapp_notif'] ) && is_array( $_POST['bookapp_notif'] ) ? wp_unslash( $_POST['bookapp_notif'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$current = self::sanitize_status( get_post_meta( $post_id, self::META_STATUS, true ) );

		$type        = self::sanitize_type( $in['type'] ?? 'all_users' );
		$filter_type = self::sanitize_filter_type( $in['filter_type'] ?? 'none' );
		if ( in_array( $type, array( 'all_users', 'users' ), true ) ) {
			$filter_type = 'none';
		}

		$ids_raw = '';
		$ids     = array();
		if ( 'products' === $filter_type ) {
			$ids_raw = isset( $in['filter_ids'] ) ? (string) $in['filter_ids'] : '';
			$ids     = array_values( array_filter( array_map( 'absint', preg_split( '/[\s,]+/', $ids_raw ) ) ) );
		} elseif ( in_array( $filter_type, array( 'category', 'brand', 'attribute' ), true ) ) {
			$term_id = isset( $in['filter_term_id'] ) ? absint( $in['filter_term_id'] ) : 0;
			if ( $term_id ) {
				$ids = array( $term_id );
			}
		}
		$ids_s = implode( ', ', $ids );

		$attr_tax = sanitize_key( $in['attr_tax'] ?? '' );
		if ( $attr_tax && 0 !== strpos( $attr_tax, 'pa_' ) ) {
			$attr_tax = '';
		}

		$start_at = self::from_datetime_local( isset( $in['start_at'] ) ? (string) $in['start_at'] : '' );
		if ( '' === $start_at ) {
			$start_at = current_time( 'mysql' );
		}

		$status = self::sanitize_status( $in['status'] ?? 'pending' );
		if ( 'running' === $current ) {
			$status = 'running';
		}

		update_post_meta( $post_id, self::META_TYPE, $type );
		update_post_meta( $post_id, self::META_FILTER_TYPE, $filter_type );
		update_post_meta( $post_id, self::META_FILTER_IDS, $ids_s );
		update_post_meta( $post_id, self::META_ATTR_TAX, $attr_tax );
		update_post_meta( $post_id, self::META_PUSH_TITLE, sanitize_text_field( $in['push_title'] ?? '' ) );
		update_post_meta( $post_id, self::META_PUSH_BODY, sanitize_textarea_field( $in['push_body'] ?? '' ) );
		update_post_meta( $post_id, self::META_IMAGE, esc_url_raw( $in['image'] ?? '' ) );
		update_post_meta( $post_id, self::META_DEEPLINK, sanitize_text_field( $in['deeplink'] ?? '' ) );
		update_post_meta( $post_id, self::META_START_AT, $start_at );
		update_post_meta( $post_id, self::META_ORDER_STATUS, sanitize_key( $in['order_status'] ?? 'all' ) ?: 'all' );
		update_post_meta( $post_id, self::META_ORDER_NOTE, sanitize_text_field( $in['order_note'] ?? '' ) );
		update_post_meta( $post_id, self::META_ORDER_FROM, self::sanitize_date( $in['order_from'] ?? '' ) );
		update_post_meta( $post_id, self::META_ORDER_TO, self::sanitize_date( $in['order_to'] ?? '' ) );

		$user_ids_s = '';
		if ( 'users' === $type ) {
			$user_ids_s = implode( ', ', self::parse_id_list( $in['user_ids'] ?? '' ) );
		}
		update_post_meta( $post_id, self::META_USER_IDS, $user_ids_s );

		if ( 'running' !== $current ) {
			update_post_meta( $post_id, self::META_STATUS, $status );
		}

		if ( empty( $_POST['bookapp_notif_run_now'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}

		update_post_meta( $post_id, self::META_START_AT, current_time( 'mysql' ) );
		if ( 'running' !== $current ) {
			update_post_meta( $post_id, self::META_STATUS, 'pending' );
		}

		if ( 'publish' !== get_post_status( $post_id ) ) {
			remove_action( 'save_post_' . self::CPT, array( __CLASS__, 'save_meta' ), 10 );
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'publish',
				)
			);
			add_action( 'save_post_' . self::CPT, array( __CLASS__, 'save_meta' ), 10, 2 );
		}

		$result = BookApp_API_Notification_Runner::run_now( $post_id );
		$stats  = get_post_meta( $post_id, self::META_STATS, true );
		$stats  = is_array( $stats ) ? $stats : array();
		$sent   = (int) ( $stats['sent'] ?? 0 );
		$aimed  = (int) ( $stats['targeted'] ?? 0 );

		if ( is_wp_error( $result ) ) {
			$notice = array(
				'ok'      => false,
				'message' => $result->get_error_message(),
			);
		} elseif ( 'done' === $result ) {
			$notice = array(
				'ok'      => true,
				'message' => sprintf( 'الإشعار اتنفّذ دلوقتي. مستهدفين: %d — اتبعت: %d.', $aimed, $sent ),
			);
		} elseif ( 'failed' === $result ) {
			$notice = array(
				'ok'      => false,
				'message' => sprintf( 'الإرسال فشل. مستهدفين: %d — اتبعت: %d. حمّل لوج الأخطاء من الصندوق.', $aimed, $sent ),
			);
		} else {
			$notice = array(
				'ok'      => true,
				'message' => sprintf( 'الإرسال بدأ. مستهدفين: %d — اتبعت لحد دلوقتي: %d. الباقي هيكمل في الخلفية.', $aimed, $sent ),
			);
		}
		set_transient( 'bookapp_notif_run_notice_' . (int) $post_id, $notice, 2 * MINUTE_IN_SECONDS );
	}

	public static function run_now_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || self::CPT !== $screen->post_type || 'post' !== $screen->base ) {
			return;
		}
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $post_id ) {
			return;
		}
		$notice = get_transient( 'bookapp_notif_run_notice_' . $post_id );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}
		delete_transient( 'bookapp_notif_run_notice_' . $post_id );
		$class = ! empty( $notice['ok'] ) ? 'notice-success' : 'notice-error';
		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $notice['message'] ) . '</p></div>';
	}

	public static function columns( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out['bookapp_notif_status'] = 'الحالة';
				$out['bookapp_notif_type']   = 'النوع';
				$out['bookapp_notif_start']  = 'البدء';
			}
		}
		return $out;
	}

	public static function column_content( $column, $post_id ) {
		$m = self::get_meta( $post_id );
		if ( 'bookapp_notif_status' === $column ) {
			echo esc_html( $m['status'] );
		} elseif ( 'bookapp_notif_type' === $column ) {
			echo esc_html( $m['type'] );
		} elseif ( 'bookapp_notif_start' === $column ) {
			echo esc_html( $m['start_at'] ? $m['start_at'] : '—' );
		}
	}

	public static function download_error_log() {
		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( 'Forbidden' );
		}
		check_admin_referer( 'bookapp_notif_log_' . $post_id );
		$file = (string) get_post_meta( $post_id, self::META_ERROR_FILE, true );
		if ( ! $file || ! file_exists( $file ) ) {
			wp_die( 'Log not found.' );
		}
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="notification-' . $post_id . '-errors.log"' );
		header( 'Content-Length: ' . filesize( $file ) );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	public static function reset_to_pending() {
		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( 'Forbidden' );
		}
		check_admin_referer( 'bookapp_notif_reset_' . $post_id );
		$status = self::sanitize_status( get_post_meta( $post_id, self::META_STATUS, true ) );
		if ( in_array( $status, array( 'done', 'failed' ), true ) ) {
			update_post_meta( $post_id, self::META_STATUS, 'pending' );
			delete_post_meta( $post_id, self::META_CURSOR );
			delete_post_meta( $post_id, self::META_TARGET_USER_IDS );
			delete_post_meta( $post_id, self::META_STATS );
			$file = (string) get_post_meta( $post_id, self::META_ERROR_FILE, true );
			if ( $file && file_exists( $file ) ) {
				wp_delete_file( $file );
			}
			delete_post_meta( $post_id, self::META_ERROR_FILE );
		}
		wp_safe_redirect( get_edit_post_link( $post_id, 'raw' ) );
		exit;
	}

	public static function to_datetime_local( $mysql ) {
		$mysql = trim( (string) $mysql );
		if ( '' === $mysql ) {
			return '';
		}
		$ts = strtotime( $mysql );
		if ( ! $ts ) {
			return '';
		}
		return wp_date( 'Y-m-d\TH:i', $ts );
	}

	public static function from_datetime_local( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		$value = str_replace( 'T', ' ', $value );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value ) ) {
			$value .= ':00';
		}
		$tz = wp_timezone();
		try {
			$dt = date_create( $value, $tz );
		} catch ( Exception $e ) {
			return '';
		}
		if ( ! $dt ) {
			return '';
		}
		return $dt->format( 'Y-m-d H:i:s' );
	}

	/**
	 * @param string $raw Comma / whitespace separated IDs.
	 * @return int[]
	 */
	public static function parse_id_list( $raw ) {
		$raw = (string) $raw;
		if ( '' === trim( $raw ) ) {
			return array();
		}
		return array_values( array_unique( array_filter( array_map( 'absint', preg_split( '/[\s,]+/', $raw ) ) ) ) );
	}

	public static function sanitize_date( $value ) {
		$value = trim( (string) $value );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return $value;
		}
		return '';
	}

	public static function error_log_path( $post_id ) {
		$upload = wp_upload_dir();
		$dir    = trailingslashit( $upload['basedir'] ) . 'bookapp-notifications';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			file_put_contents( $dir . '/index.php', "<?php\n// Silence.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return $dir . '/notification-' . (int) $post_id . '-errors.log';
	}
}
