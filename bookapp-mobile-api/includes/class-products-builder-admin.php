<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * صفحة Product Builder — إدارة شاشة المنتجات (bookapp/v2/product-layout).
 * الأنواع المسموحة: products_section + recently_viewed_products.
 * بتخزن في option منفصل (bookapp_products_components) ولا تلمس الهوم.
 * بتعيد استخدام نفس home-builder.js / home-builder.css بتوع الهوم بيلدر.
 */
class BookApp_API_Products_Builder_Admin {

	private static $hook = '';

	public static function init() {
		// أولوية 21 عشان يظهر تحت Home Builder (أولويته 20) مباشرة في المنيو.
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 21 );
		add_action( 'admin_init', array( __CLASS__, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function menu() {
		self::$hook = add_submenu_page(
			'bookapp-app',
			'Product Builder — شاشة المنتجات',
			'Product Builder',
			'manage_options',
			'bookapp-products-builder',
			array( __CLASS__, 'render' )
		);
	}

	public static function assets( $hook ) {
		if ( $hook !== self::$hook ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_style( 'bookapp-admin', BOOKAPP_API_URL . 'assets/admin.css', array( 'wp-color-picker' ), BOOKAPP_API_VERSION );
		wp_enqueue_style( 'bookapp-home-builder', BOOKAPP_API_URL . 'assets/home-builder.css', array( 'bookapp-admin' ), BOOKAPP_API_VERSION );
		BookApp_API_Admin_Picker::enqueue();
		wp_enqueue_script( 'bookapp-admin', BOOKAPP_API_URL . 'assets/admin.js', array( 'jquery', 'wp-color-picker' ), BOOKAPP_API_VERSION, true );
		wp_enqueue_script( 'bookapp-home-builder', BOOKAPP_API_URL . 'assets/home-builder.js', array( 'jquery', 'jquery-ui-sortable', 'bookapp-admin-picker' ), BOOKAPP_API_VERSION, true );
	}

	private static function labels() {
		return array(
			'types'   => array(
				'products_section'         => 'سلايدر منتجات (products_section)',
				'recently_viewed_products' => 'آخر المنتجات المشاهدة (recently_viewed_products)',
			),
			'sources' => array(
				'all'       => 'كل المنتجات (all)',
				'sale'      => 'المخفّض (sale)',
				'featured'  => 'المميز (featured)',
				'category'  => 'تصنيف (category)',
				'tag'       => 'وسم (tag)',
				'brand'     => 'براند (brand)',
				'author'    => 'مؤلف (author)',
				'publisher' => 'دار نشر (publisher)',
				'product'   => 'منتج واحد (product)',
			),
			'sorts'   => array(
				'newest'            => 'الأحدث (newest)',
				'oldest'            => 'الأقدم (oldest)',
				'best_selling'      => 'الأكثر مبيعًا (best_selling)',
				'price_low_to_high' => 'السعر من الأقل (price_low_to_high)',
				'price_high_to_low' => 'السعر من الأعلى (price_high_to_low)',
			),
		);
	}

	public static function save() {
		if ( empty( $_POST['bookapp_products_builder_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bookapp_products_builder_nonce'] ) ), 'bookapp_products_builder_save' ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$in         = isset( $_POST['components'] ) && is_array( $_POST['components'] ) ? wp_unslash( $_POST['components'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$components = array();

		foreach ( $in as $row ) {
			if ( ! is_array( $row ) || empty( $row['type'] ) ) {
				continue;
			}
			$type = sanitize_key( $row['type'] );
			if ( ! in_array( $type, BookApp_API_Products_Builder::types(), true ) ) {
				continue;
			}
			$components[] = array(
				'type'    => $type,
				'enabled' => empty( $row['enabled'] ) ? 0 : 1,
				'data'    => self::sanitize_data( $type, $row ),
			);
		}

		update_option( BookApp_API_Products_Builder::OPTION, $components, false );
		if ( class_exists( 'BookApp_API_Response_Cache' ) ) {
			BookApp_API_Response_Cache::flush_all();
		}
		add_settings_error( 'bookapp_products_builder', 'saved', 'تم حفظ شاشة المنتجات. جرّب <code>GET /wp-json/bookapp/v2/product-layout</code> — ولو الرد قديم امسح الكاش.', 'updated' );
	}

	private static function sanitize_data( $type, $row ) {
		$data = array(
			'title'         => array(
				'ar' => sanitize_text_field( $row['title_ar'] ?? '' ),
				'en' => sanitize_text_field( $row['title_en'] ?? '' ),
			),
			'button'        => array(
				'ar' => sanitize_text_field( $row['button_ar'] ?? '' ),
				'en' => sanitize_text_field( $row['button_en'] ?? '' ),
			),
			'action_type'   => self::valid( $row['action_type'] ?? 'all', BookApp_API_Home_V2::product_sources(), 'all' ),
			'action_target' => preg_replace( '/\D/', '', (string) ( $row['action_target'] ?? '' ) ),
			'limit'         => max( 1, min( 24, absint( $row['limit'] ?? 10 ) ) ),
		);

		// sort_by موجود في سيكشن المنتجات بس — مش في «آخر المنتجات المشاهدة».
		if ( 'products_section' === $type ) {
			$data['sort_by'] = self::valid( $row['sort_by'] ?? 'newest', BookApp_API_Home_V2::sorts(), 'newest' );
		}

		return $data;
	}

	private static function valid( $value, $allowed, $fallback ) {
		$value = sanitize_key( (string) $value );
		return in_array( $value, $allowed, true ) ? $value : $fallback;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		settings_errors( 'bookapp_products_builder' );

		$saved      = get_option( BookApp_API_Products_Builder::OPTION, null );
		$components = is_array( $saved ) ? $saved : BookApp_API_Products_Builder::defaults();
		$labels     = self::labels();
		?>
		<div class="wrap bookapp-admin bookapp-builder">
			<h1>Product Builder — شاشة المنتجات</h1>
			<p>
				شاشة سيكشنات منتجات — نفس فكرة الهوم بيلدر: أضف، رتّب بالسحب من المقبض، فعّل/عطّل، أو امسح. التطبيق بيقرأ
				<code>GET <?php echo esc_html( rest_url( 'bookapp/v2/product-layout' ) ); ?>?lang=ar</code>
				— <a href="<?php echo esc_url( rest_url( 'bookapp/v2/product-layout' ) . '?lang=ar' ); ?>" target="_blank">شوف الرد الحالي</a>.
				الهوم بيلدر مستقل تمامًا ومش بيتأثر بالصفحة دي.
			</p>
			<?php if ( ! is_array( $saved ) ) : ?>
				<div class="notice notice-info"><p>دي سيكشنات افتراضية للبداية — أول ضغطة «حفظ» بتثبتها وتقدر تعدل براحتك.</p></div>
			<?php endif; ?>

			<form method="post">
				<?php wp_nonce_field( 'bookapp_products_builder_save', 'bookapp_products_builder_nonce' ); ?>

				<div id="bookapp-components" data-next-index="<?php echo (int) count( $components ); ?>">
					<?php
					foreach ( $components as $i => $component ) {
						$type = isset( $component['type'] ) ? $component['type'] : 'products_section';
						if ( ! isset( $labels['types'][ $type ] ) ) {
							continue;
						}
						self::render_row( $i, $type, isset( $component['data'] ) ? $component['data'] : array(), ! isset( $component['enabled'] ) || $component['enabled'] );
					}
					?>
				</div>

				<div class="bookapp-builder-add">
					<select id="bookapp-comp-type">
						<?php foreach ( $labels['types'] as $type => $label ) : ?>
							<option value="<?php echo esc_attr( $type ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="button" class="button button-secondary" id="bookapp-add-component">+ إضافة كومبوننت</button>
				</div>

				<?php submit_button( 'حفظ شاشة المنتجات' ); ?>
			</form>

			<?php foreach ( array_keys( $labels['types'] ) as $type ) : ?>
				<script type="text/html" id="tmpl-bookapp-comp-<?php echo esc_attr( $type ); ?>">
					<?php self::render_row( '__i__', $type, array(), true ); ?>
				</script>
			<?php endforeach; ?>
		</div>
		<?php
	}

	private static function render_row( $i, $type, $data, $enabled ) {
		$labels = self::labels();
		$name   = 'components[' . $i . ']';
		$title  = isset( $data['title'] ) ? BookApp_API_Helpers::i18n( $data['title'], 'ar' ) : '';
		?>
		<div class="bookapp-comp<?php echo $enabled ? '' : ' bookapp-comp-disabled'; ?>">
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>[type]" value="<?php echo esc_attr( $type ); ?>">
			<div class="bookapp-comp-header">
				<span class="bookapp-comp-handle dashicons dashicons-move" title="اسحب لإعادة الترتيب"></span>
				<strong><?php echo esc_html( $labels['types'][ $type ] ); ?></strong>
				<span class="bookapp-comp-title"><?php echo esc_html( mb_substr( (string) $title, 0, 60 ) ); ?></span>
				<span class="bookapp-comp-actions">
					<label class="bookapp-comp-enabled">
						<input type="hidden" name="<?php echo esc_attr( $name ); ?>[enabled]" value="0">
						<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[enabled]" value="1" <?php checked( $enabled ); ?>> ظاهر
					</label>
					<button type="button" class="button-link bookapp-comp-toggle">فتح/قفل</button>
					<button type="button" class="button-link-delete bookapp-comp-remove">مسح</button>
				</span>
			</div>
			<div class="bookapp-comp-body">
				<?php
				self::field_text( $name . '[title_ar]', 'العنوان عربي', $data['title']['ar'] ?? '' );
				self::field_text( $name . '[title_en]', 'العنوان إنجليزي', $data['title']['en'] ?? '' );
				self::field_text( $name . '[button_ar]', 'نص الزرار عربي', $data['button']['ar'] ?? '' );
				self::field_text( $name . '[button_en]', 'نص الزرار إنجليزي', $data['button']['en'] ?? '' );
				if ( 'products_section' === $type ) {
					self::field_select( $name . '[sort_by]', 'الترتيب (sort_by)', $labels['sorts'], $data['sort_by'] ?? 'newest' );
				}
				self::field_select( $name . '[action_type]', 'المصدر (action_type)', $labels['sources'], $data['action_type'] ?? 'all' );
				BookApp_API_Admin_Picker::render_action_target_field( $name . '[action_target]', $data['action_type'] ?? 'all', $data['action_target'] ?? '', 'source' );
				$limit_hint = ( 'recently_viewed_products' === $type )
					? 'من 1 لـ 24. الـ API بيرجّع الكونفيج بس — الأب بيجيب آخر المنتجات المشاهدة عنده.'
					: 'من 1 لـ 24.';
				self::field_number( $name . '[limit]', 'عدد المنتجات', $data['limit'] ?? 10, $limit_hint );
				?>
			</div>
		</div>
		<?php
	}

	private static function field_text( $name, $label, $value, $hint = '' ) {
		?>
		<p class="bookapp-field">
			<label><?php echo esc_html( $label ); ?></label>
			<input type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
			<?php if ( $hint ) : ?><span class="description"><?php echo esc_html( $hint ); ?></span><?php endif; ?>
		</p>
		<?php
	}

	private static function field_number( $name, $label, $value, $hint = '' ) {
		?>
		<p class="bookapp-field">
			<label><?php echo esc_html( $label ); ?></label>
			<input type="number" min="0" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
			<?php if ( $hint ) : ?><span class="description"><?php echo esc_html( $hint ); ?></span><?php endif; ?>
		</p>
		<?php
	}

	private static function field_select( $name, $label, $options, $current ) {
		?>
		<p class="bookapp-field">
			<label><?php echo esc_html( $label ); ?></label>
			<select name="<?php echo esc_attr( $name ); ?>">
				<?php foreach ( $options as $value => $text ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( (string) $current, (string) $value ); ?>><?php echo esc_html( $text ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<?php
	}
}
