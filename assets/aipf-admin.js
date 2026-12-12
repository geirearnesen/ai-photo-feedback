/* AI Photo Feedback: "Test connection" button on the settings page. */
(function () {
	'use strict';

	var button = document.getElementById('aipf-test');
	var out = document.getElementById('aipf-test-result');
	if (!button || !out || !window.aipfAdmin) {
		return;
	}

	button.addEventListener('click', function () {
		var body = new URLSearchParams({ action: 'aipf_test_connection', nonce: aipfAdmin.nonce });
		button.disabled = true;
		out.style.color = '';
		out.textContent = aipfAdmin.testing;

		fetch(aipfAdmin.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (res) { return res.json(); })
			.then(function (json) {
				out.textContent = (json && json.data && json.data.message) || 'Unknown response';
				out.style.color = json && json.success ? '#007017' : '#b32d2e';
			})
			.catch(function (err) {
				out.textContent = err.message;
				out.style.color = '#b32d2e';
			})
			.then(function () { button.disabled = false; });
	});
})();
