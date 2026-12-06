(function () {
	'use strict';
	var cfg = window.BookAppChat;
	if (!cfg) {
		return;
	}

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
	root.dir = 'rtl';
	var toggle = el('button', 'ba-chat__toggle', '💬');
	toggle.type = 'button';
	toggle.setAttribute('aria-label', 'مساعد الكتب');
	var panel = el('div', 'ba-chat__panel');
	panel.hidden = true;
	var head = el('div', 'ba-chat__head', 'مساعد الكتب');
	var reset = el('button', 'ba-chat__reset', 'محادثة جديدة');
	reset.type = 'button';
	head.appendChild(reset);
	var log = el('div', 'ba-chat__log');
	var form = el('form', 'ba-chat__form');
	var input = el('input');
	input.type = 'text';
	input.maxLength = 1000;
	input.placeholder = 'اكتب اسم كتاب أو مؤلف…';
	var send = el('button', '', 'إرسال');
	send.type = 'submit';
	form.append(input, send);
	panel.append(head, log, form);
	root.append(panel, toggle);
	document.body.appendChild(root);

	function bubble(role, text) {
		var node = el('div', 'ba-chat__msg ba-chat__msg--' + role, text);
		log.appendChild(node);
		log.scrollTop = log.scrollHeight;
		return node;
	}

	function cards(products) {
		(products || []).forEach(function (p, i) {
			var card = el('div', 'ba-chat__card');
			if (/^https?:\/\//i.test(p.image)) {
				var img = el('img');
				img.src = p.image;
				img.alt = '';
				card.appendChild(img);
			}
			var info = el('div');
			info.appendChild(link(p.permalink, (i + 1) + '. ' + p.name));
			info.appendChild(el('span', 'ba-chat__price', p.price));
			info.appendChild(link(p.buy_url, 'اشتري الآن'));
			card.appendChild(info);
			log.appendChild(card);
		});
		log.scrollTop = log.scrollHeight;
	}

	function render() {
		log.textContent = '';
		bubble('assistant', 'أهلًا! قولّي بتدوّر على إيه.');
		history.forEach(function (m) {
			bubble(m.role, m.content);
			cards(m.products);
		});
	}

	function save() {
		history = history.slice(-20);
		sessionStorage.setItem(KEY, JSON.stringify(history));
	}

	function headers(extra) {
		var h = Object.assign({ 'Content-Type': 'application/json' }, extra || {});
		if (cfg.nonce) {
			h['X-WP-Nonce'] = cfg.nonce;
		}
		return h;
	}

	// The cart belongs to this browser session, so the browser adds the item.
	function addToCart(action) {
		return fetch(cfg.store + '/cart', { credentials: 'same-origin', headers: headers() })
			.then(function (res) {
				return fetch(cfg.store + '/cart/add-item', {
					method: 'POST',
					credentials: 'same-origin',
					headers: headers({ Nonce: res.headers.get('Nonce') || '' }),
					body: JSON.stringify({ id: action.product_id, quantity: action.quantity })
				});
			})
			.then(function (res) {
				if (!res.ok) {
					throw new Error('cart');
				}
				var done = bubble('system', 'اتضاف للسلة ✓ ');
				done.appendChild(link(cfg.cart, 'افتح السلة'));
				if (window.jQuery) {
					window.jQuery(document.body).trigger('wc_fragment_refresh').trigger('added_to_cart');
				}
			})
			.catch(function () {
				bubble('system', 'ماقدرتش أضيفه للسلة، جرّب من صفحة الكتاب.');
			});
	}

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
		send.disabled = true;
		bubble('user', text);
		var wait = bubble('assistant', '…');

		fetch(cfg.chat, {
			method: 'POST',
			credentials: 'same-origin',
			headers: headers(),
			body: JSON.stringify({ message: text, history: past })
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
				wait.textContent = data.reply;
				cards(data.products);
				history.push({ role: 'user', content: text });
				history.push({ role: 'assistant', content: data.reply, products: data.products });
				save();
				return (data.actions || []).reduce(function (chain, action) {
					return action.type === 'add_to_cart' ? chain.then(function () { return addToCart(action); }) : chain;
				}, Promise.resolve());
			})
			.catch(function (status) {
				wait.textContent = status === 429 ? 'رسائل كتير، استنى شوية وجرّب تاني.' : 'حصلت مشكلة، جرّب تاني (أو حدّث الصفحة).';
			})
			.finally(function () {
				send.disabled = false;
				input.focus();
			});
	});

	toggle.addEventListener('click', function () {
		panel.hidden = !panel.hidden;
		if (!panel.hidden) {
			log.scrollTop = log.scrollHeight;
			input.focus();
		}
	});
	reset.addEventListener('click', function () {
		history = [];
		save();
		render();
	});
	render();
})();
