/* ATS Why no sale: browser layer. Sends only after the visitor accepts analytics cookies.
 * 1. Checkout fields, exit page and payment-box errors (the original report).
 * 2. Visitor journey: pages in order with time on each, options picked, delivery cost shown,
 *    payment method, pop-ups, rage and dead clicks (as CSS selectors), script errors and slow
 *    loads. Never screen content, keystrokes or anything typed. Batched into a few beacons. */
(function (w, d) {
	'use strict';
	var cfg = w.atsWns;
	if (!cfg || !cfg.url || !navigator.sendBeacon) return;

	function allowed() {
		try { var s = w.atsConsent && w.atsConsent.get(); return !!(s && s.a); } catch (e) { return false; }
	}
	function hasBasket() {
		return /(?:^|;\s*)woocommerce_items_in_cart=1/.test(d.cookie);
	}
	function send(e, detail, value) {
		if (!allowed()) return;
		try {
			var p = new URLSearchParams();
			p.append('e', e);
			p.append('d', String(detail || '').slice(0, 255));
			if (value !== undefined) p.append('v', String(value));
			navigator.sendBeacon(cfg.url, p);
		} catch (err) {}
	}
	function onLeave(fn) {
		w.addEventListener('pagehide', fn);
		d.addEventListener('visibilitychange', function () { if (d.visibilityState === 'hidden') fn(); });
	}
	function $$(s, r) { return (r || d).querySelectorAll(s); }
	var path = location.pathname, t0 = Date.now();
	var lastField = '', submitted = false, fieldsSeen = [];

	/* ---------- journey ---------- */
	var J = '', Q = [], start = null, maxScroll = 0, lastLeave = -5, errs = 0, done = {};
	function cookieId() { var m = d.cookie.match(/(?:^|; )ats_jid=([a-f0-9]{16})/); return m ? m[1] : ''; }
	function keep() { d.cookie = 'ats_jid=' + J + '; Max-Age=1800; path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : ''); }
	function q(ev, kind, detail, value) {
		if (!J) return;
		Q.push([ev, kind || '', path, String(detail == null ? '' : detail).slice(0, 255), value == null ? null : value, Date.now()]);
		if (Q.length >= 30) flush();
	}
	function once(k) { if (done[k]) return false; done[k] = 1; return true; }
	function beacon(t) { try { navigator.sendBeacon(cfg.ju, new Blob([t], { type: 'text/plain' })); } catch (e) {} }
	// The batch sent while leaving a page is also kept for the next page, which resends it in case the
	// browser dropped it; the batch id stops it being saved twice.
	function flush(last) {
		if (!J || !Q.length || !allowed()) return;
		keep();
		var b = { j: J, n: Date.now(), e: Q.splice(0, 40) }, t;
		if (start) { b.s = start; start = null; }
		if (last === 1) { b.b = Math.random().toString(36).slice(2, 10); t = JSON.stringify(b); try { sessionStorage.setItem('ats_jq', t); } catch (e) {} }
		beacon(t || JSON.stringify(b));
	}
	function sel(el) {
		var out = [];
		for (var i = 0; el && el.nodeType === 1 && i < 2; i++, el = el.parentElement) {
			var s = el.tagName.toLowerCase();
			if (el.id) { out.unshift(s + '#' + el.id); break; }
			var c = typeof el.className === 'string' ? el.className.trim().split(/\s+/).slice(0, 2).join('.') : '';
			out.unshift(c ? s + '.' + c : s);
		}
		return out.join(' > ');
	}
	function money(t) { var m = String(t).replace(/,/g, '').match(/£\s*([\d.]+)/); return m ? parseFloat(m[1]) : (/free/i.test(t) ? 0 : null); }
	function ship(kind) {
		var el = d.querySelector('.woocommerce-shipping-totals input.shipping_method:checked') || d.querySelector('.woocommerce-shipping-totals input.shipping_method[type=hidden]');
		if (!el) return;
		var lab = d.querySelector('label[for="' + el.id + '"]'), t = lab ? lab.textContent.replace(/\s+/g, ' ').trim() : el.value;
		if (once('s' + kind + t)) q('ship', kind, t.replace(/:?\s*£[\d.,]+.*$/, ''), money(t));
	}

	function begin() {
		if (J || !allowed() || (navigator.webdriver && !cfg.wd) || !cfg.ju) return;
		J = cookieId();
		if (!J) {
			var a = new Uint8Array(8); w.crypto.getRandomValues(a);
			J = Array.prototype.map.call(a, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
			var u = new URLSearchParams(location.search), r = '';
			try { r = d.referrer ? new URL(d.referrer).hostname : ''; } catch (e) {}
			start = { lp: path, ref: r, us: u.get('utm_source') || '', um: u.get('utm_medium') || '', uc: u.get('utm_campaign') || '', gc: u.has('gclid') || u.has('gbraid') || u.has('wbraid') ? 1 : 0, fb: u.has('fbclid') ? 1 : 0 };
		}
		keep();
		try { var held = sessionStorage.getItem('ats_jq'); sessionStorage.removeItem('ats_jq'); if (held && held.indexOf('"j":"' + J + '"') > 0) beacon(held); } catch (e) {}
		q('pv', cfg.k, cfg.nm || cfg.q || '', cfg.v);
		setTimeout(flush, 4000);
		setInterval(flush, 20000);

		w.addEventListener('scroll', function () {
			var h = d.documentElement.scrollHeight - w.innerHeight;
			if (h > 0) maxScroll = Math.max(maxScroll, Math.min(100, Math.round(w.scrollY / h * 100)));
		}, { passive: true });
		onLeave(function () {
			var s = Math.round((Date.now() - t0) / 1000);
			if (s - lastLeave >= 5) {
				lastLeave = s;
				q('leave', '', 'scroll ' + maxScroll + '%', s);
				if (cfg.checkout && !submitted) {
					if (fieldsSeen.length) q('fields', '', fieldsSeen.join(','));
					q('field_last', '', lastField || '(none)', s);
				}
			}
			flush(1);
		});

		// Slow page: over 5 seconds to finish loading.
		function timing() {
			try {
				var n = performance.getEntriesByType('navigation')[0];
				var ms = n ? n.loadEventEnd - n.startTime : 0;
				if (ms > 5000) q('slow', '', '', Math.round(ms));
			} catch (e) {}
		}
		if (d.readyState === 'complete') setTimeout(timing, 0); else w.addEventListener('load', function () { setTimeout(timing, 0); });

		// Script errors (first 5 per page). File name and line only, no hosts.
		w.addEventListener('error', function (e) {
			if (!e.message || ++errs > 5) return;
			var f = String(e.filename || '').split('/').pop().split('?')[0];
			q('jserr', '', e.message + (f ? ' @ ' + f + ':' + e.lineno : ''));
		});

		// Options, delivery cost, payment method (jQuery events from WooCommerce).
		var jq = w.jQuery;
		if (jq) {
			jq(d).on('found_variation', 'form.variations_form', function (e, v) {
				var a = [];
				for (var k in (v && v.attributes) || {}) if (v.attributes[k]) a.push(v.attributes[k]);
				q('var', '', a.join(', '), v ? v.display_price : null);
			});
			jq(d.body).on('updated_cart_totals updated_shipping_method', function () { ship('cart'); });
			jq(d.body).on('updated_checkout', function () { ship('checkout'); });
		}
		if (cfg.k === 'cart') ship('cart');
		d.addEventListener('change', function (e) {
			var t = e.target;
			if (t && t.name === 'payment_method' && t.checked) q('pay_method', '', t.value);
		}, true);

		// Pop-ups: shown and closed (checked every second for 3 minutes).
		var pops = {}, ticks = 0;
		var popTimer = setInterval(function () {
			if (++ticks > 180) clearInterval(popTimer);
			$$('#ats-clearance-popup, #ats-bf, [data-exit-popup]').forEach(function (el) {
				var id = el.id || 'exit-intent', cs = getComputedStyle(el);
				var vis = el.offsetWidth > 0 && cs.display !== 'none' && cs.visibility !== 'hidden' && parseFloat(cs.opacity) > 0.1;
				if (vis !== !!pops[id]) { pops[id] = vis; q(vis ? 'popup_show' : 'popup_close', '', id); }
			});
		}, 1000);

		// Rage clicks (3 within 0.8s in one spot) and dead clicks (pointer cursor or image, nothing happens in 1s).
		var clicks = [], muts = 0;
		try { new MutationObserver(function () { muts++; }).observe(d.body, { childList: true, subtree: true, attributes: true }); } catch (e) {}
		d.addEventListener('click', function (e) {
			var t = e.target, now = Date.now();
			if (!t || t.nodeType !== 1) return;
			clicks = clicks.filter(function (c) { return now - c.t < 800 && Math.abs(c.x - e.clientX) < 40 && Math.abs(c.y - e.clientY) < 40; });
			clicks.push({ t: now, x: e.clientX, y: e.clientY });
			var s = sel(t);
			if (clicks.length >= 3 && once('r' + s)) q('rage', '', s);
			if (t.closest('a,button,input,select,textarea,label,summary,[role=button],[onclick],[tabindex]')) return;
			if (getComputedStyle(t).cursor !== 'pointer' && t.tagName !== 'IMG') return;
			var m = muts, href = location.href, y = w.scrollY;
			setTimeout(function () { if (m === muts && href === location.href && y === w.scrollY && once('d' + s)) q('dead', '', s); }, 1000);
		}, true);
	}
	begin();
	w.addEventListener('ats:consent', begin);

	/* ---------- original report: exit page and checkout ---------- */
	$$('form.checkout, form.woocommerce-form-login, form.woocommerce-form-register, form.woocommerce-EditAccountForm, .rfs-ref-checkout-login-form, .woocommerce-MyAccount-content').forEach(function (el) { el.setAttribute('data-clarity-mask', 'True'); });

	if (!cfg.checkout) {
		var exitSent = false;
		onLeave(function () {
			if (exitSent || !hasBasket()) return;
			exitSent = true;
			send('exit_page', path);
		});
		return;
	}

	var sentLeave = false, form = d.querySelector('form.checkout');
	function saw(n) { lastField = n; if (fieldsSeen.indexOf(n) < 0) fieldsSeen.push(n); }
	d.addEventListener('focusin', function (ev) {
		var t = ev.target;
		if (form && form.contains(t) && t.name) saw(t.name);
	});
	// Card fields live in a payment iframe: focus moves the window's focus away.
	w.addEventListener('blur', function () {
		setTimeout(function () {
			var a = d.activeElement;
			if (a && a.tagName === 'IFRAME' && a.closest('#payment')) saw('card_details');
		}, 0);
	});
	d.addEventListener('submit', function (ev) {
		if (ev.target && ev.target.matches && ev.target.matches('form.checkout')) submitted = true;
	}, true);
	d.addEventListener('click', function (ev) {
		if (ev.target && ev.target.closest && ev.target.closest('#place_order')) submitted = true;
	}, true);
	if (w.jQuery) w.jQuery(d.body).on('checkout_error', function () { submitted = false; });

	onLeave(function () {
		if (submitted || sentLeave || !hasBasket()) return;
		sentLeave = true;
		send('field_last', lastField || '(none)', Math.round((Date.now() - t0) / 1000));
	});

	// On-page errors. WooCommerce notices are logged by the server; payment-box messages here.
	var seen = {};
	function report(text, log) {
		text = String(text || '').replace(/\s+/g, ' ').trim().slice(0, 255);
		if (!text || seen[text]) return;
		seen[text] = 1;
		if (log) { send('client_error', text); q('pay_error', '', text); }
		try { if (typeof w.clarity === 'function') w.clarity('set', 'ats_checkout_error', text.slice(0, 100)); } catch (e) {}
	}
	function scan(root) {
		if (!root || !root.querySelectorAll) return;
		try {
			$$('.woocommerce-error', root).forEach(function (el) {
				var items = el.querySelectorAll('li');
				if (items.length) items.forEach(function (li) { report(li.textContent, false); });
				else report(el.textContent, false);
			});
			$$('#payment [role="alert"], #payment .stripe-source-errors, #payment .wc-stripe-error', root).forEach(function (el) { report(el.textContent, true); });
		} catch (e) {}
	}
	try {
		new MutationObserver(function (list) {
			for (var i = 0; i < list.length; i++) { var n = list[i].target; scan(n.nodeType === 1 ? n : n.parentElement); }
		}).observe(form || d.body, { childList: true, subtree: true, characterData: true });
	} catch (e) {}
	var notices = d.querySelector('.woocommerce-notices-wrapper');
	if (notices && notices !== form) {
		try { new MutationObserver(function () { scan(notices); }).observe(notices, { childList: true, subtree: true }); } catch (e) {}
	}
})(window, document);
