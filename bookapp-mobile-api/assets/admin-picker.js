(function ($) {
	var cfg = window.bookappAdminPicker || {};

	function selectLib() {
		if ($.fn.selectWoo) return 'selectWoo';
		if ($.fn.select2) return 'select2';
		return null;
	}

	function needsId(type) {
		return ['category', 'tag', 'brand', 'product', 'author', 'publisher'].indexOf(type) !== -1;
	}

	function isUrl(type) {
		return type === 'url';
	}

	function hideTarget(type, mode) {
		if (mode === 'source') {
			return ['all', 'sale', 'featured', ''].indexOf(type) !== -1;
		}
		// nav
		return type === '' || type === 'all' || type === 'sale' || type === 'featured';
	}

	function destroySelect($el) {
		var lib = selectLib();
		if (!lib || !$el.length) return;
		// selectWoo stores instance under data('select2') (Select2 fork).
		if ($el.data('select2')) {
			$el[lib]('destroy');
		}
	}

	function initSelect($select, kind) {
		var lib = selectLib();
		if (!lib || !$select.length) return;
		destroySelect($select);

		var i18n = cfg.i18n || {};
		var isProduct = kind === 'product';
		$select[lib]({
			width: '100%',
			allowClear: true,
			placeholder: i18n.placeholder || 'ابحث أو اختر…',
			minimumInputLength: 0,
			ajax: {
				url: cfg.ajaxUrl,
				dataType: 'json',
				delay: 250,
				data: function (params) {
					return {
						action: isProduct ? 'bookapp_admin_product_search' : 'bookapp_admin_term_search',
						nonce: cfg.nonce,
						kind: kind,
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
	}

	function setName($el, name, enabled) {
		if (enabled) {
			$el.attr('name', name).prop('disabled', false);
		} else {
			$el.removeAttr('name').prop('disabled', true);
		}
	}

	function syncWrap($wrap) {
		var $comp = $wrap.closest('.bookapp-comp');
		var $type = $comp.find('select[name$="[action_type]"]').first();
		var type = ($type.val() || '').toString();
		var mode = $wrap.data('mode') || 'source';
		var fieldName = $wrap.find('.bookapp-action-target-select').data('field-name')
			|| $wrap.find('.bookapp-action-target-url').data('field-name');
		var $select = $wrap.find('.bookapp-action-target-select');
		var $url = $wrap.find('.bookapp-action-target-url');
		var $hint = $wrap.find('.bookapp-action-target-hint');

		if (hideTarget(type, mode)) {
			$wrap.hide();
			setName($select, fieldName, false);
			setName($url, fieldName, false);
			destroySelect($select);
			return;
		}

		$wrap.show();

		if (isUrl(type)) {
			$select.hide();
			setName($select, fieldName, false);
			destroySelect($select);
			$url.show();
			setName($url, fieldName, true);
			$hint.text('الرابط الكامل لما actionType = url.');
			return;
		}

		if (needsId(type)) {
			$url.hide();
			setName($url, fieldName, false);
			$select.show();
			setName($select, fieldName, true);
			initSelect($select, type);
			$hint.text('ابحث واختر عنصر واحد (حتى 10 افتراضيًا قبل البحث).');
			return;
		}

		$wrap.hide();
		setName($select, fieldName, false);
		setName($url, fieldName, false);
		destroySelect($select);
	}

	function syncAll(scope) {
		(scope || $(document)).find('.bookapp-action-target-wrap').each(function () {
			syncWrap($(this));
		});
	}

	window.bookappInitActionTargets = syncAll;

	$(function () {
		syncAll();

		$(document).on('change', 'select[name$="[action_type]"]', function () {
			var $wrap = $(this).closest('.bookapp-comp').find('.bookapp-action-target-wrap').first();
			if ($wrap.length) {
				// Clear previous target when type changes.
				$wrap.find('.bookapp-action-target-select').val(null).empty().append('<option value=""></option>');
				$wrap.find('.bookapp-action-target-url').val('');
				syncWrap($wrap);
			}
		});
	});
})(jQuery);
