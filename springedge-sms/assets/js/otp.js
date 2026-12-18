(function () {
	'use strict';

	var cfg = window.springedgeSmsOtp;
	if (!cfg) {
		return;
	}

	function post(data) {
		var body = new URLSearchParams();
		body.append('nonce', cfg.nonce);
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); });
	}

	function init(box) {
		var context = box.getAttribute('data-context');
		var sendBtn = box.querySelector('.springedge-sms-send');
		var verifyBtn = box.querySelector('.springedge-sms-verify');
		var codeEl = box.querySelector('.springedge-sms-code');
		var status = box.querySelector('.springedge-sms-status');
		var timer = null;

		function phone() {
			var el = document.getElementById('billing_phone');
			return el ? el.value : '';
		}
		function say(text) { status.textContent = text; }

		function countdown(seconds) {
			clearInterval(timer);
			var left = seconds;
			sendBtn.disabled = true;
			function tick() {
				if (left <= 0) {
					clearInterval(timer);
					sendBtn.disabled = false;
					sendBtn.textContent = cfg.i18n.resend;
					return;
				}
				sendBtn.textContent = cfg.i18n.wait.replace('%d', left);
				left -= 1;
			}
			tick();
			timer = setInterval(tick, 1000);
		}

		sendBtn.addEventListener('click', function () {
			say(cfg.i18n.sending);
			sendBtn.disabled = true;
			post({ action: 'springedge_sms_otp_send', context: context, phone: phone() })
				.then(function (res) {
					var d = res && res.data ? res.data : {};
					say(d.message || cfg.i18n.failed);
					if (d.wait) { countdown(d.wait); } else { sendBtn.disabled = false; }
				})
				.catch(function () { say(cfg.i18n.failed); sendBtn.disabled = false; });
		});

		verifyBtn.addEventListener('click', function () {
			say(cfg.i18n.checking);
			post({ action: 'springedge_sms_otp_verify', context: context, phone: phone(), code: codeEl.value })
				.then(function (res) {
					var d = res && res.data ? res.data : {};
					say(d.message || cfg.i18n.failed);
				})
				.catch(function () { say(cfg.i18n.failed); });
		});

		if (context === 'cod') {
			var sync = function () {
				var checked = document.querySelector('input[name="payment_method"]:checked');
				box.style.display = (checked && checked.value === 'cod') ? '' : 'none';
			};
			document.addEventListener('change', function (e) {
				if (e.target && e.target.name === 'payment_method') { sync(); }
			});
			if (window.jQuery) {
				window.jQuery(document.body).on('updated_checkout payment_method_selected', sync);
			}
			sync();
		}
	}

	Array.prototype.forEach.call(document.querySelectorAll('.springedge-sms-otp'), init);
}());
