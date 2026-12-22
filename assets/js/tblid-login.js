/* TBLID: show the QR code on the login page and wait for approval from the app. */
(function () {
	'use strict';
	var cfg = window.tblidLogin;
	if (!cfg) return;

	function post(path, data) {
		return fetch(cfg.base + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(data || {})
		}).then(function (r) { return r.json(); });
	}

	// https://site/... -> tblid://site/... (a custom scheme always opens the app, also on Android 12+)
	function appLink(url) { return url.replace(/^https:\/\//, 'tblid://'); }

	function Box(el) {
		this.el = el;
		this.qr = el.querySelector('.tblid-qr');
		this.msg = el.querySelector('.tblid-msg');
		// You cannot scan the QR code on the phone itself: button that opens the app directly
		this.open = document.createElement('a');
		this.open.className = 'tblid-open button';
		this.open.textContent = cfg.texts.open;
		this.qr.parentNode.insertBefore(this.open, this.msg);
		this.redirect = el.getAttribute('data-redirect') || '';
		this.sid = null;
		this.timer = null;
		this.start();
	}

	Box.prototype.say = function (text) { this.msg.textContent = text; };

	Box.prototype.start = function () {
		var self = this;
		clearTimeout(this.timer);
		post('session', { redirect_to: this.redirect }).then(function (res) {
			if (!res.sid) throw new Error(res.message || 'no session');
			self.sid = res.sid;
			self.deadline = Date.now() + res.expires * 1000;
			self.qr.innerHTML = '';
			new QRCode(self.qr, { text: res.qr, width: 200, height: 200, correctLevel: QRCode.CorrectLevel.M });
			self.qr.removeAttribute('title'); // qrcodejs puts the URL in a tooltip
			self.open.href = appLink(res.qr);
			self.el.classList.remove('tblid-dim');
			self.say(cfg.texts.scan);
			self.poll();
		}).catch(function () { self.fail(); });
	};

	Box.prototype.fail = function () {
		var self = this;
		this.say(cfg.texts.error + ' ');
		var a = document.createElement('a');
		a.href = '#';
		a.textContent = cfg.texts.retry;
		a.onclick = function (e) { e.preventDefault(); self.start(); };
		this.msg.appendChild(a);
	};

	Box.prototype.poll = function () {
		var self = this;
		if (document.hidden) { // do not poll in a background tab
			this.timer = setTimeout(function () { self.poll(); }, 1500);
			return;
		}
		post('status', { sid: this.sid }).then(function (res) {
			if (res.status === 'ok') {
				self.say(cfg.texts.ok);
				window.location = res.redirect;
				return;
			}
			if (res.status === 'denied' || res.status === 'expired' || Date.now() > self.deadline) {
				self.el.classList.add('tblid-dim');
				self.say(res.status === 'denied' ? cfg.texts.denied : cfg.texts.expired);
				self.timer = setTimeout(function () { self.start(); }, 2000);
				return;
			}
			self.timer = setTimeout(function () { self.poll(); }, 1500);
		}).catch(function () {
			self.timer = setTimeout(function () { self.poll(); }, 5000);
		});
	};

	function init() {
		var boxes = document.querySelectorAll('.tblid-login');
		for (var i = 0; i < boxes.length; i++) new Box(boxes[i]);
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
	else init();
})();
