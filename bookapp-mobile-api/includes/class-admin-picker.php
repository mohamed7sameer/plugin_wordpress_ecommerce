<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Select2 pickers مشتركة لأدمن BookApp (Home/Product Builder + غيرها).
 */
class BookApp_API_Admin_Picker {

	public static function init() {
		add_action( 'wp_ajax_bookapp_admin_term_search', array( __CLASS__, 'ajax_term_search' ) );
		add_action( 'wp_ajax_bookapp_admin_product_search', array( __CLASS__, 'ajax_product_search' ) );
	}

	public static function enqueue() {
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
		}
		if ( wp_style_is( 'select2', 'registered' ) ) {
			wp_enqueue_style( 'select2' );
		}

		wp_enqueue_script(
			'bookapp-admin-picker',
			BOOKAPP_API_URL . 'assets/admin-picker.js',
			$deps,
			BOOKAPP_API_VERSION,
			true
		);
		wp_localize_script(
			'bookapp-admin-picker',
			'bookappAdminPicker',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'bookapp_admin_picker' ),
				'i18n'    => array(
					'placeholder' => 'ابحث أو اختر…',
					'searching'   => 'جاري البحث…',
					'noResults'   => 'مفيش نتائج',
				),
			)
		);
	}

	public static function taxonomy_for_kind( $kind ) {
		$map = array(
			'category'  => 'product_cat',
			'tag'       => 'product_tag',
			'author'    => 'pa_writer',
			'publisher' => 'pa_publisher',
			'brand'     => 'product_brand',
		);
		$kind = sanitize_key( (string) $kind );
		return isset( $map[ $kind ] ) ? $map[ $kind ] : '';
	}

	public static function label_for_target( $kind, $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( 'product' === $kind ) {
			$product = wc_get_product( absint( $value ) );
			if ( $product ) {
				return $product->get_name() . ' (#' . $product->get_id() . ')';
			}
			return '#' . absint( $value );
		}
		$tax = self::taxonomy_for_kind( $kind );
		if ( ! $tax ) {
			return $value;
		}
		$term = get_term( absint( $value ), $tax );
		if ( $term && ! is_wp_error( $term ) ) {
			return $term->name . ' (#' . (int) $term->term_id . ')';
		}
		return '#' . absint( $value );
	}

	/**
	 * حقل actionTarget: Select2 للـ ID، أو نص للرابط، أو مخفي لـ all/sale/featured/فارغ.
	 *
	 * @param string $name  اسم الحقل في الفورم.
	 * @param string $action_type القيمة الحالية لـ action_type.
	 * @param string $value قيمة action_target الحالية.
	 * @param string $mode  nav = فيها url وبدون أكشن | source = فيها all/sale/featured.
	 */
	public static function render_action_target_field( $name, $action_type, $value, $mode = 'source' ) {
		$action_type = (string) $action_type;
		$value       = (string) $value;
		$is_url      = ( 'url' === $action_type );
		$needs_id    = in_array( $action_type, array( 'category', 'tag', 'brand', 'product', 'author', 'publisher' ), true );
		$label       = $needs_id ? self::label_for_target( $action_type, $value ) : '';
		?>
		<p class="bookapp-field bookapp-action-target-wrap" data-mode="<?php echo esc_attr( $mode ); ?>">
			<label>actionTarget</label>
			<select
				class="bookapp-action-target-select"
				data-field-name="<?php echo esc_attr( $name ); ?>"
				style="width:100%;max-width:480px;<?php echo $needs_id ? '' : 'display:none;'; ?>"
				<?php echo $needs_id ? 'name="' . esc_attr( $name ) . '"' : 'disabled="disabled"'; ?>
			>
				<option value=""></option>
				<?php if ( $needs_id && '' !== $value ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" selected="selected"><?php echo esc_html( $label ); ?></option>
				<?php endif; ?>
			</select>
			<input
				type="text"
				class="regular-text bookapp-action-target-url"
				data-field-name="<?php echo esc_attr( $name ); ?>"
				value="<?php echo esc_attr( $is_url ? $value : '' ); ?>"
				placeholder="https://..."
				style="<?php echo $is_url ? '' : 'display:none;'; ?>"
				<?php echo $is_url ? 'name="' . esc_attr( $name ) . '"' : 'disabled="disabled"'; ?>
			>
			<span class="description bookapp-action-target-hint">
				<?php if ( $is_url ) : ?>
					الرابط الكامل لما actionType = url.
				<?php elseif ( $needs_id ) : ?>
					ابحث واختر عنصر واحد (حتى 10 افتراضيًا قبل البحث).
				<?php else : ?>
					مش مطلوب مع المصدر الحالي.
				<?php endif; ?>
			</span>
		</p>
		<?php
	}

	public static function ajax_term_search() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => 'Forbidden' ), 403 );
		}
		check_ajax_referer( 'bookapp_admin_picker', 'nonce' );

		$kind = sanitize_key( (string) ( $_REQUEST['kind'] ?? '' ) );
		$tax  = self::taxonomy_for_kind( $kind );
		if ( ! $tax && ! empty( $_REQUEST['taxonomy'] ) ) {
			$tax = sanitize_key( (string) wp_unslash( $_REQUEST['taxonomy'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		if ( ! $tax || ! taxonomy_exists( $tax ) ) {
			wp_send_json( array( 'results' => array() ) );
		}

		$search = isset( $_REQUEST['term'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['term'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$args   = array(
			'taxonomy'   => $tax,
			'hide_empty' => false,
			'number'     => 10,
			'orderby'    => 'name',
			'order'      => 'ASC',
		);
		if ( '' !== $search ) {
			$args['search'] = $search;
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

	public static function ajax_product_search() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => 'Forbidden' ), 403 );
		}
		check_ajax_referer( 'bookapp_admin_picker', 'nonce' );

		$search = isset( $_REQUEST['term'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['term'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$args   = array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => 10,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'fields'         => 'ids',
		);
		if ( '' !== $search ) {
			if ( ctype_digit( $search ) ) {
				$args['post__in'] = array( absint( $search ) );
			} else {
				$args['s'] = $search;
			}
		}

		$q       = new WP_Query( $args );
		$results = array();
		foreach ( (array) $q->posts as $pid ) {
			$product = wc_get_product( $pid );
			if ( ! $product ) {
				continue;
			}
			$results[] = array(
				'id'   => (int) $pid,
				'text' => $product->get_name() . ' (#' . (int) $pid . ')',
			);
		}
		wp_send_json( array( 'results' => $results ) );
	}
}
