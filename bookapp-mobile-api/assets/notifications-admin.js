(function ($) {
	var $termSelect = null;
	var selectInited = false;

	function cfg() {
		return window.bookappNotifAdmin || {};
	}

	function syncNotifUI() {
		var type = $('#bookapp_notif_type').val() || 'all_users';
		var filter = $('#bookapp_notif_filter_type').val() || 'none';
		var showFilter = type === 'cart' || type === 'order';
		var showProductIds = showFilter && filter === 'products';
		var showTerm = showFilter && (filter === 'category' || filter === 'brand' || filter === 'attribute');
		var showAttr = showFilter && filter === 'attribute';
		var showOrder = type === 'order';

		$('.bookapp-notif-row-users').toggle(type === 'users');
		$('.bookapp-notif-row-filter').toggle(showFilter);
		$('.bookapp-notif-row-ids').toggle(showProductIds);
		$('.bookapp-notif-row-attr').toggle(showAttr);
		$('.bookapp-notif-row-term').toggle(showTerm);
		$('.bookapp-notif-row-order').toggle(showOrder);
		$('.bookapp-notif-hint-cart').toggle(type === 'cart');

		if (showTerm) {
			ensureTermSelect();
			refreshTermSelect(false);
		}
	}

	function selectLib() {
		if ($.fn.selectWoo) {
			return 'selectWoo';
		}
		if ($.fn.select2) {
			return 'select2';
		}
		return null;
	}

	function destroyTermSelect() {
		if (!$termSelect || !selectInited) {
			return;
		}
		var lib = selectLib();
		if (lib && $termSelect.data('select2')) {
			$termSelect[lib]('destroy');
		}
		selectInited = false;
	}

	function currentKind() {
		return $('#bookapp_notif_filter_type').val() || '';
	}

	function currentTaxonomy() {
		var kind = currentKind();
		if (kind === 'category') {
			return 'product_cat';
		}
		if (kind === 'brand') {
			return 'product_brand';
		}
		if (kind === 'attribute') {
			return $('#bookapp_notif_attr_tax').val() || '';
		}
		return '';
	}

	function ensureTermSelect() {
		$termSelect = $('#bookapp_notif_filter_term');
		if (!$termSelect.length) {
			return;
		}
		var lib = selectLib();
		if (!lib) {
			return;
		}
		if (selectInited) {
			return;
		}

		var i18n = cfg().i18n || {};
		$termSelect[lib]({
			width: '100%',
			allowClear: true,
			placeholder: i18n.placeholder || 'ابحث أو اختر…',
			minimumInputLength: 0,
			ajax: {
				url: cfg().ajaxUrl,
				dataType: 'json',
				delay: 250,
				data: function (params) {
					return {
						action: 'bookapp_notif_term_search',
						nonce: cfg().nonce,
						kind: currentKind(),
						taxonomy: $('#bookapp_notif_attr_tax').val() || '',
						term: params.term || ''
					};
				},
				processResults: function (data) {
					return { results: (data && data.results) ? data.results : [] };
				},
				cache: true
			},
			language: {
				searching: function () { return i18n.searching || 'جاري البحث…'; },
				noResults: function () { return i18n.noResults || 'مفيش نتائج'; }
			}
		});
		selectInited = true;
	}

	function refreshTermSelect(clearValue) {
		$termSelect = $('#bookapp_notif_filter_term');
		if (!$termSelect.length) {
			return;
		}
		var lib = selectLib();
		if (clearValue) {
			$termSelect.val(null);
			if (lib && selectInited) {
				$termSelect.trigger('change');
			}
		}
		// Re-init so AJAX uses the new kind/taxonomy; keep selected value if not clearing.
		if (selectInited) {
			var kept = clearValue ? null : $termSelect.val();
			var keptText = clearValue ? '' : $termSelect.find('option:selected').text();
			destroyTermSelect();
			if (kept) {
				if (!$termSelect.find('option[value="' + kept + '"]').length) {
					$termSelect.append($('<option>', { value: kept, text: keptText || ('#' + kept) }));
				}
				$termSelect.val(kept);
			}
			ensureTermSelect();
		} else {
			ensureTermSelect();
		}
	}

	$(function () {
		$('#bookapp_notif_type, #bookapp_notif_filter_type').on('change', function () {
			if ($(this).is('#bookapp_notif_filter_type')) {
				refreshTermSelect(true);
			}
			syncNotifUI();
		});
		$('#bookapp_notif_attr_tax').on('change', function () {
			refreshTermSelect(true);
			syncNotifUI();
		});
		syncNotifUI();

		$('#bookapp_notif_pick_image').on('click', function (e) {
			e.preventDefault();
			var frame = wp.media({
				title: 'صورة الإشعار',
				button: { text: 'استخدام الصورة' },
				multiple: false
			});
			frame.on('select', function () {
				var attachment = frame.state().get('selection').first().toJSON();
				if (attachment && attachment.url) {
					$('#bookapp_notif_image').val(attachment.url);
				}
			});
			frame.open();
		});
	});
})(jQuery);
