/* TBLID: link / unlink a phone on the account or profile page. */
(function () {
	'use strict';
	var cfg = window.tblidProfile;
	if (!cfg) return;

	function call(method, path, data) {
		var opts = {
			method: method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json' }
		};
		if (data && method !== 'GET') opts.body = JSON.stringify(data);
		var url = cfg.base + path;
		if (data && method === 'GET') url += (url.indexOf('?') < 0 ? '?' : '&') + new URLSearchParams(data);
		return fetch(url, opts).then(function (r) {
			return r.json().then(function (j) {
				if (!r.ok) {
					var err = new Error(j.message || r.status);
					err.code = j.code;
					throw err;
				}
				return j;
			});
		});
	}

	var btn = document.querySelector('.tblid-enroll');
	if (btn) {
		var box = document.querySelector('.tblid-enroll-box');
		var qr = box.querySelector('.tblid-qr');
		var msg = box.querySelector('.tblid-msg');
		var timer = null;
		var open = box.querySelector('.tblid-open');

		// Password prompt, shown when the login is not recent (see TBLID_Credentials::reauth()).
		var reauth = document.createElement('form');
		reauth.className = 'tblid-reauth';
		reauth.hidden = true;
		var label = document.createElement('label');
		label.textContent = cfg.texts.password + ' ';
		var pass = document.createElement('input');
		pass.type = 'password';
		pass.autocomplete = 'current-password';
		pass.required = true;
		label.appendChild(pass);
		var go = document.createElement('button');
		go.type = 'submit';
		go.className = btn.className.replace('tblid-enroll', '').trim();
		go.textContent = cfg.texts.go;
		var reauthMsg = document.createElement('p');
		reauthMsg.className = 'tblid-msg';
		reauth.appendChild(label);
		reauth.appendChild(document.createTextNode(' '));
		reauth.appendChild(go);
		reauth.appendChild(reauthMsg);
		btn.parentNode.insertBefore(reauth, btn.nextSibling);

		reauth.addEventListener('submit', function (e) {
			e.preventDefault();
			start(pass.value);
		});
		btn.addEventListener('click', function () { start(''); });

		function start(password) {
			clearTimeout(timer);
			call('POST', 'enroll-start', password ? { password: password } : {}).then(function (res) {
				pass.value = '';
				reauth.hidden = true;
				box.hidden = false;
				qr.innerHTML = '';
				new QRCode(qr, { text: res.qr, width: 200, height: 200, correctLevel: QRCode.CorrectLevel.M });
				qr.removeAttribute('title');
				open.href = res.qr.replace(/^https:\/\//, 'tblid://');
				open.hidden = false;
				msg.textContent = cfg.texts.scan;
				var deadline = Date.now() + res.expires * 1000;
				(function poll() {
					call('GET', 'enroll-status', { token: res.token }).then(function (st) {
						if (st.done) {
							msg.textContent = cfg.texts.done + ' ' + st.name;
							setTimeout(function () { window.location.hash = 'tblid'; window.location.reload(); }, 1200);
						} else if (Date.now() > deadline) {
							qr.innerHTML = '';
							msg.textContent = cfg.texts.expired;
						} else {
							timer = setTimeout(poll, 2000);
						}
					}).catch(function () { timer = setTimeout(poll, 5000); });
				})();
			}).catch(function (e) {
				if (e.code === 'tblid_reauth' || e.code === 'tblid_reauth_locked') {
					reauth.hidden = false;
					reauthMsg.textContent = password || e.code === 'tblid_reauth_locked' ? e.message : cfg.texts.reauth;
					pass.focus();
					return;
				}
				box.hidden = false;
				msg.textContent = cfg.texts.error + ' ' + e.message;
			});
		}
	}

	document.addEventListener('click', function (e) {
		var del = e.target.closest('.tblid-delete');
		if (!del) return;
		e.preventDefault();
		if (!window.confirm(cfg.texts.confirm)) return;
		call('POST', 'credential-delete', { cred: del.dataset.cred, user_id: del.dataset.user }).then(function () {
			del.closest('tr').remove();
		}).catch(function (err) { window.alert(cfg.texts.error + ' ' + err.message); });
	});
})();
