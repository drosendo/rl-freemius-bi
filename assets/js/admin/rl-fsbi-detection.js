/**
 * @file RL Freemius BI setup detection runner.
 *
 * Watches a detection run that WP-Cron advances in the background and drives
 * the notice's controls: Run / Re-detect / Resume and Stop.
 *
 * The run itself never depends on this script. Every tick is a short cron
 * request that writes its checkpoint after each page of payments; this script
 * only asks where the run is (`rl_fsbi_detection_progress`) and paints the
 * answer. Closing the page therefore does not stop anything — coming back to
 * any plugin screen picks the live readout up again.
 *
 * On a host where cron ticks cannot start on their own (cron disabled, loopback
 * blocked) the run stops moving. The script notices that nothing advanced for
 * 12 seconds and steps the run from the page instead (`rl_fsbi_detection_batch`)
 * until it finishes or the server catches up.
 *
 * @package RL_Freemius_BI
 */

(function() {
	'use strict';

	const config = window.rlFsbiDetection || {};
	const POLL_MS = 2000;
	const IDLE_MS = 12000;
	const LOST_MS = 5000;

	/** @type {string} idle | poll | drive */
	let mode = 'idle';
	let timer = null;
	let lastUpdated = null;
	let lastAdvanceAt = 0;

	function wait(ms) {
		return new Promise(function(resolve) {
			window.setTimeout(resolve, ms);
		});
	}

	function clock(seconds) {
		return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
	}

	function els() {
		const notice = document.querySelector('[data-detection-notice]');
		const scope = notice || document;
		return {
			notice: notice,
			title: scope.querySelector('[data-detection-title]'),
			description: scope.querySelector('[data-detection-description]'),
			run: scope.querySelector('[data-detection-run]'),
			stop: scope.querySelector('[data-detection-stop]'),
			status: scope.querySelector('[data-detection-status]'),
			spinner: scope.querySelector('[data-detection-spinner]'),
			text: scope.querySelector('[data-detection-text]'),
		};
	}

	function setText(node, value) {
		if (node && node.textContent !== value) {
			node.textContent = value;
		}
	}

	function describe(progress) {
		if (!progress || !progress.stage) {
			return 'Starting…';
		}
		const elapsed = Number(progress.elapsed || 0);
		const age = Number(progress.age || 0);
		const suffix = (elapsed ? ' (' + clock(elapsed) + ')' : '')
			+ (age > 8 ? ' · last update ' + age + 's ago' : '');
		if (progress.stage === 'finalise') {
			return 'Reading the account rate, plans and WordPress.org data…' + suffix;
		}
		if (!progress.plugin_id) {
			return 'Reading your payment history…' + suffix;
		}
		return 'Reading payments for product ' + progress.plugin_id + ' — '
			+ Number(progress.fetched || 0).toLocaleString() + ' so far' + suffix;
	}

	function paint(noticeClass, title, description, options) {
		const e = els();
		const opts = options || {};

		if (e.notice) {
			e.notice.className = 'notice ' + noticeClass + ' rl-fsbi-detection-notice';
		}
		setText(e.title, title);
		setText(e.description, description);

		if (e.run) {
			e.run.hidden = !opts.showRun;
			if (opts.runLabel) {
				e.run.textContent = opts.runLabel;
			}
		}
		if (e.stop) {
			e.stop.hidden = !opts.showStop;
			e.stop.disabled = !!opts.stopDisabled;
			e.stop.textContent = opts.stopLabel || 'Stop detection';
		}
		if (e.status) {
			e.status.hidden = !opts.showStatus;
		}
		if (e.spinner) {
			e.spinner.hidden = !opts.spinner;
		}
		setText(e.text, opts.text || '');
	}

	function paintRunning(progress) {
		paint('notice-info', 'Detection is running in the background',
			'You can close this page: the run keeps going and picks up where it stopped. Come back any time to see the result.',
			{ showStop: true, showStatus: true, spinner: true, text: describe(progress) });
	}

	function paintInterrupted(progress) {
		const age = Number(progress.age || 0);
		paint('notice-warning', 'Detection was interrupted',
			'Nothing was lost: resuming continues from the last page it read. It also restarts on its own as soon as WordPress runs cron.',
			{
				showRun: true,
				runLabel: 'Resume detection',
				showStop: true,
				showStatus: true,
				spinner: false,
				text: describe(progress) + (age ? ' · no activity for ' + age + 's' : ''),
			});
	}

	async function post(action) {
		const response = await fetch(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams({ action: action, nonce: config.nonce || '' }),
		});

		if (!response.ok) {
			throw new Error('HTTP ' + response.status);
		}

		const json = await response.json();
		if (!json || !json.success) {
			throw new Error(typeof (json && json.data) === 'string' ? json.data : 'request failed');
		}

		return json.data || {};
	}

	function schedulePoll(delay) {
		window.clearTimeout(timer);
		timer = window.setTimeout(tick, typeof delay === 'number' ? delay : POLL_MS);
	}

	async function tick() {
		if (mode !== 'poll') {
			return;
		}

		let data;
		try {
			data = await post('rl_fsbi_detection_progress');
		} catch (error) {
			setText(els().text, 'Lost contact with the server — still trying. The run continues in the background.');
			schedulePoll(LOST_MS);
			return;
		}

		if (!data.running) {
			// Finished, stopped, or already handled elsewhere: the page has the answer.
			window.location.reload();
			return;
		}

		if (lastUpdated === null) {
			lastAdvanceAt = Date.now();
		} else if (data.updated !== lastUpdated) {
			lastAdvanceAt = Date.now();
		}
		lastUpdated = data.updated;

		// Interrupted means nothing is queued and no step is in flight. An old
		// checkpoint with a tick already on the calendar is just waiting for it.
		if (data.stale && !data.busy && !data.scheduled) {
			paintInterrupted(data);
		} else {
			paintRunning(data);
		}

		// Nothing moved for a while and no step is in flight: step it from here,
		// so a host where cron ticks never start still finishes.
		if (!data.busy && (Date.now() - lastAdvanceAt) > IDLE_MS) {
			drive();
			return;
		}

		schedulePoll();
	}

	async function drive() {
		mode = 'drive';

		while (mode === 'drive') {
			let data;
			try {
				data = await post('rl_fsbi_detection_batch');
			} catch (error) {
				mode = 'poll';
				setText(els().text, 'Lost contact while stepping — retrying. The run continues from its last page.');
				schedulePoll(4000);
				return;
			}

			if (data.done || data.cancelled) {
				window.location.reload();
				return;
			}

			const progress = data.progress || {};

			if (data.busy) {
				setText(els().text, describe(progress) + ' · waiting for another step to finish');
				await wait(1500);
				continue;
			}

			lastUpdated = progress.updated === undefined ? lastUpdated : progress.updated;
			lastAdvanceAt = Date.now();
			paintRunning(progress);
			await wait(150);
		}
	}

	async function start() {
		if (mode !== 'idle') {
			return;
		}
		mode = 'poll';

		paint('notice-info', 'Detection is running in the background',
			'You can close this page: the run keeps going and picks up where it stopped. Come back any time to see the result.',
			{ showStop: true, showStatus: true, spinner: true, text: 'Starting…' });

		try {
			const data = await post('rl_fsbi_detection_start');
			if (data.done) {
				window.location.reload();
				return;
			}
			lastUpdated = data.progress ? data.progress.updated : null;
			lastAdvanceAt = Date.now();
			if (data.progress) {
				paintRunning(data.progress);
			}
			schedulePoll(600);
		} catch (error) {
			mode = 'idle';
			paint('notice-error', 'Detection could not start',
				'The request failed. Check the connection and try again.',
				{ showRun: true, showStatus: true, spinner: false, text: 'Nothing was changed.' });
		}
	}

	async function stop() {
		const e = els();
		setText(e.title, 'Stopping detection…');
		setText(e.text, 'Waiting for the current page to finish…');
		if (e.stop) {
			e.stop.disabled = true;
			e.stop.textContent = 'Stopping…';
		}

		try {
			const data = await post('rl_fsbi_detection_cancel');
			if (data.stopped) {
				window.location.reload();
				return;
			}
		} catch (error) {
			if (e.stop) {
				e.stop.disabled = false;
				e.stop.textContent = 'Stop detection';
			}
			setText(e.text, 'Could not reach the server to stop the run. Try again.');
			return;
		}

		// A step is running and will stop at its next page boundary; the poll
		// (or the drive loop) reloads as soon as the run is gone.
		if (mode === 'idle') {
			mode = 'poll';
			schedulePoll(1000);
		}
	}

	function bind() {
		const e = els();
		if (!e.notice) {
			return;
		}

		if (e.run) {
			e.run.addEventListener('click', function(event) {
				event.preventDefault();
				start();
			});
		}

		if (e.stop) {
			e.stop.addEventListener('click', function(event) {
				event.preventDefault();
				stop();
			});
		}

		if (config.state && !config.state.done && !config.state.cancelled) {
			mode = 'poll';
			lastUpdated = config.state.updated;
			lastAdvanceAt = Date.now();
			if (config.state.stale && !config.state.busy && !config.state.scheduled) {
				paintInterrupted(config.state);
			} else {
				paintRunning(config.state);
			}
			schedulePoll(700);
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', bind);
	} else {
		bind();
	}
})();
