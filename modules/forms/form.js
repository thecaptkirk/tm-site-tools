/* Sends [tm_form] and [tm_signup] without leaving the page. If anything here fails, the form posts the normal way. */
(function () {
	var loading;

	function recaptcha(key) {
		if (!key) { return Promise.resolve(); }
		if (!loading) {
			loading = new Promise(function (done) {
				var s = document.createElement('script');
				s.src = 'https://www.google.com/recaptcha/api.js?render=' + encodeURIComponent(key);
				s.onload = function () { window.grecaptcha ? grecaptcha.ready(done) : done(); };
				s.onerror = function () { done(); };
				document.head.appendChild(s);
			});
		}
		return loading;
	}

	function token(key) {
		if (!key) { return Promise.resolve(''); }
		var ask = recaptcha(key).then(function () {
			return window.grecaptcha ? grecaptcha.execute(key, { action: 'contact' }) : '';
		}).catch(function () { return ''; });
		// Never keep a customer waiting on Google.
		return Promise.race([ask, new Promise(function (r) { setTimeout(r, 4000, ''); })]);
	}

	document.querySelectorAll('.tmst-form').forEach(function (form) {
		var key = form.dataset.key, button = form.querySelector('.tmst-submit'), status = form.querySelector('.tmst-status');

		form.addEventListener('focusin', function () { recaptcha(key); }, { once: true });

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			if (button.disabled) { return; }
			button.disabled = true;
			status.textContent = 'Sending...';
			token(key).then(function (t) {
				form.elements.recaptcha.value = t || '';
				return fetch(form.dataset.rest, { method: 'POST', body: new URLSearchParams(new FormData(form)), credentials: 'omit' });
			}).then(function (r) {
				return r.json().then(function (j) {
					if (j && j.ok) {
						var p = document.createElement('p');
						p.className = 'tmst-thanks';
						p.setAttribute('role', 'status');
						p.tabIndex = -1;
						p.textContent = form.dataset.thanks;
						if (form.dataset.gift) {
							var a = document.createElement('a');
							a.className = 'wp-element-button tmst-gift';
							a.href = form.dataset.gift;
							a.textContent = form.dataset.giftLabel;
							p.append(document.createElement('br'), a);
						}
						form.replaceWith(p);
						p.focus({ preventScroll: true });
					} else if (j && typeof j.ok === 'boolean') {
						button.disabled = false;
						status.textContent = j.message;
					} else {
						form.submit(); // The site's REST API is switched off: post the normal way.
					}
				});
			}).catch(function () {
				button.disabled = false;
				status.textContent = 'That did not go through. Please check your connection and try again.';
			});
		});
	});
})();
