/**
 * @file RL Freemius BI setup detection runner.
 *
 * Owns the "Run detection" / "Re-detect" buttons of the setup notice. The notice
 * is printed on every plugin screen, the Settings page included, so this stays
 * a small stand-alone script: the dashboard bundle is only loaded on the
 * dashboard, and binding the buttons from there left the Settings page with a
 * plain link into a request that spends half a minute pulling the payment
 * history, with no readout and no report if the host cut it short.
 *
 * @package RL_Freemius_BI
 */

(function() {
	'use strict';

	const config = window.rlFsbiDetection || {};

	function bind() {
		const button = document.querySelector('[data-detection-run]');
		if (!button || button.dataset.rlFsbiDetectionBound === '1') {
			return;
		}
		button.dataset.rlFsbiDetectionBound = '1';

		button.addEventListener('click', function(event) {
			event.preventDefault();

			const notice = button.closest('.rl-fsbi-detection-notice');
			const status = notice ? notice.querySelector('[data-detection-status]') : null;
			const text = notice ? notice.querySelector('[data-detection-text]') : null;
			const label = button.textContent;
			const started = Date.now();

			button.setAttribute('aria-disabled', 'true');
			button.style.pointerEvents = 'none';
			button.textContent = 'Detecting…';
			if (status) {
				status.hidden = false;
			}
			if (text) {
				text.textContent = 'Reading your payment history…';
			}

			const format = function(seconds) {
				return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
			};

			const poll = window.setInterval(async function() {
				const elapsed = Math.round((Date.now() - started) / 1000);
				try {
					const body = new URLSearchParams({ action: 'rl_fsbi_detection_progress', nonce: config.nonce || '' });
					const response = await fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body });
					const json = await response.json();
					const data = (json && json.data) || {};
					if (text) {
						const fetched = Number(data.fetched || 0).toLocaleString();
						text.textContent = data.stage === 'payments'
							? 'Reading payments for product ' + (data.plugin_id || '') + ' — ' + fetched + ' so far (' + format(elapsed) + ')'
							: 'Reading your payment history… (' + format(elapsed) + ')';
					}
				} catch (e) {
					if (text) {
						text.textContent = 'Reading your payment history… (' + format(elapsed) + ')';
					}
				}
			}, 1500);

			// The request that does the work runs alongside the polling.
			fetch(button.getAttribute('href'), { credentials: 'same-origin' })
				.then(function(response) {
					// A timeout on the host comes back as a 5xx: say so rather
					// than reloading into the same empty notice.
					if (!response.ok) {
						throw new Error('detection failed');
					}
				})
				.then(function() {
					window.clearInterval(poll);
					if (text) {
						text.textContent = 'Done. Reloading…';
					}
					window.location.reload();
				})
				.catch(function() {
					window.clearInterval(poll);
					if (text) {
						text.textContent = 'Detection did not finish. Try again, or set the values manually.';
					}
					button.textContent = label;
					button.removeAttribute('aria-disabled');
					button.style.pointerEvents = '';
				});
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', bind);
	} else {
		bind();
	}
})();
