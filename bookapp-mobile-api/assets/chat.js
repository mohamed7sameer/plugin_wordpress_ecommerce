(function () {
	'use strict';
	var cfg = window.BookAppChat;
	if (!cfg) {
		return;
	}

	var TEXT = {
		ar: {
			title: 'مساعد الكتب', ai: 'رد آلي بالذكاء الاصطناعي (AI)', full: 'ملء الشاشة', store: 'المتجر', reset: 'محادثة جديدة', hello: 'أهلًا! أنا مساعد ذكاء اصطناعي (AI) مش موظف. قولّي بتدوّر على إيه.',
			placeholder: 'اكتب اسم كتاب أو مؤلف…', ideas: ['روايات رومانسية', 'تنمية بشرية', 'كتب للأطفال', 'أحدث الإصدارات'], send: 'إرسال', select: 'اختيار', chosen: 'مختار: ',
			adding: 'جارٍ الإضافة…', cartSome: 'اتضاف للسلة: ', skipped: 'كتب محتاجة تتفتح من صفحتها: ',
			cart: 'أضف للسلة', wish: 'أضف للمفضلة', buy: 'اشترِ الآن', view: 'عرض الكتاب',
			browseAll: 'عرض كل النتائج',
			cartDone: 'اتضاف للسلة ✓ ', openCart: 'افتح السلة', cartFail: 'ماقدرتش أضيفه للسلة، جرّب من صفحة الكتاب.',
			wishDone: 'اتضاف للمفضلة ✓ ', wishFail: 'ماقدرتش أضيفه للمفضلة.', wishLogin: 'سجّل دخول الأول علشان تضيف للمفضلة.',
			slow: 'رسائل كتير، استنى شوية وجرّب تاني.', fail: 'حصلت مشكلة، جرّب تاني (أو حدّث الصفحة).',
				email: 'الإيميل أو اسم المستخدم', pass: 'كلمة المرور', login: 'تسجيل الدخول', welcome: 'أهلًا بيك ',
				badLogin: 'الإيميل أو كلمة المرور غلط.', tooMany: 'محاولات كتير، استنى شوية وجرّب تاني.', oldPass: 'كلمة المرور الحالية', newPass: 'كلمة المرور الجديدة (8 أحرف على الأقل)',
				useCode: 'أو ابعتلي كود على الإيميل', code: 'الكود اللي وصلك', codeSent: 'بعتنا الكود على إيميلك.', change: 'غيّر كلمة المرور', changed: 'كلمة المرور اتغيّرت ✓',
				hidden: '••••••', yes: 'أيوه، سجّل خروجي', no: 'لأ', loggedOut: 'تم تسجيل خروجك ✓',
				chats: 'محادثاتي', close: 'إغلاق الشات', noChats: 'مفيش محادثات محفوظة لسه.', chatsLogin: 'سجّل دخولك علشان تشوف محادثاتك القديمة.', untitled: 'محادثة',
				short: 'كلمة المرور لازم 8 أحرف على الأقل.', badProof: 'كلمة المرور الحالية أو الكود غلط.', useOld: 'أو استخدم كلمة المرور الحالية'
		},
		en: {
			title: 'Book assistant', ai: 'Automated AI replies', full: 'Full screen', store: 'Store', reset: 'New chat', hello: 'Hi! I am an AI assistant, not a person. What are you looking for?',
			placeholder: 'Book or author name…', ideas: ['Romance novels', 'Self-development', 'Kids books', 'New releases'], send: 'Send', select: 'Select', chosen: 'Selected: ',
			adding: 'Adding…', cartSome: 'Added to cart: ', skipped: 'Open these from their book page: ',
			cart: 'Add to cart', wish: 'Add to wishlist', buy: 'Shop this now', view: 'View book',
			browseAll: 'View all results',
			cartDone: 'Added to cart ✓ ', openCart: 'Open cart', cartFail: 'Could not add it. Try from the book page.',
			wishDone: 'Added to wishlist ✓ ', wishFail: 'Could not add it to the wishlist.', wishLogin: 'Log in first to use the wishlist.',
			slow: 'Too many messages. Wait a little.', fail: 'Something went wrong. Try again or refresh the page.',
				email: 'E-mail or username', pass: 'Password', login: 'Log in', welcome: 'Welcome ',
				badLogin: 'Wrong e-mail or password.', tooMany: 'Too many attempts. Wait a little.', oldPass: 'Current password', newPass: 'New password (8+ characters)',
				useCode: 'Or e-mail me a code', code: 'Code from your e-mail', codeSent: 'We sent the code to your e-mail.', change: 'Change password', changed: 'Password changed ✓',
				hidden: '••••••', yes: 'Yes, log me out', no: 'No', loggedOut: 'You are logged out ✓',
				chats: 'My chats', close: 'Close chat', noChats: 'No saved chats yet.', chatsLogin: 'Log in to see your earlier chats.', untitled: 'Chat',
				short: 'Password must be at least 8 characters.', badProof: 'Current password or code is wrong.', useOld: 'Or use your current password'
		}
	};
	var lang = /^en/i.test(document.documentElement.lang) ? 'en' : 'ar';
	var t = TEXT[lang];

	var KEY = 'bookapp_chat_' + cfg.user;
	var history = [];
	try {
		history = JSON.parse(sessionStorage.getItem(KEY)) || [];
	} catch (e) {
		history = [];
	}

	// All server text goes through textContent, never innerHTML.
	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) {
			node.className = cls;
		}
		if (text) {
			node.textContent = text;
		}
		return node;
	}

	function link(href, text) {
		var a = el('a', '', text);
		if (/^https?:\/\//i.test(href)) {
			a.href = href;
		}
		return a;
	}

	var root = el('div', 'ba-chat');
	root.dir = lang === 'en' ? 'ltr' : 'rtl';
	var toggle = el('button', 'ba-chat__toggle');
	toggle.innerHTML = '<img alt="" width="62" height="62" decoding="async" src="' + cfg.logo + '">';
	toggle.type = 'button';
	toggle.setAttribute('aria-label', t.title);
	var panel = el('div', 'ba-chat__panel');
	panel.hidden = true;
	var head = el('div', 'ba-chat__head');
	var brand = el('span', 'ba-chat__brand');
	var avatar = el('span', 'ba-chat__avatar');
	var logoImg = el('img');
	logoImg.alt = '';
	logoImg.src = cfg.logo;
	avatar.appendChild(logoImg);
	var name = el('span', 'ba-chat__name', t.title);
	name.appendChild(el('small', 'ba-chat__ai', t.ai));
	brand.append(avatar, name);
	head.appendChild(brand);
	function icon(node, fa, label) {
		var i = el('i', 'fa-solid ' + fa);
		i.setAttribute('aria-hidden', 'true');
		node.appendChild(i);
		node.setAttribute('aria-label', label);
		node.title = label;
		node.classList.add('ba-chat__icon');
		return node;
	}
	var reset = icon(el('button', 'ba-chat__reset'), 'fa-pen-to-square', t.reset);
	reset.type = 'button';
	var chatsBtn = icon(el('button', 'ba-chat__reset'), 'fa-clock-rotate-left', t.chats);
	chatsBtn.type = 'button';
	var tools = el('span', 'ba-chat__tools');
	if (cfg.full) {
		var nav = icon(link(cfg.home, ''), 'fa-store', t.store);
		nav.className += ' ba-chat__nav';
		tools.append(nav);
	}
	var closeBtn = icon(el('button', 'ba-chat__reset ba-chat__close'), 'fa-xmark', t.close);
	closeBtn.type = 'button';
	tools.append(chatsBtn, reset);
	if (!cfg.full) {
		tools.append(closeBtn);
	}
	head.appendChild(tools);
	var log = el('div', 'ba-chat__log');
	var form = el('form', 'ba-chat__form');
	var input = el('textarea');
	input.rows = 1;
	input.maxLength = 1000;
	input.placeholder = t.placeholder;
	var send = el('button', '', t.send);
	send.type = 'submit';
	form.append(input, send);
	panel.append(head, log, form);
	root.append(panel);
	if (cfg.full) {
		root.classList.add('ba-chat--full');
		panel.hidden = false;
	} else {
		root.append(toggle);
	}
	document.body.appendChild(root);

	// A phone keyboard covers the bottom of a fixed panel without resizing the page:
	// keep the chat inside the part of the screen that is still visible.
	var view = window.visualViewport;
	var frame = cfg.full ? root : panel;
	var phone = window.matchMedia('(max-width: 520px)');
	function fit() {
		var on = view && !panel.hidden && (cfg.full || phone.matches) && view.scale < 1.01;
		frame.style.top = on ? view.offsetTop + 'px' : '';
		frame.style.bottom = on ? 'auto' : '';
		frame.style.height = on ? view.height + 'px' : '';
	}
	if (view) {
		view.addEventListener('resize', function () {
			fit();
			if (document.activeElement === input) {
				log.scrollTop = log.scrollHeight;
			}
		});
		view.addEventListener('scroll', fit);
	}

	function typing() {
		var node = el('div', 'ba-chat__msg ba-chat__msg--assistant is-typing');
		node.append(el('i'), el('i'), el('i'));
		log.appendChild(node);
		log.scrollTop = log.scrollHeight;
		return node;
	}

	// Plain text with the server's trusted links (author names...) turned into anchors.
	// Longest names go first so "روايات مترجمة" is linked whole before "روايات" is tried,
	// and a name only matches as a whole word, never inside another word.
	var LETTER = /[\u0621-\u065F\u0670-\u06FFA-Za-z0-9_]/;
	function splitName(part, l) {
		var out = [];
		var from = 0;
		var at;
		while ((at = part.indexOf(l.text, from)) > -1) {
			var end = at + l.text.length;
			if (LETTER.test(part.charAt(at - 1) || ' ') || LETTER.test(part.charAt(end) || ' ')) {
				from = at + 1;
				continue;
			}
			out.push(part.slice(0, at), link(l.url, l.text));
			part = part.slice(end);
			from = 0;
		}
		out.push(part);
		return out;
	}

	function fill(node, text, links) {
		var parts = [text];
		(links || []).slice().sort(function (x, y) { return y.text.length - x.text.length; }).forEach(function (l) {
			parts = parts.reduce(function (acc, part) {
				return acc.concat(typeof part === 'string' ? splitName(part, l) : [part]);
			}, []);
		});
		parts.forEach(function (part) {
			node.append(part);
		});
	}

	function bubble(role, text, links) {
		var node = el('div', 'ba-chat__msg ba-chat__msg--' + role);
		fill(node, text, links);
		log.appendChild(node);
		log.scrollTop = log.scrollHeight;
		return node;
	}

	function button(text, onClick) {
		var node = el('button', 'ba-chat__btn', text);
		node.type = 'button';
		node.addEventListener('click', onClick);
		return node;
	}

	var ICON = {
		cart: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="20" r="1.4"/><circle cx="18" cy="20" r="1.4"/><path d="M2 3h3l2.6 12.2a1.5 1.5 0 0 0 1.5 1.2h8.6a1.5 1.5 0 0 0 1.5-1.1L21 7H6"/></svg>',
		heart: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.8 5.6a5.2 5.2 0 0 0-7.4 0L12 7l-1.4-1.4a5.2 5.2 0 0 0-7.4 7.4L12 21.7l8.8-8.7a5.2 5.2 0 0 0 0-7.4z"/></svg>'
	};

	// Icon-only button: the label stays for screen readers and as a tooltip.
	function iconButton(svg, label, onClick) {
		var node = button('', onClick);
		node.className += ' ba-chat__btn--icon';
		node.innerHTML = svg;
		node.title = label;
		node.setAttribute('aria-label', label);
		return node;
	}

	function actions(p) {
		var row = el('div', 'ba-chat__actions');
		// The server sends a different buy link only for books that can go straight to the cart.
		if (p.buy_url !== p.permalink) {
			row.appendChild(button(t.cart, function () {
				var self = this;
				self.disabled = true;
				addToCart({ product_id: p.id, quantity: 1 }).then(function () { self.disabled = false; });
			}));
			// Cards saved in this tab before v1.12.7 carry the old add-to-cart link: rebuild it.
			var buy = link(cfg.home + '?bookapp_buy=' + p.id, t.buy);
			buy.className = 'ba-chat__btn ba-chat__btn--main';
			row.appendChild(button(t.wish, function () { addToWishlist(p, this); }));
			row.appendChild(buy);
		} else {
			row.appendChild(button(t.wish, function () { addToWishlist(p, this); }));
			var view = link(p.permalink, t.view);
			view.className = 'ba-chat__btn ba-chat__btn--main';
			row.appendChild(view);
		}
		return row;
	}

	// The sticky bar of one result group; it acts only on that group's ticked books.
	function groupBar(picked) {
		var bar = el('div', 'ba-chat__bar');
		bar.hidden = true;
		var count = el('span', 'ba-chat__count');
		var status = el('span', 'ba-chat__status');
		status.setAttribute('role', 'status');
		var row = el('div', 'ba-chat__actions');
		var busy = false;

		function direct(p) {
			return p.buy_url !== p.permalink;
		}
		function update() {
			var list = picked();
			bar.hidden = !list.length;
			count.textContent = t.chosen + list.length;
			cart.disabled = buy.disabled = busy || !list.some(direct);
			wish.disabled = busy || !list.length;
		}
		function say(text, href, label) {
			status.textContent = text;
			if (href) {
				status.appendChild(link(href, label));
			}
		}
		// One request at a time: parallel cart writes overwrite each other.
		function each(list, task) {
			var done = 0;
			return list.reduce(function (chain, p) {
				return chain.then(function () {
					return task(p).then(function () { done++; }, function () {});
				});
			}, Promise.resolve()).then(function () { return done; });
		}
		function run(work) {
			busy = true;
			update();
			say(t.adding);
			work().then(function () {
				busy = false;
				update();
			});
		}
		function toCart(thenCheckout) {
			var list = picked();
			var ready = list.filter(direct);
			var skipped = list.length - ready.length;
			run(function () {
				// "Buy now" must not add a second copy of a book that is already in the cart.
				return (thenCheckout ? cartIds() : Promise.resolve([])).then(function (have) {
					return each(ready, function (p) {
						return have.indexOf(p.id) > -1 ? Promise.resolve() : addItem(p.id, 1);
					});
				}).then(function (done) {
					refreshCart();
					if (thenCheckout && done === list.length) {
						window.location.href = cfg.checkout;
						return;
					}
					var text = done ? t.cartSome + done + '/' + ready.length + ' ✓ ' : t.cartFail + ' ';
					if (skipped) {
						text += t.skipped + skipped + ' ';
					}
					say(text, done ? cfg.cart : '', t.openCart);
				}).catch(function () {
					say(t.cartFail);
				});
			});
		}

		var cart = iconButton(ICON.cart, t.cart, function () { toCart(false); });
		var wish = iconButton(ICON.heart, t.wish, function () {
			if (!cfg.nonce) {
				say(t.wishLogin);
				return;
			}
			var list = picked();
			run(function () {
				return each(list, wishItem).then(function (done) {
					say(done ? t.wishDone + done + '/' + list.length : t.wishFail);
				});
			});
		});
		var buy = button(t.buy, function () { toCart(true); });
		buy.className += ' ba-chat__btn--main';
		row.append(cart, wish, buy);
		bar.append(count, row, status);
		return {
			node: bar,
			changed: function () {
				say('');
				update();
			}
		};
	}

	function cards(products) {
		var list = products || [];
		var many = list.length > 1;
		var group = el('div', 'ba-chat__group' + (many ? '' : ' ba-chat__group--one'));
		var checks = [];
		var bar = many ? groupBar(function () {
			return list.filter(function (p, i) { return checks[i].checked; });
		}) : null;
		list.forEach(function (p, i) {
			var card = el('div', 'ba-chat__card');
			if (/^https?:\/\//i.test(p.image)) {
				var img = el('img');
				img.src = p.image;
				img.alt = '';
				card.appendChild(img);
			}
			var info = el('div', 'ba-chat__info');
			info.appendChild(link(p.permalink, (many ? (i + 1) + '. ' : '') + p.name));
			info.appendChild(el('span', 'ba-chat__price', p.price));
			card.appendChild(info);
			// One book needs no choosing: show its actions right away.
			if (many) {
				var check = el('input', 'ba-chat__check');
				check.type = 'checkbox';
				check.setAttribute('aria-label', t.select + ' ' + p.name);
				check.addEventListener('change', function () {
					card.classList.toggle('is-selected', check.checked);
					bar.changed();
				});
				// The whole card toggles the box; links and the box itself keep their own click.
				card.addEventListener('click', function (event) {
					if (!event.target.closest('a, input')) {
						check.click();
					}
				});
				card.classList.add('ba-chat__card--pick');
				card.appendChild(check);
				checks.push(check);
			} else {
				card.appendChild(actions(p));
			}
			group.appendChild(card);
		});
		if (bar) {
			group.appendChild(bar.node);
		}
		if (list.length) {
			log.appendChild(group);
		}
		log.scrollTop = log.scrollHeight;
	}

	/** "View all" when the API sends actions[].type === browse (more hits than cards). */
	function browseBar(actionList) {
		var action = (actionList || []).filter(function (a) {
			return a && a.type === 'browse' && /^https?:\/\//i.test(a.url || '');
		})[0];
		if (!action) {
			return;
		}
		var row = el('div', 'ba-chat__actions ba-chat__actions--browse');
		var a = link(action.url, action.label || t.browseAll);
		a.className = 'ba-chat__btn ba-chat__btn--main';
		if (action.total) {
			a.title = (action.label || t.browseAll) + ' (' + action.total + ')';
		}
		row.appendChild(a);
		log.appendChild(row);
		log.scrollTop = log.scrollHeight;
	}

	function render() {
		log.textContent = '';
		bubble('assistant', t.hello);
		if (!history.length) {
			var chips = el('div', 'ba-chat__chips');
			t.ideas.forEach(function (idea) {
				var chip = el('button', 'ba-chat__chip', idea);
				chip.type = 'button';
				chip.addEventListener('click', function () {
					input.value = idea;
					form.requestSubmit();
				});
				chips.appendChild(chip);
			});
			log.appendChild(chips);
		}
		history.forEach(function (m) {
			bubble(m.role, m.content, m.links);
			cards(m.products);
			browseBar(m.actions);
		});
	}

	function newConvId() {
		return Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
	}
	var convId = sessionStorage.getItem('bookapp_conv_id') || newConvId();
	sessionStorage.setItem('bookapp_conv_id', convId);

	function save() {
		history = history.slice(-20);
		sessionStorage.setItem(KEY, JSON.stringify(history));
		// Logged-in customers also keep the conversation on the server.
		if (cfg.user && cfg.nonce && history.length) {
			fetch(cfg.chat.replace(/ai\/chat/, 'ai/history'), {
				method: 'POST',
				credentials: 'same-origin',
				headers: headers(),
				body: JSON.stringify({ id: convId, messages: history })
			}).catch(function () {});
		}
	}

	function showChats() {
		if (!cfg.user || !cfg.nonce) {
			bubble('system', t.chatsLogin);
			return;
		}
		fetch(cfg.chat.replace(/ai\/chat/, 'ai/history'), { credentials: 'same-origin', headers: headers() })
			.then(function (res) { return res.json(); })
			.then(function (data) {
				var list = data.conversations || [];
				var box = el('div', 'ba-chat__msg ba-chat__msg--system ba-chat__chats');
				if (!list.length) {
					box.textContent = t.noChats;
				}
				list.forEach(function (c) {
					box.appendChild(button((c.title || t.untitled) + ' · ' + new Date(c.updated * 1000).toLocaleDateString(lang === 'en' ? 'en' : 'ar-EG'), function () {
						fetch(cfg.chat.replace(/ai\/chat/, 'ai/history') + (/\?/.test(cfg.chat) ? '&' : '?') + 'id=' + encodeURIComponent(c.id), { credentials: 'same-origin', headers: headers() })
							.then(function (res) { return res.json(); })
							.then(function (conv) {
								history = conv.messages || [];
								convId = c.id;
								sessionStorage.setItem('bookapp_conv_id', convId);
								sessionStorage.setItem(KEY, JSON.stringify(history));
								render();
							});
					}));
				});
				log.appendChild(box);
				log.scrollTop = log.scrollHeight;
			})
			.catch(function () { bubble('system', t.fail); });
	}

	function headers(extra) {
		var h = Object.assign({ 'Content-Type': 'application/json' }, extra || {});
		if (cfg.nonce) {
			h['X-WP-Nonce'] = cfg.nonce;
		}
		return h;
	}

	// The cart belongs to this browser session, so the browser adds the item.
	function getCart() {
		return fetch(cfg.store + '/cart', { credentials: 'same-origin', headers: headers() });
	}

	function cartIds() {
		return getCart()
			.then(function (res) { return res.json(); })
			.then(function (data) { return (data.items || []).map(function (item) { return item.id; }); });
	}

	function addItem(id, quantity) {
		return getCart()
			.then(function (res) {
				return fetch(cfg.store + '/cart/add-item', {
					method: 'POST',
					credentials: 'same-origin',
					headers: headers({ Nonce: res.headers.get('Nonce') || '' }),
					body: JSON.stringify({ id: id, quantity: quantity })
				});
			})
			.then(function (res) {
				if (!res.ok) {
					throw new Error('cart');
				}
			});
	}

	function refreshCart() {
		if (window.jQuery) {
			window.jQuery(document.body).trigger('wc_fragment_refresh').trigger('added_to_cart');
		}
	}

	function addToCart(action) {
		return addItem(action.product_id, action.quantity)
			.then(function () {
				var done = bubble('system', t.cartDone);
				done.appendChild(link(cfg.cart, t.openCart));
				refreshCart();
			})
			.catch(function () {
				bubble('system', t.cartFail);
			});
	}

	function wishItem(p) {
		return fetch(cfg.wishlist, {
			method: 'POST',
			credentials: 'same-origin',
			headers: headers(),
			body: JSON.stringify({ product_id: p.id })
		}).then(function (res) {
			if (!res.ok) {
				throw new Error('wishlist');
			}
		});
	}

	function addToWishlist(p, btn) {
		if (!cfg.nonce) {
			bubble('system', t.wishLogin);
			return;
		}
		btn.disabled = true;
		wishItem(p)
			.then(function () {
				bubble('system', t.wishDone + p.name);
			})
			.catch(function () {
				btn.disabled = false;
				bubble('system', t.wishFail);
			});
	}

	// Login and password forms live in the browser: the AI model never sees what is typed.
	function accountPost(route, body) {
		return fetch(cfg.chat.replace(/ai\/chat/, 'ai/account/' + route), {
			method: 'POST',
			credentials: 'same-origin',
			headers: headers(),
			body: JSON.stringify(body)
		}).then(function (res) {
			return res.json().then(function (data) {
				if (!res.ok) {
					throw (data && data.code) || 'fail';
				}
				return data;
			}, function () { throw 'fail'; });
		});
	}

	function field(type, placeholder, autocomplete) {
		var node = el('input', 'ba-chat__field');
		node.type = type;
		node.placeholder = placeholder;
		node.autocomplete = autocomplete;
		node.required = true;
		if (type === 'password') {
			node.maxLength = 200;
		}
		return node;
	}

	function authForm(kind) {
		var box = el('form', 'ba-chat__msg ba-chat__msg--system ba-chat__auth');
		var note = el('div', 'ba-chat__note');
		var submit = el('button', 'ba-chat__btn', kind === 'login' ? t.login : t.change);
		submit.type = 'submit';
		var withCode = false;
		var inputs = [];
		var mode;

		if (kind === 'login') {
			inputs = [field('text', t.email, 'username'), field('password', t.pass, 'current-password')];
			box.append(inputs[0], inputs[1]);
		} else {
			var old = field('password', t.oldPass, 'current-password');
			var code = field('text', t.code, 'one-time-code');
			code.inputMode = 'numeric';
			code.maxLength = 6;
			code.hidden = true;
			code.required = false;
			var fresh = field('password', t.newPass, 'new-password');
			mode = button(t.useCode, function () {
				withCode = !withCode;
				old.hidden = withCode;
				old.required = !withCode;
				code.hidden = !withCode;
				code.required = withCode;
				mode.textContent = withCode ? t.useOld : t.useCode;
				if (withCode) {
					note.textContent = t.codeSent;
					accountPost('otp', {}).catch(function (c) { note.textContent = c === 'bookapp_too_many' ? t.tooMany : t.fail; });
				} else {
					note.textContent = '';
				}
			});
			mode.className += ' ba-chat__btn--link';
			box.append(old, code, mode, fresh);
		}
		box.append(note, submit);
		log.appendChild(box);
		log.scrollTop = log.scrollHeight;
		(inputs[0] || box.querySelector('input')).focus();

		box.addEventListener('submit', function (event) {
			event.preventDefault();
			submit.disabled = true;
			note.textContent = '';
			var job;
			if (kind === 'login') {
				job = accountPost('login', { login: inputs[0].value.trim(), password: inputs[1].value });
			} else {
				var body = { new_password: box.querySelector('input[autocomplete=new-password]').value };
				if (withCode) {
					body.otp = box.querySelector('input[autocomplete=one-time-code]').value;
				} else {
					body.old_password = box.querySelector('input[autocomplete=current-password]').value;
				}
				job = accountPost('password', body);
			}
			job.then(function (data) {
				cfg.nonce = data.nonce || cfg.nonce;
				if (data.user) {
					cfg.user = data.user;
				}
				box.remove();
				bubble('system', kind === 'login' ? t.welcome + (data.name || '') + ' ✓' : t.changed);
				if (kind === 'login') {
					refreshCart();
					resumePending();
				}
			}).catch(function (code) {
				submit.disabled = false;
				note.textContent = {
					bookapp_login_invalid: t.badLogin,
					bookapp_too_many: t.tooMany,
					bookapp_password_short: t.short,
					bookapp_proof_invalid: t.badProof
				}[code] || t.fail;
			});
		});
	}

	// The last message that needed a login: answered again once the customer is in.
	var pending = '';
	function resumePending() {
		if (!pending) {
			return;
		}
		var text = pending;
		pending = '';
		input.value = text;
		form.requestSubmit ? form.requestSubmit() : send.click();
	}

	function logoutConfirm() {
		var box = el('div', 'ba-chat__msg ba-chat__msg--system ba-chat__auth');
		var yes = button(t.yes, function () {
			yes.disabled = true;
			accountPost('logout', {}).then(function (data) {
				cfg.nonce = data.nonce || cfg.nonce;
				cfg.user = 0;
				box.remove();
				bubble('system', t.loggedOut);
				refreshCart();
			}).catch(function () {
				yes.disabled = false;
				bubble('system', t.fail);
			});
		});
		var no = button(t.no, function () { box.remove(); });
		box.append(yes, no);
		log.appendChild(box);
		log.scrollTop = log.scrollHeight;
	}

	function grow() {
		var min = cfg.full ? 50 : 42;
		var h = min;
		var scroll = false;
		if (input.value) {
			input.style.setProperty('height', 'auto', 'important');
			h = Math.max(input.scrollHeight, min);
			if (h > 102) {
				h = 102;
				scroll = true;
			}
		}
		input.style.setProperty('height', h + 'px', 'important');
		input.style.setProperty('overflow-y', scroll ? 'auto' : 'hidden', 'important');
		form.classList.toggle('ba-chat__form--multi', h > min);
	}
	input.addEventListener('input', grow);
	grow();
	input.addEventListener('keydown', function (event) {
		// Enter sends; Shift+Enter inserts a new line.
		if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
			event.preventDefault();
			if (form.requestSubmit) {
				form.requestSubmit();
			} else {
				send.click();
			}
		}
	});

	form.addEventListener('submit', function (event) {
		event.preventDefault();
		var text = input.value.trim();
		if (!text || send.disabled) {
			return;
		}
		var past = history.map(function (m) {
			return {
				role: m.role,
				content: m.content,
				product_ids: (m.products || []).map(function (p) { return p.id; })
			};
		});
		input.value = '';
		grow();
		send.disabled = true;
		var lastAsked = text;
			var mine = bubble('user', text);
		var wait = typing();

		fetch(cfg.chat, {
			method: 'POST',
			credentials: 'same-origin',
			headers: headers(),
			body: JSON.stringify({ message: text, history: past, conversation_id: convId })
		})
			.then(function (res) {
				return res.json().then(function (data) {
					if (!res.ok) {
						throw res.status;
					}
					return data;
				});
			})
			.then(function (data) {
				wait.classList.remove('is-typing');
					fill(wait, data.reply, data.links);
				cards(data.products);
				browseBar(data.actions);
				if (data.redact) {
						mine.textContent = t.hidden;
						text = t.hidden;
					}
					if (data.redact) {
						mine.textContent = t.hidden;
						text = t.hidden;
					}
					if (data.logout) {
						cfg.nonce = data.logout.nonce || cfg.nonce;
						cfg.user = 0;
						refreshCart();
					}
					if (data.login) {
						cfg.nonce = data.login.nonce;
						cfg.user = data.login.user;
						refreshCart();
						setTimeout(resumePending, 50);
					}
					history.push({ role: 'user', content: text });
				history.push({ role: 'assistant', content: data.reply, products: data.products, links: data.links, actions: data.actions });
				save();
				return (data.actions || []).reduce(function (chain, action) {
					if (action.type === 'logout_confirm') {
					return chain.then(logoutConfirm);
				}
				if (action.type === 'login_form' && !data.redact) {
					pending = lastAsked;
				}
				if (action.type === 'login_form' || action.type === 'password_form') {
							return chain.then(function () { authForm(action.type === 'login_form' ? 'login' : 'password'); });
						}
						return action.type === 'add_to_cart' ? chain.then(function () { return addToCart(action); }) : chain;
				}, Promise.resolve());
			})
			.catch(function (status) {
				wait.classList.remove('is-typing');
					wait.textContent = status === 429 ? t.slow : t.fail;
			})
			.finally(function () {
				send.disabled = false;
				input.focus();
			});
	});

	// Keep the panel open across page loads (links opened from the chat load a new page in the same tab).
	function remember(open) {
		try {
			sessionStorage.setItem('bookapp_chat_open', open ? '1' : '0');
		} catch (e) {}
	}
	toggle.addEventListener('click', function () {
		panel.hidden = !panel.hidden;
		remember(!panel.hidden);
		fit();
		if (!panel.hidden) {
			log.scrollTop = log.scrollHeight;
			input.focus();
		}
	});
	chatsBtn.addEventListener('click', showChats);
	// Close the panel and give focus back to the launcher button.
	function closePanel() {
		if (panel.hidden) {
			return;
		}
		panel.hidden = true;
		remember(false);
		fit();
		toggle.focus();
	}
	closeBtn.addEventListener('click', closePanel);
	document.addEventListener('keydown', function (event) {
		if (event.key === 'Escape' && !cfg.full) {
			closePanel();
		}
	});
	reset.addEventListener('click', function () {
		history = [];
		convId = newConvId();
		sessionStorage.setItem('bookapp_conv_id', convId);
		save();
		render();
	});
	render();
	if (!cfg.full) {
		try {
			if (sessionStorage.getItem('bookapp_chat_open') === '1') {
				panel.hidden = false;
				log.scrollTop = log.scrollHeight;
			}
		} catch (e) {}
	}
	fit();
	if (cfg.full) {
		log.scrollTop = log.scrollHeight;
		input.focus();
	}
})();
