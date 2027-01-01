/**
 * @file RL Freemius BI setup detection runner.
 *
 * Drives the "Run detection" / "Re-detect" / "Resume detection" button of the
 * setup notice. The notice is printed on every plugin screen, the Settings page
 * included, so this stays a small stand-alone script.
 *
 * The run lives on the server as a checkpoint that advances one bounded step per
 * request. This script only asks for the next step: a refresh, a closed tab or a
 * lost connection therefore resumes where the run stopped instead of pulling the
 * payment history again, and a page loaded mid-run picks the loop straight back
 * up from `rlFsbiDetection.state`.
 *
 * @package RL_Freemius_BI
 */

(function() {
	'use strict';

	const config = window.rlFsbiDetection || {};
	let running = false;

	function wait(ms) {
		return new Promise(function(resolve) {
			window.setTimeout(resolve, ms);
		});
	}

	function clock(seconds) {
		return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
	}

	function describe(progress, elapsed) {
		if (!progress || !progress.stage) {
			return 'Reading your payment history…';
		}
		if (progress.stage === 'finalise') {
			return 'Reading the account rate, plans and WordPress.org data…' + (elapsed ? ' (' + clock(elapsed) + ')' : '');
		}
		if (!progress.plugin_id) {
			return 'Reading your payment history…' + (elapsed ? ' (' + clock(elapsed) + ')' : '');
		}
		return 'Reading payments for product ' + progress.plugin_id + ' — '
			+ Number(progress.fetched || 0).toLocaleString() + ' so far'
			+ (elapsed ? ' (' + clock(elapsed) + ')' : '');
	}

	function bind() {
		const button = document.querySelector('[data-detection-run]');
		if (button && button.dataset.rlFsbiDetectionBound !== '1') {
			button.dataset.rlFsbiDetectionBound = '1';
			button.addEventListener('click', function(event) {
				event.preventDefault();
				run();
			});
		}

		// Page loaded while a run was in flight: continue it on its own. A stale
		// checkpoint (nothing moved for the whole stale window) waits for a click,
		// because the tab it belonged to is long gone.
		if (config.state && !config.state.stale && !config.state.done) {
			run();
		}
	}

	async function run() {
		if (running) {
			return;
		}

		const button = document.querySelector('[data-detection-run]');
		if (!button) {
			return;
		}

		const notice = button.closest('.rl-fsbi-detection-notice');
		const status = notice ? notice.querySelector('[data-detection-status]') : null;
		const text = notice ? notice.querySelector('[data-detection-text]') : null;
		const label = button.dataset.rlFsbiDetectionLabel || button.textContent;
		const started = Date.now();

		running = true;

		const setText = function(value) {
			if (text) {
				text.textContent = value;
			}
		};
		const setBusy = function(busy) {
			button.dataset.rlFsbiDetectionLabel = label;
			button.textContent = busy ? 'Detecting…' : label;
			if (busy) {
				button.setAttribute('aria-disabled', 'true');
				button.style.pointerEvents = 'none';
			} else {
				button.removeAttribute('aria-disabled');
				button.style.pointerEvents = '';
			}
		};

		setBusy(true);
		if (status) {
			status.hidden = false;
		}
		setText(describe(config.state, Math.round((Date.now() - started) / 1000)));

		while (running) {
			const elapsed = Math.round((Date.now() - started) / 1000);

			try {
				const response = await fetch(config.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					body: new URLSearchParams({ action: 'rl_fsbi_detection_batch', nonce: config.nonce || '' }),
				});

				if (!response.ok) {
					throw new Error('HTTP ' + response.status);
				}

				const json = await response.json();
				if (!json || !json.success) {
					throw new Error(typeof (json && json.data) === 'string' ? json.data : 'detection failed');
				}

				const payload = json.data || {};
				const progress = payload.progress || {};

				if (payload.done) {
					setText('Done. Reloading…');
					window.location.reload();
					return;
				}

				if (payload.busy) {
					// Another request is still finishing its step — the one this page
					// loaded over, most likely. Wait for it, then carry on from its
					// checkpoint instead of competing with it.
					setText('A detection step is still finishing… waiting to continue (' + clock(elapsed) + ')');
					await wait(1500);
					continue;
				}

				config.state = progress;
				setText(describe(progress, elapsed));
				await wait(150);
			} catch (error) {
				running = false;
				// The checkpoint is still on the server: the button becomes a resume.
				button.dataset.rlFsbiDetectionLabel = 'Resume detection';
				setBusy(false);
				setText('Detection did not finish. Nothing was lost — press Resume detection to continue from the last page read.');
				return;
			}
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', bind);
	} else {
		bind();
	}
})();
