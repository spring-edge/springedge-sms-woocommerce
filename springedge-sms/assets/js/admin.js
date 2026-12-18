(function () {
	'use strict';

	var cfg = window.springedgeSmsAdmin;
	if (!cfg) {
		return;
	}

	function value(id) {
		var el = document.getElementById(id);
		return el ? el.value : '';
	}

	function post(data) {
		var body = new URLSearchParams();
		body.append('nonce', cfg.nonce);
		body.append('api_key', value('springedge_sms_api_key_input'));
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); });
	}

	var balanceOut = document.getElementById('springedge-sms-balance');
	var balanceBtn = document.getElementById('springedge-sms-balance-btn');
	function loadBalance() {
		if (!balanceOut) { return; }
		balanceOut.textContent = cfg.i18n.checking;
		post({ action: 'springedge_sms_balance' })
			.then(function (res) {
				if (res && res.success) {
					balanceOut.textContent = cfg.i18n.balance + ' ' + res.data.balance;
				} else {
					balanceOut.textContent = (res && res.data && res.data.message) ? res.data.message : cfg.i18n.failed;
				}
			})
			.catch(function () { balanceOut.textContent = cfg.i18n.failed; });
	}
	if (balanceBtn) { balanceBtn.addEventListener('click', loadBalance); }
	if (cfg.autoBalance) { loadBalance(); }

	var testBtn = document.getElementById('springedge-sms-test');
	var testOut = document.getElementById('springedge-sms-test-result');
	if (testBtn) {
		testBtn.addEventListener('click', function () {
			testOut.textContent = cfg.i18n.sending;
			testBtn.disabled = true;
			post({
				action: 'springedge_sms_test_sms',
				phone: value('springedge-sms-test-phone'),
				message: value('springedge-sms-test-message')
			})
				.then(function (res) {
					testBtn.disabled = false;
					testOut.textContent = (res && res.data && res.data.message) ? res.data.message : cfg.i18n.failed;
				})
				.catch(function () { testBtn.disabled = false; testOut.textContent = cfg.i18n.failed; });
		});
	}

	function msg(res) {
		return (res && res.data && res.data.message) ? res.data.message : cfg.i18n.failed;
	}

	// Sender dropdown from get_headers.
	var hdrBtn = document.getElementById('springedge-sms-load-headers');
	var hdrSel = document.getElementById('springedge-sms-header-select');
	var hdrOut = document.getElementById('springedge-sms-headers-result');
	var senderInput = document.getElementById('springedge_sms_sender_id');
	if (hdrBtn && hdrSel) {
		hdrBtn.addEventListener('click', function () {
			hdrOut.textContent = cfg.i18n.loading;
			post({ action: 'springedge_sms_headers' })
				.then(function (res) {
					if (!(res && res.success)) { hdrOut.textContent = msg(res); return; }
					var list = res.data.headers || [];
					hdrSel.innerHTML = '';
					var first = document.createElement('option');
					first.value = '';
					first.textContent = cfg.i18n.pickSend;
					hdrSel.appendChild(first);
					list.forEach(function (h) {
						var o = document.createElement('option');
						o.value = h.name;
						o.textContent = h.name + ' (' + h.type + ', ' + h.templates + ' ' + cfg.i18n.tpl + ')';
						if (senderInput && senderInput.value === h.name) { o.selected = true; }
						hdrSel.appendChild(o);
					});
					hdrSel.style.display = '';
					hdrOut.textContent = list.length ? '' : cfg.i18n.noHeader;
				})
				.catch(function () { hdrOut.textContent = cfg.i18n.failed; });
		});
		hdrSel.addEventListener('change', function () {
			if (hdrSel.value && senderInput) { senderInput.value = hdrSel.value; }
		});
	}

	// Template pickers (Order SMS and OTP tabs).
	var pickers = document.querySelectorAll('.springedge-sms-picker');
	var tplCache = null;

	function slotCount(t) { return t ? t.split(cfg.varToken).length - 1 : 0; }

	function renderSlots(row, values) {
		var sel = row.querySelector('.springedge-sms-template-select');
		var box = row.querySelector('.springedge-sms-slots');
		var key = row.getAttribute('data-key');
		box.innerHTML = '';
		for (var i = 0; i < slotCount(sel.value); i++) {
			var p = document.createElement('p');
			var l = document.createElement('label');
			l.appendChild(document.createTextNode(cfg.i18n.slot + ' ' + (i + 1) + ' '));
			var inp = document.createElement('input');
			inp.type = 'text';
			inp.name = 'springedge_sms_' + key + '_slots[]';
			inp.setAttribute('list', 'springedge-sms-ph-' + key);
			inp.style.minWidth = '250px';
			inp.value = (values && values[i]) ? values[i] : '';
			l.appendChild(inp);
			p.appendChild(l);
			box.appendChild(p);
		}
	}

	function fillSelect(row, templates) {
		var sel = row.querySelector('.springedge-sms-template-select');
		var cur = sel.value;
		sel.innerHTML = '';
		var first = document.createElement('option');
		first.value = '';
		first.textContent = cfg.i18n.pick;
		sel.appendChild(first);
		var seen = {};
		(cur ? [cur] : []).concat(templates).forEach(function (t) {
			if (seen[t]) { return; }
			seen[t] = true;
			var o = document.createElement('option');
			o.value = t;
			o.textContent = t;
			if (t === cur) { o.selected = true; }
			sel.appendChild(o);
		});
	}

	Array.prototype.forEach.call(pickers, function (row) {
		var radios = row.querySelectorAll('input[type=radio]');
		var box = row.querySelector('.springedge-sms-template-box');
		var sel = row.querySelector('.springedge-sms-template-select');
		var msgField = document.getElementById('springedge_sms_' + row.getAttribute('data-key') + '_message');
		function sync() {
			var tpl = row.querySelector('input[type=radio][value=template]').checked;
			box.style.display = tpl ? '' : 'none';
			if (msgField) { msgField.readOnly = tpl; }
		}
		Array.prototype.forEach.call(radios, function (r) { r.addEventListener('change', sync); });
		sel.addEventListener('change', function () { renderSlots(row, []); });
		sync();
	});

	function loadTemplates(out) {
		out.textContent = cfg.i18n.loading;
		post({ action: 'springedge_sms_templates', sender: value('springedge_sms_sender_id') || cfg.sender })
			.then(function (res) {
				if (!(res && res.success)) { out.textContent = msg(res); return; }
				var list = res.data.templates || [];
				Array.prototype.forEach.call(pickers, function (row) { fillSelect(row, list); });
				tplCache = list;
				out.textContent = list.length ? (list.length + ' ' + cfg.i18n.tpl + ' (' + res.data.sender + ')') : cfg.i18n.none;
			})
			.catch(function () { out.textContent = cfg.i18n.failed; });
	}
	Array.prototype.forEach.call(document.querySelectorAll('.springedge-sms-load-templates'), function (btn) {
		btn.addEventListener('click', function () {
			loadTemplates(btn.parentNode.querySelector('.springedge-sms-templates-result'));
		});
	});

	// Log: refresh status.
	var refBtn = document.getElementById('springedge-sms-refresh-status');
	var refOut = document.getElementById('springedge-sms-refresh-result');
	if (refBtn) {
		refBtn.addEventListener('click', function () {
			refOut.textContent = cfg.i18n.checking;
			refBtn.disabled = true;
			post({ action: 'springedge_sms_refresh_status' })
				.then(function (res) {
					refBtn.disabled = false;
					if (res && res.success) {
						refOut.textContent = cfg.i18n.refreshed + ' (' + res.data.checked + ' / ' + res.data.updated + ')' + (res.data.error ? ' ' + res.data.error : '');
						if (res.data.updated > 0) { window.location.reload(); }
					} else {
						refOut.textContent = msg(res);
					}
				})
				.catch(function () { refBtn.disabled = false; refOut.textContent = cfg.i18n.failed; });
		});
	}
}());
