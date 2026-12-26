/**
 * Slice Backup admin screen.
 *
 * Plain JavaScript, no build step. Strings are translatable through wp.i18n.
 * Long operations run as server-side jobs; this script only starts them and
 * shows their progress, so they keep going if the page is closed.
 */
(function () {
	'use strict';

	var cfg = window.sliceBackupConfig || {};
	var i18n = window.wp && window.wp.i18n ? window.wp.i18n : null;
	var __ = i18n ? i18n.__ : function (s) { return s; };
	var _n = i18n ? i18n._n : function (s, p, n) { return n === 1 ? s : p; };
	var sprintf = i18n ? i18n.sprintf : function (s) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return s.replace(/%(\d+\$)?[sd]/g, function () { return String(args[i++]); });
	};
	var D = 'slice-backup';

	var $ = function (sel, ctx) { return (ctx || document).querySelector(sel); };
	var $$ = function (sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); };

	var state = {
		busy: false,
		bundles: null,
		cloud: null,
		sizes: null,
		selectedBundle: null,
		manifest: null,
		passphrase: '',
		uploadController: null,
		loadedTabs: {}
	};

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (key) {
			var value = attrs[key];
			if (value === null || value === undefined || value === false) {
				return;
			}
			if (key === 'text') {
				node.textContent = value;
			} else if (key === 'className') {
				node.className = value;
			} else if (key.indexOf('on') === 0 && typeof value === 'function') {
				node.addEventListener(key.slice(2).toLowerCase(), value);
			} else {
				node.setAttribute(key, value === true ? '' : value);
			}
		});
		(children || []).forEach(function (child) {
			if (child === null || child === undefined || child === false) {
				return;
			}
			node.appendChild(typeof child === 'string' ? document.createTextNode(child) : child);
		});
		return node;
	}

	function icon(name) {
		return el('span', { className: 'dashicons ' + name, 'aria-hidden': 'true' });
	}

	function formatBytes(bytes) {
		bytes = Number(bytes) || 0;
		var units = ['B', 'KB', 'MB', 'GB', 'TB'];
		var i = 0;
		while (bytes >= 1024 && i < units.length - 1) {
			bytes /= 1024;
			i++;
		}
		return (i === 0 ? bytes : bytes.toFixed(bytes < 10 ? 1 : 0)) + ' ' + units[i];
	}

	function formatDuration(seconds) {
		seconds = Math.max(0, Math.floor(seconds));
		var h = Math.floor(seconds / 3600);
		var m = Math.floor((seconds % 3600) / 60);
		var s = seconds % 60;
		return (h ? h + ':' + (m < 10 ? '0' : '') : '') + m + ':' + (s < 10 ? '0' : '') + s;
	}

	function componentLabel(key) {
		return cfg.components && cfg.components[key] ? cfg.components[key].label : key;
	}

	function delay(ms) {
		return new Promise(function (resolve) { window.setTimeout(resolve, ms); });
	}

	window.addEventListener('beforeunload', function (event) {
		if (state.uploadController) {
			event.preventDefault();
			event.returnValue = '';
		}
	});

	/* ------------------------------------------------------------------ */
	/* Server requests                                                     */
	/* ------------------------------------------------------------------ */

	function httpMessage(status, text) {
		if (status === 413) {
			return __('The server rejected the upload because it is too large. Try again; if it keeps failing, copy the backup file into the backup folder by FTP instead.', D);
		}
		if (status === 502 || status === 503 || status === 504 || status === 524) {
			return sprintf(__('The server did not respond in time (HTTP %d).', D), status);
		}
		if (text) {
			var plain = text.replace(/<style[\s\S]*?<\/style>|<script[\s\S]*?<\/script>/gi, '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
			if (plain) {
				return plain.length > 300 ? plain.slice(0, 300) + '…' : plain;
			}
		}
		return status ? sprintf(__('The server returned an error (HTTP %d).', D), status) : __('Unexpected server response.', D);
	}

	function request(action, data, options) {
		var body = new FormData();
		body.append('action', action);
		body.append('nonce', cfg.nonce || '');
		Object.keys(data || {}).forEach(function (key) {
			var value = data[key];
			if (value instanceof Blob) {
				body.append(key, value, 'chunk.bin');
			} else if (typeof value === 'boolean') {
				body.append(key, value ? '1' : '0');
			} else if (value !== undefined && value !== null) {
				body.append(key, String(value));
			}
		});

		return fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body,
			signal: options && options.signal
		}).catch(function (error) {
			if (error && error.name === 'AbortError') {
				throw error;
			}
			var e = new Error(__('Could not reach the server. Check your connection and try again.', D));
			e.network = true;
			throw e;
		}).then(function (response) {
			return response.text().then(function (text) {
				var json = null;
				try {
					json = JSON.parse(text);
				} catch (e) {
					var start = text.indexOf('{"success"');
					if (start !== -1) {
						try { json = JSON.parse(text.slice(start)); } catch (e2) { json = null; }
					}
				}

				if (json && typeof json === 'object' && 'success' in json) {
					if (json.success) {
						return json.data;
					}
					var err = new Error((json.data && json.data.message) || httpMessage(response.status));
					err.status = response.status;
					err.data = json.data || {};
					throw err;
				}

				var trimmed = text.trim();
				if (trimmed === '-1' || trimmed === '0') {
					throw new Error(__('Your session has expired. Reload the page and try again.', D));
				}
				var httpErr = new Error(httpMessage(response.status, text));
				httpErr.status = response.status;
				throw httpErr;
			});
		});
	}

	function formData(form) {
		var data = {};
		$$('input, select, textarea', form).forEach(function (field) {
			if (!field.name || field.disabled) {
				return;
			}
			if (field.type === 'checkbox') {
				data[field.name] = field.checked;
			} else if (field.type === 'radio') {
				if (field.checked) {
					data[field.name] = field.value;
				}
			} else {
				data[field.name] = field.value;
			}
		});
		return data;
	}

	/* ------------------------------------------------------------------ */
	/* Toasts & dialog                                                     */
	/* ------------------------------------------------------------------ */

	function toast(message, type) {
		type = type || 'success';
		var region = $('#slicebk-toasts');
		if (!region) {
			return;
		}
		var node = el('div', { className: 'slicebk-toast slicebk-toast--' + type, role: type === 'error' ? 'alert' : 'status' }, [
			icon(type === 'error' ? 'dashicons-warning' : (type === 'info' ? 'dashicons-info' : 'dashicons-yes-alt')),
			el('p', { text: message }),
			el('button', {
				type: 'button',
				className: 'slicebk-toast__close',
				'aria-label': __('Dismiss', D),
				onClick: function () { node.remove(); }
			}, [icon('dashicons-no-alt')])
		]);
		region.appendChild(node);
		if (type !== 'error') {
			window.setTimeout(function () { node.remove(); }, 6000);
		}
	}

	function confirmDialog(options) {
		var dialog = $('#slicebk-dialog');
		if (!dialog || typeof dialog.showModal !== 'function') {
			return Promise.resolve(window.confirm(options.message));
		}
		$('#slicebk-dialog-title').textContent = options.title;
		$('#slicebk-dialog-message').textContent = options.message;
		var confirmBtn = $('#slicebk-dialog-confirm');
		dialog.querySelector('button[value="cancel"]').textContent = options.cancelLabel || __('Cancel', D);
		confirmBtn.textContent = options.confirmLabel || __('Continue', D);
		confirmBtn.classList.toggle('slicebk-button-danger', !!options.danger);

		return new Promise(function (resolve) {
			dialog.returnValue = 'cancel';
			dialog.addEventListener('close', function onClose() {
				dialog.removeEventListener('close', onClose);
				resolve(dialog.returnValue === 'confirm');
			});
			dialog.showModal();
			// For destructive actions start on Cancel, so pressing Enter right away is safe.
			var cancelBtn = dialog.querySelector('button[value="cancel"]');
			(options.danger && cancelBtn ? cancelBtn : confirmBtn).focus();
		});
	}

	/**
	 * Says a short status message to screen readers (visually hidden live region).
	 */
	function announce(message) {
		var region = $('#slicebk-sr-status');
		if (region) {
			region.textContent = message;
		}
	}

	/* ------------------------------------------------------------------ */
	/* Tabs                                                                */
	/* ------------------------------------------------------------------ */

	var tabs = $$('.slicebk-tab');

	function activateTab(name, focus) {
		if (!tabs.some(function (t) { return t.dataset.tab === name; })) {
			name = 'home';
		}
		tabs.forEach(function (tab) {
			var selected = tab.dataset.tab === name;
			tab.setAttribute('aria-selected', selected ? 'true' : 'false');
			tab.tabIndex = selected ? 0 : -1;
			tab.classList.toggle('is-active', selected);
			var panel = document.getElementById(tab.getAttribute('aria-controls'));
			if (panel) {
				panel.hidden = !selected;
			}
			if (selected && focus) {
				tab.focus();
			}
		});
		if (window.history && window.history.replaceState) {
			window.history.replaceState(null, '', '#' + name);
		}
		onTabShown(name);
	}

	function onTabShown(name) {
		var first = !state.loadedTabs[name];
		state.loadedTabs[name] = true;
		if (name === 'home') {
			loadHomeStorage();
		}
		if (name === 'export' && first) {
			loadEstimate();
		}
		if (name === 'backups' || (name === 'import' && state.bundles === null)) {
			loadBackups();
		}
		if (name === 'system' && first) {
			runProbe();
		}
	}

	tabs.forEach(function (tab, index) {
		tab.addEventListener('click', function () { activateTab(tab.dataset.tab); });
		tab.addEventListener('keydown', function (event) {
			var next = null;
			if (event.key === 'ArrowRight') { next = tabs[(index + 1) % tabs.length]; }
			if (event.key === 'ArrowLeft') { next = tabs[(index - 1 + tabs.length) % tabs.length]; }
			if (event.key === 'Home') { next = tabs[0]; }
			if (event.key === 'End') { next = tabs[tabs.length - 1]; }
			if (next) {
				event.preventDefault();
				activateTab(next.dataset.tab, true);
			}
		});
	});

	document.addEventListener('click', function (event) {
		var go = event.target.closest('[data-go-tab]');
		if (go) {
			event.preventDefault();
			activateTab(go.getAttribute('data-go-tab'), true);
			var source = go.getAttribute('data-go-source');
			if (source) {
				// Cloud and link sources live under Advanced options, so open those first.
				var sourceButton = $('[data-source="' + source + '"]');
				if (sourceButton && sourceButton.classList.contains('slicebk-adv-only')) {
					Advanced.apply('import', true);
				}
				setSource(source);
			}
			// Optionally jump to one section of that tab, as the Settings section nav does.
			var section = go.getAttribute('data-go-section');
			var target = section ? document.getElementById(section) : null;
			if (target) {
				target.scrollIntoView({ behavior: 'smooth', block: 'start' });
			}
			var focusId = go.getAttribute('data-go-focus');
			var control = focusId ? document.getElementById(focusId) : null;
			if (control) {
				control.scrollIntoView({ block: 'center' });
				control.focus();
			}
		}
	});

	/* Home: only the list of backups on this server. Cloud storage is not contacted from Home. */
	function loadHomeStorage() {
		var out = $('#slicebk-home-storage');
		if (!out) {
			return;
		}
		request('slice_backup_list').then(function (data) {
			var count = (data.bundles || []).length;
			/* translators: 1: total size, 2: number of backups. */
			out.textContent = sprintf(_n('%1$s (%2$d backup)', '%1$s (%2$d backups)', count, D), count ? data.totalSize : '0 B', count);
		}).catch(function (error) {
			out.textContent = sprintf(__('Could not read the backup folder: %s', D), error.message);
		});
	}

	/* ------------------------------------------------------------------ */
	/* Jobs                                                               */
	/* ------------------------------------------------------------------ */

	var jobTitles = {
		export: __('Creating backup', D),
		restore: __('Restoring', D),
		upload: __('Uploading to cloud storage', D),
		download: __('Downloading from cloud storage', D),
		pull: __('Fetching from the other site', D),
		link_import: __('Fetching from the link', D)
	};

	var Jobs = {
		current: null,
		token: '',
		handlers: {},
		timer: null,
		announced: '',

		/**
		 * Starts a job on the server and follows it until it ends.
		 * onDone receives the finished job; onEnd always runs.
		 */
		start: function (type, data, handlers) {
			if (Jobs.current) {
				toast(__('Another job is running. Wait for it to finish.', D), 'error');
				return Promise.resolve();
			}
			var payload = Object.assign({ type: type }, data || {});
			return request('slice_backup_job_start', payload).then(function (job) {
				Jobs.follow(job, job.token, handlers || {});
				Jobs.reveal();
			});
		},

		/**
		 * Scrolls to the progress card after a click started a job: the card is at the top of the
		 * page, the start buttons are further down.
		 */
		reveal: function () {
			var card = $('#slicebk-job');
			var box = card.getBoundingClientRect();
			if (box.top < 50 || box.bottom > window.innerHeight) { // 50: the WordPress toolbar covers the top.
				var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
				card.scrollIntoView({ behavior: still ? 'auto' : 'smooth', block: 'start' });
			}
		},

		follow: function (job, token, handlers) {
			Jobs.current = job;
			Jobs.token = token;
			Jobs.handlers = handlers;
			state.busy = true;
			hideJobNotice();
			Jobs.render(job);
			$('#slicebk-job').hidden = false;
			Jobs.startClock(job.created);
			setStartButtons();
			Jobs.loop();
		},

		loop: function () {
			var errors = 0;
			var step = function () {
				if (!Jobs.current) {
					return Promise.resolve();
				}
				return request('slice_backup_job_tick', { job: Jobs.current.id, token: Jobs.token }).then(function (job) {
					errors = 0;
					Jobs.current = job;
					Jobs.render(job);
					if (job.status === 'running') {
						return delay(500).then(step);
					}
					return Jobs.end(job);
				}).catch(function (error) {
					errors++;
					if (error.status === 403 && !error.network) {
						return Jobs.end({ status: 'failed', error: error.message, type: Jobs.current.type });
					}
					// The server records a crashed step and continues it in smaller pieces, and the
					// job may still be running there, so never give up: keep checking, more slowly.
					if (errors >= 40) {
						$('#slicebk-job-detail').textContent = sprintf(__('No answer from the server for a while (%s). The job may still be running there; checking again every 30 seconds. You can cancel it.', D), error.message || __('connection problem', D));
						return delay(30000).then(step);
					}
					$('#slicebk-job-detail').textContent = sprintf(__('%1$s Retrying (%2$d)…', D), error.message || __('Connection problem.', D), errors);
					return delay(Math.min(15000, 1000 * errors)).then(step);
				});
			};
			step();
		},

		render: function (job) {
			var p = job.progress || {};
			var percent = Math.max(0, Math.min(100, Number(p.percent) || 0));
			$('#slicebk-job-title').textContent = jobTitles[job.type] || '';
			$('#slicebk-job-label').textContent = p.label || '';
			$('#slicebk-job-detail').textContent = [p.detail || '', job.recovery || ''].filter(Boolean).join(' · ');
			$('#slicebk-job-percent').textContent = Math.floor(percent) + '%';
			var bar = $('#slicebk-job-bar');
			bar.setAttribute('aria-valuenow', String(Math.floor(percent)));
			bar.firstElementChild.style.width = percent + '%';

			// Screen readers hear only milestones (a new step or each quarter), not every
			// update; the visible card keeps updating as before. The end result is
			// announced by the toast.
			var milestone = (job.type || '') + '|' + (p.label || '') + '|' + Math.floor(percent / 25);
			if (milestone !== Jobs.announced) {
				Jobs.announced = milestone;
				/* translators: 1: job, for example "Creating backup", 2: current step, 3: percent done. */
				announce(sprintf(__('%1$s: %2$s, %3$d%% done.', D), jobTitles[job.type] || '', p.label || '', Math.floor(percent)));
			}
		},

		startClock: function (created) {
			window.clearInterval(Jobs.timer);
			var start = created ? created * 1000 : Date.now();
			var target = $('#slicebk-job-elapsed');
			var tick = function () { target.textContent = formatDuration((Date.now() - start) / 1000); };
			tick();
			Jobs.timer = window.setInterval(tick, 1000);
		},

		end: function (job) {
			window.clearInterval(Jobs.timer);
			var handlers = Jobs.handlers;
			Jobs.current = null;
			Jobs.token = '';
			Jobs.announced = '';
			state.busy = false;
			$('#slicebk-job').hidden = true;
			setStartButtons();

			if (job.status === 'done') {
				if (handlers.onDone) {
					handlers.onDone(job);
				} else {
					toast(__('Finished.', D));
				}
				// Warnings stay on screen until dismissed: a short-lived message is easy to miss.
				if ((job.warnings || []).length) {
					showJobNotice(job);
				}
			} else if (job.status === 'cancelled') {
				toast(__('Cancelled.', D), 'info');
				if (job.type === 'restore') {
					showRestoreOutcome(job);
				}
			} else {
				if (job.type === 'restore') {
					showRestoreOutcome(job);
				}
				showJobNotice(job);
			}
			if (handlers.onEnd) {
				handlers.onEnd(job);
			}
			state.bundles = null;
			if (!$('#slicebk-panel-backups').hidden) {
				loadBackups();
			}
		},

		resume: function () {
			request('slice_backup_job_status').then(function (data) {
				var job = data.job;
				if (job && job.status === 'running' && job.token) {
					Jobs.follow(job, job.token, handlersFor(job.type));
					if (job.stalled) {
						toast(__('A job had stopped and is being resumed.', D), 'info');
					}
				}
			}).catch(function () { /* Nothing running. */ });
		}
	};

	/* What to do after a job fails, by job type. The reason itself comes from the server. */
	var jobNextSteps = {
		export: __('Check the System tab for anything marked Failed or Warning and make sure the server has free space, then create the backup again.', D),
		restore: __('Read what happened on the Restore tab. If "Undo this restore" is offered there, you can use it to go back. Fix the cause, then restore again.', D),
		upload: __('Check Settings > Cloud storage with "Test connection", then upload the backup again from Saved backups.', D),
		download: __('Check Settings > Cloud storage with "Test connection", then download the backup again.', D),
		pull: __('Make sure the transfer key is still active on the other site and that it is not busy, then try again.', D),
		link_import: __('Make sure the link is shared with anyone who has it and points to a backup file, then try again.', D)
	};

	function hideJobNotice() {
		var box = $('#slicebk-job-notice');
		if (box) {
			box.hidden = true;
		}
	}

	/* A message that stays until dismissed: why a job failed and what to do, or its warnings. */
	function showJobNotice(job) {
		var box = $('#slicebk-job-notice');
		if (!box) {
			return;
		}
		var failed = job.status !== 'done';
		var name = jobTitles[job.type] || __('Job', D);
		box.className = 'slicebk-card slicebk-notice ' + (failed ? 'is-fail' : 'is-warn');
		box.textContent = '';
		box.appendChild(el('h2', { className: 'slicebk-card__title' }, [
			icon(failed ? 'dashicons-dismiss' : 'dashicons-warning'),
			/* translators: %s: job, for example "Creating backup". */
			sprintf(failed ? __('%s: failed', D) : __('%s: finished with warnings', D), name)
		]));
		if (failed) {
			box.appendChild(el('p', { text: job.error || __('The job failed.', D) }));
		}
		if ((job.warnings || []).length) {
			box.appendChild(el('ul', { className: 'slicebk-notice__list' }, job.warnings.map(function (w) { return el('li', { text: w }); })));
		}
		if (failed && jobNextSteps[job.type]) {
			box.appendChild(el('p', {}, [el('strong', { text: __('What to do next:', D) + ' ' }), jobNextSteps[job.type]]));
		}
		box.appendChild(el('p', { className: 'slicebk-inline' }, [
			failed ? el('button', { type: 'button', className: 'button', 'data-go-tab': 'system', text: __('Open system checks', D) }) : null,
			el('button', { type: 'button', className: 'button', text: __('Dismiss', D), onClick: hideJobNotice })
		]));
		box.hidden = false;
		announce(box.querySelector('h2').textContent + (failed && job.error ? '. ' + job.error : ''));
		box.focus();
	}

	var cancelBtn = $('#slicebk-job-cancel');
	if (cancelBtn) {
		cancelBtn.addEventListener('click', function () {
			confirmDialog({
				title: __('Cancel this job?', D),
				message: __('Cancelling a backup removes its unfinished files. Cancelling a restore before the switch-over leaves this site\'s database, plugins and themes as they were. After the switch-over, the restored site stays live and you can still undo it. Media and other files copied straight into place stay as they are.', D),
				confirmLabel: __('Cancel job', D),
				cancelLabel: __('Keep running', D),
				danger: true
			}).then(function (ok) {
				if (ok) {
					// The job token works even after a restore has logged this browser out.
					var running = Jobs.current;
					request('slice_backup_job_cancel', running ? { job: running.id, token: Jobs.token } : {}).catch(function (e) { toast(e.message, 'error'); });
				}
			});
		});
	}

	function handlersFor(type) {
		if (type === 'export') {
			return { onDone: showExportResult };
		}
		if (type === 'restore') {
			return { onDone: showRestoreResult };
		}
		if (type === 'download' || type === 'pull' || type === 'link_import') {
			return { onDone: afterCloudDownload };
		}
		return {
			onDone: function () { toast(__('Uploaded to cloud storage.', D)); state.cloud = null; }
		};
	}

	function setStartButtons() {
		['#slicebk-export-start', '#slicebk-cloud-fetch', '#slicebk-schedule-now', '#slicebk-push-start'].forEach(function (sel) {
			var b = $(sel);
			if (b) {
				b.classList.toggle('is-busy', state.busy);
			}
		});
		updateExportSummary();
		updateRestoreButton();
	}

	/* ------------------------------------------------------------------ */
	/* Back up                                                             */
	/* ------------------------------------------------------------------ */

	var exportForm = $('#slicebk-export-form');
	var componentKeys = Object.keys(cfg.components || {});

	function componentBox(key) {
		return exportForm ? exportForm.querySelector('input[name="include_' + key + '"]') : null;
	}

	function selectedComponents() {
		return componentKeys.filter(function (key) {
			var box = componentBox(key);
			return box && box.checked;
		});
	}

	function applyPreset(preset) {
		var list = (cfg.presets || {})[preset];
		if (!list) {
			return;
		}
		componentKeys.forEach(function (key) {
			var box = componentBox(key);
			if (box) {
				box.checked = list.indexOf(key) !== -1;
			}
		});
	}

	function detectPreset() {
		var chosen = selectedComponents().slice().sort().join(',');
		var presets = cfg.presets || {};
		var match = 'custom';
		Object.keys(presets).forEach(function (name) {
			if (presets[name].slice().sort().join(',') === chosen) {
				match = name;
			}
		});
		return match;
	}

	function updateExportSummary() {
		if (!exportForm) {
			return;
		}
		var chosen = selectedComponents();
		var list = $('#slicebk-export-summary');
		list.textContent = '';

		var total = 0;
		var partial = false;
		var known = !!state.sizes;

		chosen.forEach(function (key) {
			var size = state.sizes && state.sizes[key];
			if (size) {
				total += Number(size.bytes) || 0;
				partial = partial || size.partial;
			}
			list.appendChild(el('li', {}, [
				icon(cfg.components[key].icon),
				el('span', { text: componentLabel(key) }),
				el('span', { className: 'slicebk-muted', text: size ? (size.partial ? '≥ ' : '') + formatBytes(size.bytes) : '' })
			]));
		});

		var encrypt = $('#slicebk-export-encrypt');
		var upload = $('#slicebk-export-upload');
		if (encrypt && encrypt.checked) {
			list.appendChild(el('li', {}, [icon('dashicons-lock'), el('span', { text: __('Encrypted (AES-256)', D) }), el('span')]));
		}
		if (upload && upload.checked) {
			list.appendChild(el('li', {}, [icon('dashicons-cloud-upload'), el('span', { text: __('Copy in cloud storage', D) }), el('span')]));
		}
		$('#slicebk-export-passphrase-row').hidden = !(encrypt && encrypt.checked);
		$('#slicebk-export-delete-row').hidden = !(upload && upload.checked);

		updateExportBasicNote();
		updatePushSummary();

		$('#slicebk-contents-count').textContent = sprintf(__('%1$d of %2$d selected', D), chosen.length, componentKeys.length);
		$('#slicebk-export-estimate').textContent = !chosen.length ? '—' : (known ? (partial ? '≥ ' : '') + formatBytes(total) : __('Calculating…', D));
		var space = $('#slicebk-space-note');
		if (space) {
			var free = state.freeBytes;
			var short = typeof free === 'number' && total > free;
			space.hidden = typeof free !== 'number';
			space.className = short ? 'slicebk-error-text' : 'slicebk-muted slicebk-small';
			space.textContent = typeof free !== 'number' ? '' : sprintf(short
				/* translators: %s: free disk space. */
				? __('Warning: only %s is free on this server, so this backup may not fit. Include less, or free some space first.', D)
				: __('Free space on this server: %s', D), formatBytes(free));
		}
		$('#slicebk-config-warning').hidden = chosen.indexOf('root_files') === -1 || (encrypt && encrypt.checked);
		$('#slicebk-export-empty').hidden = chosen.length > 0;
		$('#slicebk-export-start').disabled = chosen.length === 0 || state.busy;

		$$('.slicebk-component', exportForm).forEach(function (label) {
			var box = label.querySelector('input');
			label.classList.toggle('is-checked', box.checked);
		});
	}

	/* Lists anything that is switched on under Advanced options, so Basic never applies it silently. */
	function updateExportBasicNote() {
		var note = $('#slicebk-export-basic-note');
		if (!note) {
			return;
		}
		var toggle = $('[data-adv="export"]');
		var open = !!toggle && toggle.getAttribute('aria-expanded') === 'true';
		var parts = [];
		var type = exportForm.querySelector('input[name="export_type"]:checked');
		if (type && type.closest('#slicebk-adv-export')) {
			var title = type.closest('label').querySelector('strong');
			parts.push(sprintf(__('Backup type: %s', D), title ? title.textContent : type.value));
		}
		var encrypt = $('#slicebk-export-encrypt');
		var upload = $('#slicebk-export-upload');
		if (encrypt && encrypt.checked) {
			parts.push(__('encrypted', D));
		}
		if (upload && upload.checked) {
			parts.push(__('a copy is sent to cloud storage', D));
			if (exportForm.delete_local && exportForm.delete_local.checked) {
				parts.push(__('the server copy is deleted after the upload', D));
			}
		}
		if (!exportForm.exclude_spam.checked || exportForm.exclude_revisions.checked || !exportForm.exclude_transients.checked) {
			parts.push(__('the "make the backup smaller" choices were changed', D));
		}
		note.hidden = open || !parts.length;
		note.textContent = parts.length ? sprintf(__('Also applied from your Advanced options: %s.', D), parts.join('; ')) : '';
	}

	/* The Migration tab sends with the Back up tab's choices, so it lists them next to the button. */
	function updatePushSummary() {
		var out = $('#slicebk-push-summary');
		if (!out) {
			return;
		}
		var type = exportForm.querySelector('input[name="export_type"]:checked');
		var title = type ? type.closest('label').querySelector('strong').textContent : '';
		var parts = [sprintf(__('Backup type: %s', D), title)];
		var encrypt = $('#slicebk-export-encrypt');
		var upload = $('#slicebk-export-upload');
		var mode = exportForm.querySelector('input[name="multisite_mode"]:checked');
		if (mode && mode.value === 'subsite') {
			var site = $('#slicebk-subsite');
			parts.push(site && site.selectedIndex >= 0 ? site.options[site.selectedIndex].textContent : __('One site', D));
		}
		if (encrypt && encrypt.checked) {
			parts.push(__('encrypted', D));
		}
		if (upload && upload.checked) {
			parts.push(__('a copy is sent to cloud storage', D));
			if (exportForm.delete_local && exportForm.delete_local.checked) {
				parts.push(__('the server copy is deleted after the upload', D));
			}
		}
		if (!exportForm.exclude_spam.checked || exportForm.exclude_revisions.checked || !exportForm.exclude_transients.checked) {
			parts.push(__('the "make the backup smaller" choices were changed', D));
		}
		out.textContent = sprintf(__('Will send: %s.', D), parts.join('; '));
	}

	function loadEstimate() {
		request('slice_backup_estimate').then(function (data) {
			state.sizes = data.sizes || {};
			state.freeBytes = typeof data.freeBytes === 'number' ? data.freeBytes : null;
			Object.keys(state.sizes).forEach(function (key) {
				var target = exportForm.querySelector('[data-size-for="' + key + '"]');
				if (target) {
					var size = state.sizes[key];
					target.textContent = (size.partial ? '≥ ' : '') + formatBytes(size.bytes);
				}
			});
			updateExportSummary();
		}).catch(function () {
			state.sizes = {};
			$$('[data-size-for]', exportForm).forEach(function (node) { node.textContent = ''; });
			updateExportSummary();
		});
	}

	function showExportResult(job) {
		var res = job.result || {};
		var card = $('#slicebk-export-result');
		$('#slicebk-export-result-name').textContent = res.bundleFile || '';
		$('#slicebk-export-result-size').textContent = res.formattedSize || '';
		var badges = $('#slicebk-export-result-badges');
		badges.textContent = '';
		if (res.encrypted) {
			badges.appendChild(el('span', { className: 'slicebk-chip' }, [icon('dashicons-lock'), __('Encrypted', D)]));
		}
		if (res.uploaded) {
			badges.appendChild(el('span', { className: 'slicebk-chip' }, [icon('dashicons-cloud-saved'), __('In cloud storage', D)]));
		}
		if (res.pushedTo) {
			var host = res.pushedTo.replace(/^https?:\/\//, '').replace(/\/$/, '');
			badges.appendChild(el('span', { className: 'slicebk-chip slicebk-chip--accent' }, [icon('dashicons-randomize'), res.remoteRestored ? sprintf(__('Restored on %s', D), host) : sprintf(__('Sent to %s', D), host)]));
			if (res.remoteRestored) {
				toast(sprintf(__('The site was restored on %s. Log in there with an account from this site.', D), host), 'info');
			}
		}
		// job.bundleUrl is built fresh for this browser; res.downloadUrl is a snapshot from
		// whichever request finished the job (which can be an unauthenticated background
		// tick) and its nonce may not verify for the person viewing this page.
		var bundleUrl = job.bundleUrl || res.downloadUrl;
		var download = $('#slicebk-export-download');
		download.hidden = !bundleUrl;
		if (bundleUrl) {
			download.href = bundleUrl;
		}
		card.hidden = false;
		updateHomeAfterBackup();
		activateTab('export');
		card.focus();
		flowEvent(res.pushedTo ? 'push' : 'export');
		toast(res.localDeleted ? __('Backup uploaded to cloud storage; the server copy was removed.', D) : __('Backup created.', D));
		if (res.deletedOldBundles && res.deletedOldBundles.length) {
			toast(sprintf(_n('%d older backup was removed by the retention rules.', '%d older backups were removed by the retention rules.', res.deletedOldBundles.length, D), res.deletedOldBundles.length), 'info');
		}
	}

	/* The Home status was built when the page loaded, so bring it up to date after a backup. */
	function updateHomeAfterBackup() {
		var last = $('#slicebk-home-last');
		if (!last) {
			return;
		}
		last.textContent = '';
		last.appendChild(el('span', { className: 'slicebk-badge slicebk-badge--ok', text: __('OK', D) }));
		last.appendChild(el('p', { className: 'slicebk-tile__value', text: __('Just now', D) }));
		$('#slicebk-home-headline').textContent = __('A new backup was created', D);
		$('#slicebk-home-summary').textContent = __('Reload this page to update the full status.', D);
	}

	if (exportForm) {
		applyPreset('full');

		exportForm.addEventListener('change', function (event) {
			var target = event.target;
			if (target.name === 'export_type') {
				if (target.value === 'custom') {
					$('#slicebk-export-contents').open = true;
				} else {
					applyPreset(target.value);
				}
			} else if (target.dataset.component) {
				var radio = exportForm.querySelector('input[name="export_type"][value="' + detectPreset() + '"]');
				if (radio) {
					radio.checked = true;
				}
			} else if (target.name === 'multisite_mode') {
				$('#slicebk-subsite-options').hidden = target.value !== 'subsite';
			}
			updateExportSummary();
		});

		exportForm.addEventListener('submit', function (event) {
			event.preventDefault();
			submitExport(null);
		});

		// push is null for a backup, or the other site's key and restore choice.
		function submitExport(push) {
			var chosen = selectedComponents();
			if (!chosen.length || state.busy) {
				return;
			}
			var f = formData(exportForm);
			if (f.encrypt && f.passphrase && f.passphrase.length < 8) {
				toast(__('The passphrase must be at least 8 characters.', D), 'error');
				return;
			}
			if (f.encrypt && !f.passphrase && !(cfg.settings && cfg.settings.encryption.has_passphrase)) {
				toast(__('Enter a passphrase to encrypt this backup.', D), 'error');
				return;
			}

			var data = {
				export_type: (f.export_type === 'files_only' ? 'custom' : f.export_type) || 'custom',
				exclude_spam: !!f.exclude_spam,
				exclude_revisions: !!f.exclude_revisions,
				exclude_transients: !!f.exclude_transients,
				encrypt: !!f.encrypt,
				passphrase: f.encrypt ? (f.passphrase || '') : '',
				upload: !!f.upload,
				delete_local: !!f.upload && !!f.delete_local,
				push: !!push,
				push_key: push ? push.key : '',
				push_restore: !!push && push.restore
			};
			if (data.push && !data.push_key) {
				toast(__('Paste the transfer key of the other site.', D), 'error');
				return;
			}
			if (data.push && data.push_restore) {
				confirmOverwriteAndSend(data);
				return;
			}
			startExportJob(data);
		}

		/* Overwriting another site: ask it who it is, then name it and what is replaced there. */
		function confirmOverwriteAndSend(data) {
			var button = $('#slicebk-push-start');
			button.disabled = true;
			request('slice_backup_peer_check', { key: data.push_key }).then(function (info) {
				button.disabled = false;
				if (info.busy) {
					toast(__('The other site is busy with another backup or restore. Try again when it has finished.', D), 'error');
					return;
				}
				var chosen = selectedComponents();
				var parts = chosen.filter(function (key) { return key !== 'root_files' && key !== 'wp_core'; }).map(componentLabel);
				var message = [
					/* translators: 1: other site's name, 2: its address, 3: this site's address. */
					sprintf(__('%1$s (%2$s) will be overwritten with a copy of %3$s.', D), info.name || info.site, info.site, cfg.siteUrl),
					/* translators: %s: list of parts, for example "Database, Plugins". */
					sprintf(__('Replaced there: %s.', D), parts.join(', '))
				];
				if (chosen.indexOf('db') !== -1) {
					message.push(__('Its users are replaced too: log in there with an account from this site.', D));
				}
				message.push(__('WordPress core and server config files are not applied there. This cannot be undone from this screen.', D));
				confirmDialog({
					title: __('Overwrite the other site?', D),
					message: message.join('\n\n'),
					confirmLabel: __('Send and restore', D),
					danger: true
				}).then(function (ok) {
					if (ok) {
						startExportJob(data);
					}
				});
			}).catch(function (error) {
				button.disabled = false;
				toast(error.message, 'error');
			});
		}

		function startExportJob(data) {
			var f = formData(exportForm);
			var chosen = selectedComponents();
			componentKeys.forEach(function (key) {
				data['include_' + key] = chosen.indexOf(key) !== -1;
			});
			if (f.multisite_mode) {
				data.multisite_mode = f.multisite_mode;
				data.subsite_id = f.subsite_id || '';
				data.convert_subsite_standalone = !!f.convert_subsite_standalone;
			}

			$('#slicebk-export-result').hidden = true;
			Jobs.start('export', data, handlersFor('export')).catch(function (error) {
				toast(error.message, 'error');
			});
		}

		var pushCheck = $('#slicebk-push-check');
		if (pushCheck) {
			pushCheck.addEventListener('click', function () {
				checkPeerKey($('#slicebk-push-key').value, $('#slicebk-push-check-result'), pushCheck);
			});
		}

		var pushStart = $('#slicebk-push-start');
		if (pushStart) {
			pushStart.addEventListener('click', function () {
				var key = $('#slicebk-push-key').value.trim();
				if (!key) {
					toast(__('Paste the transfer key of the other site.', D), 'error');
					return;
				}
				if (!selectedComponents().length) {
					toast(__('Select at least one item.', D), 'error');
					return;
				}
				submitExport({ key: key, restore: $('#slicebk-push-restore').checked });
			});
		}

		updateExportSummary();
	}

	/**
	 * Verifies a transfer key against the other site and shows who it belongs to.
	 */
	function checkPeerKey(key, out, button) {
		key = (key || '').trim();
		if (!key) {
			out.className = 'slicebk-test-result is-fail';
			out.textContent = __('Paste the transfer key of the other site.', D);
			return Promise.resolve(null);
		}
		button.disabled = true;
		out.className = 'slicebk-test-result';
		out.textContent = __('Checking…', D);
		return request('slice_backup_peer_check', { key: key }).then(function (info) {
			out.className = 'slicebk-test-result ' + (info.busy ? 'is-fail' : 'is-ok');
			out.textContent = sprintf(__('Connected to %1$s (%2$s) — WordPress %3$s, PHP %4$s, plugin %5$s.', D), info.name || '', info.site, info.wp, info.php, info.version) +
				(info.busy ? ' ' + __('It is busy with another backup or restore right now.', D) : '');
			return info;
		}).catch(function (error) {
			out.className = 'slicebk-test-result is-fail';
			out.textContent = error.message;
			return null;
		}).then(function (info) {
			button.disabled = false;
			return info;
		});
	}

	/* ------------------------------------------------------------------ */
	/* Backups list                                                        */
	/* ------------------------------------------------------------------ */

	function loadBackups() {
		var loading = $('#slicebk-backups-loading');
		loading.hidden = false;
		var local = request('slice_backup_list').then(function (data) {
			state.bundles = data.bundles || [];
			state.currentSiteUrl = data.currentSiteUrl;
			state.totalSize = data.totalSize;
		});
		var cloud = cfg.cloudReady ? request('slice_backup_cloud_list').then(function (data) {
			state.cloud = data.items || [];
			state.cloudLabel = data.label || '';
		}).catch(function (error) {
			state.cloud = [];
			toast(sprintf(__('Could not list cloud storage: %s', D), error.message), 'error');
		}) : Promise.resolve();

		return Promise.all([local, cloud]).then(function () {
			renderBackups();
			fillSavedSelect();
			fillCloudSelect();
		}).catch(function (error) {
			toast(error.message, 'error');
		}).then(function () {
			loading.hidden = true;
		});
	}

	function chips(components) {
		var wrap = el('span', { className: 'slicebk-chips' });
		(components || []).forEach(function (key) {
			wrap.appendChild(el('span', { className: 'slicebk-chip', title: componentLabel(key) }, [icon(cfg.components[key] ? cfg.components[key].icon : 'dashicons-media-default'), el('span', { text: componentLabel(key) })]));
		});
		return wrap;
	}

	function mergedBackups() {
		var byName = {};
		(state.bundles || []).forEach(function (b) {
			byName[b.filename] = { name: b.filename, local: b, cloud: null };
		});
		(state.cloud || []).forEach(function (c) {
			if (byName[c.filename]) {
				byName[c.filename].cloud = c;
			} else {
				byName[c.filename] = { name: c.filename, local: null, cloud: c };
			}
		});
		return Object.keys(byName).map(function (k) { return byName[k]; }).sort(function (a, b) {
			var ta = a.local ? a.local.created : a.cloud.modified;
			var tb = b.local ? b.local.created : b.cloud.modified;
			return tb - ta;
		});
	}

	function renderBackups() {
		var body = $('#slicebk-backups-body');
		var table = $('#slicebk-backups-table');
		var empty = $('#slicebk-backups-empty');
		var query = ($('#slicebk-backups-search').value || '').toLowerCase().trim();
		body.textContent = '';

		var all = mergedBackups();
		var cloudCount = (state.cloud || []).length;
		$('#slicebk-backups-meta').textContent = all.length
			? sprintf(_n('%1$d backup on this server · %2$s', '%1$d backups on this server · %2$s', (state.bundles || []).length, D), (state.bundles || []).length, state.totalSize || '0 B') +
				(cfg.cloudReady ? ' · ' + sprintf(__('%1$d in cloud storage (%2$s)', D), cloudCount, state.cloudLabel || '') : '')
			: '';

		var list = all.filter(function (row) {
			if (!query) {
				return true;
			}
			var m = row.local && row.local.manifest;
			return (row.name + ' ' + (m ? m.siteurl : '') + ' ' + (row.local ? row.local.createdDate : row.cloud.modifiedDate)).toLowerCase().indexOf(query) !== -1;
		});

		list.forEach(function (row) {
			var b = row.local;
			var m = b && b.manifest;
			var source = m && m.siteurl ? m.siteurl.replace(/^https?:\/\//, '') : '';
			var fromHere = m && state.currentSiteUrl && m.siteurl.replace(/\/$/, '') === state.currentSiteUrl;
			var encrypted = (b && b.encrypted) || /\.slicebk$/.test(row.name);
			var scheduled = /-auto-(site\d+-)?(full-core|full|db|media|custom|bundle)-\d{8}-\d{6}-[a-z0-9-]+\.(zip|slicebk)$/.test(row.name);

			var nameCell = el('td', {}, [
				el('strong', { className: 'slicebk-filename', text: row.name }),
				el('span', { className: 'slicebk-muted slicebk-small slicebk-block' }, [
					b ? (m ? (fromHere ? __('This site', D) : sprintf(__('From %s', D), source)) : (encrypted ? __('Unlock to see', D) : __('Unknown source', D))) : __('Only in cloud storage', D)
				])
			]);
			var badges = el('span', { className: 'slicebk-chips' });
			if (encrypted) {
				badges.appendChild(el('span', { className: 'slicebk-chip slicebk-chip--accent' }, [icon('dashicons-lock'), __('Encrypted', D)]));
			}
			if (scheduled) {
				badges.appendChild(el('span', { className: 'slicebk-chip' }, [icon('dashicons-clock'), __('Scheduled', D)]));
			}
			if (row.name.indexOf('-preupdate-') !== -1) {
				badges.appendChild(el('span', { className: 'slicebk-chip' }, [icon('dashicons-update'), __('Recovery point', D)]));
			}
			var verification = b && b.verification;
			if (verification && verification.level !== 'none') {
				var verifyText = {
					verified: __('Verified', D),
					partial: __('Verified (partial)', D),
					failed: __('Verification failed', D)
				}[verification.level];
				var verifyIcon = verification.level === 'failed' ? 'dashicons-warning' : 'dashicons-yes-alt';
				var verifyChip = el('span', { className: 'slicebk-chip slicebk-chip--verify-' + verification.level }, [icon(verifyIcon), verifyText]);
				if (verification.at) {
					verifyChip.title = sprintf(__('Checked %s', D), verification.at);
				}
				badges.appendChild(verifyChip);
			}
			nameCell.appendChild(badges);

			var where = el('span', { className: 'slicebk-chips' });
			if (b) {
				where.appendChild(el('span', { className: 'slicebk-chip' }, [icon('dashicons-database'), __('Server', D)]));
			}
			if (row.cloud) {
				where.appendChild(el('span', { className: 'slicebk-chip slicebk-chip--accent' }, [icon('dashicons-cloud-saved'), __('Cloud', D)]));
			}

			var actions = [];
			if (b) {
				actions.push(el('a', { className: 'button button-small', href: b.downloadUrl }, [icon('dashicons-download'), el('span', { className: 'slicebk-hide-sm', text: __('Download', D) })]));
				actions.push(el('button', { type: 'button', className: 'button button-small', onClick: function () { useSavedBundle(row.name); } }, [icon('dashicons-backup'), el('span', { className: 'slicebk-hide-sm', text: __('Restore', D) })]));
				if (cfg.cloudReady && !row.cloud) {
					actions.push(el('button', {
						type: 'button',
						className: 'button button-small',
						title: __('Upload to cloud storage', D),
						onClick: function () {
							Jobs.start('upload', { filename: row.name }, handlersFor('upload')).catch(function (e) { toast(e.message, 'error'); });
						}
					}, [icon('dashicons-cloud-upload'), el('span', { className: 'slicebk-hide-sm', text: __('To cloud', D) })]));
				}
				actions.push(el('button', {
					type: 'button',
					className: 'button button-small slicebk-button-ghost-danger',
					'aria-label': sprintf(__('Delete %s from this server', D), row.name),
					title: __('Delete from this server', D),
					onClick: function () { deleteBundle(row.name, false); }
				}, [icon('dashicons-trash'), el('span', { className: 'slicebk-sm-only', 'aria-hidden': 'true', text: __('Delete from server', D) })]));
			} else {
				actions.push(el('button', {
					type: 'button',
					className: 'button button-small',
					onClick: function () { fetchFromCloud(row.name); }
				}, [icon('dashicons-download'), el('span', { className: 'slicebk-hide-sm', text: __('Download to server', D) })]));
			}
			if (row.cloud) {
				actions.push(el('button', {
					type: 'button',
					className: 'button button-small slicebk-button-ghost-danger',
					'aria-label': sprintf(__('Delete %s from cloud storage', D), row.name),
					title: __('Delete from cloud storage', D),
					onClick: function () { deleteBundle(row.name, true); }
				}, [icon('dashicons-cloud'), icon('dashicons-trash'), el('span', { className: 'slicebk-sm-only', 'aria-hidden': 'true', text: __('Delete from cloud', D) })]));
			}

			body.appendChild(el('tr', {}, [
				nameCell,
				el('td', {}, [m ? chips(m.components) : el('span', { className: 'slicebk-muted', text: encrypted ? __('Unlock to see', D) : '—' })]),
				el('td', { className: 'slicebk-num', text: b ? b.formattedSize : row.cloud.formattedSize }),
				el('td', { text: b ? b.createdDate : row.cloud.modifiedDate }),
				el('td', {}, [where]),
				el('td', { className: 'slicebk-actions-col' }, actions)
			]));
		});

		table.hidden = list.length === 0;
		empty.hidden = list.length !== 0;
		$('#slicebk-backups-empty-title').textContent = all.length ? __('No backups match your search', D) : __('No backups yet', D);
	}

	function deleteBundle(filename, fromCloud) {
		confirmDialog({
			title: fromCloud ? __('Delete from cloud storage?', D) : __('Delete backup?', D),
			message: sprintf(fromCloud ? __('“%s” will be permanently deleted from your cloud storage. A copy on this server, if there is one, is not affected.', D) : __('“%s” will be permanently deleted from this server. A copy in cloud storage, if there is one, is not affected.', D), filename),
			confirmLabel: __('Delete', D),
			danger: true
		}).then(function (ok) {
			if (!ok) {
				return;
			}
			request(fromCloud ? 'slice_backup_cloud_delete' : 'slice_backup_delete', { file: filename }).then(function () {
				toast(__('Deleted.', D));
				loadBackups();
			}).catch(function (error) {
				toast(error.message, 'error');
			});
		});
	}

	var search = $('#slicebk-backups-search');
	if (search) {
		search.addEventListener('input', renderBackups);
		$('#slicebk-backups-refresh').addEventListener('click', loadBackups);
	}

	/* ------------------------------------------------------------------ */
	/* Restore: choose a bundle                                            */
	/* ------------------------------------------------------------------ */

	function setSource(source) {
		$$('[data-source]').forEach(function (button) {
			var active = button.dataset.source === source;
			button.classList.toggle('is-active', active);
			button.setAttribute('aria-pressed', active ? 'true' : 'false');
		});
		['upload', 'saved', 'cloud', 'link'].forEach(function (s) {
			var node = $('#slicebk-source-' + s);
			if (node) {
				node.hidden = s !== source;
			}
		});
		if (source === 'cloud' && state.cloud === null && cfg.cloudReady) {
			loadBackups();
		}
	}

	$$('[data-source]').forEach(function (button) {
		button.addEventListener('click', function () { setSource(button.dataset.source); });
	});

	function fillSavedSelect() {
		var select = $('#slicebk-saved-select');
		if (!select) {
			return;
		}
		var current = select.value;
		while (select.options.length > 1) {
			select.remove(1);
		}
		(state.bundles || []).forEach(function (bundle) {
			select.appendChild(el('option', { value: bundle.filename, text: bundle.filename + ' (' + bundle.formattedSize + ', ' + bundle.createdDate + (bundle.encrypted ? ', ' + __('encrypted', D) : '') + ')' }));
		});
		select.value = current;
		var empty = $('#slicebk-saved-empty');
		if (empty) {
			empty.hidden = state.bundles === null || state.bundles.length > 0;
		}
	}

	function fillCloudSelect() {
		var select = $('#slicebk-cloud-select');
		if (!select) {
			return;
		}
		select.textContent = '';
		var items = state.cloud || [];
		select.appendChild(el('option', { value: '', text: items.length ? __('Select a backup…', D) : __('No backups in cloud storage', D) }));
		items.forEach(function (item) {
			var local = (state.bundles || []).some(function (b) { return b.filename === item.filename; });
			select.appendChild(el('option', { value: item.filename, text: item.filename + ' (' + item.formattedSize + ', ' + item.modifiedDate + ')' + (local ? ' — ' + __('already on server', D) : '') }));
		});
		$('#slicebk-cloud-fetch').disabled = true;
	}

	var cloudSelect = $('#slicebk-cloud-select');
	if (cloudSelect) {
		cloudSelect.addEventListener('change', function () {
			$('#slicebk-cloud-fetch').disabled = !cloudSelect.value;
		});
		$('#slicebk-cloud-fetch').addEventListener('click', function () {
			if (cloudSelect.value) {
				fetchFromCloud(cloudSelect.value);
			}
		});
	}

	function fetchFromCloud(filename) {
		if ((state.bundles || []).some(function (b) { return b.filename === filename; })) {
			useSavedBundle(filename);
			return;
		}
		activateTab('import');
		Jobs.start('download', { filename: filename }, handlersFor('download')).catch(function (e) { toast(e.message, 'error'); });
	}

	function afterCloudDownload(job) {
		var name = job.result && job.result.bundleFile;
		toast(job.type === 'link_import' ? __('Fetched from the link.', D) : __('Downloaded from cloud storage.', D));
		if (name) {
			state.bundles = null;
			loadBackups().then(function () { useSavedBundle(name); });
		}
	}

	function useSavedBundle(filename) {
		activateTab('import');
		setSource('saved');
		var select = $('#slicebk-saved-select');
		var apply = function () {
			select.value = filename;
			selectBundle(filename);
		};
		if (state.bundles === null) {
			loadBackups().then(apply);
		} else {
			fillSavedSelect();
			apply();
		}
	}

	var savedSelect = $('#slicebk-saved-select');
	if (savedSelect) {
		savedSelect.addEventListener('change', function () {
			if (savedSelect.value) {
				selectBundle(savedSelect.value);
			} else {
				resetRestore();
			}
		});
	}

	function resetRestore() {
		state.selectedBundle = null;
		state.passphrase = '';
		$('#slicebk-bundle-details').hidden = true;
		$('#slicebk-unlock').hidden = true;
		$('#slicebk-restore-form').hidden = true;
	}

	function detailRow(label, value) {
		return [el('dt', { text: label }), el('dd', { text: value || '—' })];
	}

	function selectBundle(filename, passphrase) {
		var details = $('#slicebk-bundle-details');
		details.hidden = false;
		details.textContent = '';
		details.appendChild(el('p', { className: 'slicebk-loading' }, [el('span', { className: 'spinner is-active' }), __('Reading backup…', D)]));
		$('#slicebk-restore-result').hidden = true;
		$('#slicebk-restore-form').hidden = true;

		request('slice_backup_inspect', { filename: filename, passphrase: passphrase || '' }).then(function (data) {
			state.selectedBundle = data.filename;
			if (data.needsPassphrase) {
				details.hidden = true;
				$('#slicebk-unlock').hidden = false;
				$('#slicebk-unlock-error').textContent = data.passphraseError || __('Enter the passphrase that was used to create it.', D);
				$('#slicebk-unlock-error').classList.toggle('slicebk-error-text', !!data.passphraseError);
				$('#slicebk-unlock-pass').focus();
				return;
			}
			$('#slicebk-unlock').hidden = true;
			state.passphrase = passphrase || '';
			state.manifest = data.manifest;
			renderBundleDetails(data);
			prepareRestoreForm(data.manifest, data.preflight);
		}).catch(function (error) {
			details.textContent = '';
			details.appendChild(el('div', { className: 'slicebk-callout slicebk-callout--error' }, [icon('dashicons-warning'), el('p', { text: error.message })]));
		});
	}

	var unlockBtn = $('#slicebk-unlock-btn');
	if (unlockBtn) {
		var unlock = function () {
			var pass = $('#slicebk-unlock-pass').value;
			if (state.selectedBundle && pass) {
				selectBundle(state.selectedBundle, pass);
			}
		};
		unlockBtn.addEventListener('click', unlock);
		$('#slicebk-unlock-pass').addEventListener('keydown', function (event) {
			if (event.key === 'Enter') {
				event.preventDefault();
				unlock();
			}
		});
	}

	function renderBundleDetails(data) {
		var m = data.manifest;
		var details = $('#slicebk-bundle-details');
		details.textContent = '';

		var dl = el('dl', { className: 'slicebk-dl' });
		var rows = [detailRow(__('File', D), data.filename + ' · ' + data.formattedSize + (data.encrypted ? ' · ' + __('encrypted', D) : ''))];
		if (m) {
			var created = m.createdAt ? new Date(m.createdAt) : null;
			rows.push(detailRow(__('Source site', D), m.siteurl));
			rows.push(detailRow(__('Created', D), created && !isNaN(created) ? created.toLocaleString() : m.createdAt));
			rows.push(detailRow(__('WordPress / PHP', D), (m.wpVersion || '?') + ' / ' + (m.phpVersion || '?')));
			if (typeof m.urlCount === 'number') {
				rows.push(detailRow(__('Public URLs listed', D), String(m.urlCount)));
			}
			if (m.isMultisite || m.multisiteMode === 'subsite') {
				rows.push(detailRow(__('Multisite', D), m.multisiteMode === 'subsite'
					? sprintf(__('Site #%d', D), m.subsiteId) + (m.standalone ? ' · ' + __('converted to standalone', D) : '')
					: __('Entire network', D)));
			}
		}
		rows.forEach(function (pair) { pair.forEach(function (node) { dl.appendChild(node); }); });

		details.appendChild(el('h3', { className: 'slicebk-subtitle' }, [icon(data.encrypted ? 'dashicons-unlock' : 'dashicons-media-archive'), __('Backup details', D)]));
		details.appendChild(dl);
		if (m) {
			details.appendChild(chips(m.components));
		}
		(data.warnings || []).forEach(function (warning) {
			details.appendChild(el('div', { className: 'slicebk-callout slicebk-callout--warning' }, [icon('dashicons-info-outline'), el('p', { text: warning })]));
		});
	}

	function prepareRestoreForm(manifest, preflight) {
		var form = $('#slicebk-restore-form');
		form.hidden = false;

		var present = manifest ? manifest.components : null;
		$$('input[data-restore]', form).forEach(function (box) {
			var key = box.dataset.restore;
			var available = !present || present.indexOf(key) !== -1;
			// A part whose folder the host does not let this site write is switched off, with the reason
			// (the server leaves it out of the restore as well, whatever this screen sends).
			var check = preflight && preflight[key] ? preflight[key] : null;
			var locked = available && !!check && check.status === 'blocked';
			var item = box.closest('.slicebk-component');
			box.disabled = !available || locked;
			box.checked = available && !locked && key !== 'wp_core' && key !== 'root_files';
			item.classList.toggle('is-missing', !available);
			item.classList.toggle('is-locked', locked);
			var why = $('.slicebk-component__locked', item);
			if (why) {
				why.textContent = locked ? check.reason : '';
			}
		});

		$('#slicebk-old-url').value = manifest && manifest.siteurl ? manifest.siteurl.replace(/\/$/, '') : '';
		$('#slicebk-new-url').value = cfg.siteUrl || '';

		var network = $('#slicebk-network-fields');
		if (network) {
			var show = !!(manifest && manifest.isMultisite);
			network.hidden = !show;
			$('#slicebk-old-domain').value = show ? (manifest.networkDomain || '') : '';
		}

		$('#slicebk-restore-confirm').checked = false;
		updateRestoreButton();
		syncRestoreChecks();
		updateRestoreNote();
		flowEvent('bundle');
	}

	function syncRestoreChecks() {
		$$('input[data-restore]').forEach(function (box) {
			box.closest('.slicebk-component').classList.toggle('is-checked', box.checked);
		});
	}

	/* Says in plain words what "Restore now" will do, whichever view is showing. */
	function updateRestoreNote() {
		var note = $('#slicebk-restore-basic-note');
		if (!note) {
			return;
		}
		var parts = $$('input[data-restore]').filter(function (box) {
			return box.checked && !box.disabled;
		}).map(function (box) {
			return componentLabel(box.dataset.restore);
		});
		var text = parts.length
			? sprintf(__('This will restore: %s. WordPress core and server config files are not restored unless you choose them under Advanced options.', D), parts.join(', '))
			: __('Nothing is selected to restore. Choose parts under Advanced options.', D);
		var oldUrl = $('#slicebk-old-url');
		var newUrl = $('#slicebk-new-url');
		if (oldUrl && newUrl && oldUrl.value && newUrl.value && oldUrl.value.replace(/\/$/, '') !== newUrl.value.replace(/\/$/, '')) {
			text += ' ' + sprintf(__('Web addresses will be changed from %1$s to %2$s.', D), oldUrl.value, newUrl.value);
		}
		var locked = $$('input[data-restore]').filter(function (box) {
			return box.closest('.slicebk-component').classList.contains('is-locked');
		}).map(function (box) {
			return componentLabel(box.dataset.restore);
		});
		if (locked.length) {
			text += ' ' + sprintf(__('Not restored, because your host does not let this site change them: %s.', D), locked.join(', '));
		}
		note.textContent = text;
	}

	function updateRestoreButton() {
		var button = $('#slicebk-restore-start');
		if (!button) {
			return;
		}
		var any = $$('input[data-restore]').some(function (box) { return box.checked && !box.disabled; });
		button.disabled = state.busy || !any || !$('#slicebk-restore-confirm').checked;
	}

	/* Upload ------------------------------------------------------------- */

	function randomId() {
		var bytes = new Uint8Array(16);
		window.crypto.getRandomValues(bytes);
		return Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
	}

	function uploadFile(file) {
		if (!/\.(zip|slicebk)$/i.test(file.name)) {
			toast(__('Choose a .zip or .slicebk file created by Slice Backup.', D), 'error');
			return;
		}
		if (state.uploadController) {
			return;
		}

		var controller = new AbortController();
		state.uploadController = controller;
		var chunkSize = Number(cfg.chunkSize) || 2097152;
		// Every piece costs a whole request, so pieces grow while they go through quickly. The first
		// size is the safe one: any trouble with a larger piece goes back to it for good.
		var safeSize = chunkSize;
		var maxSize = Math.max(chunkSize, Number(cfg.maxChunkSize) || 0);
		var uploadId = randomId();
		var offset = 0;
		var retries = 0;
		var startedAt = Date.now();

		var progress = $('#slicebk-upload-progress');
		var bar = $('#slicebk-upload-bar');
		var text = $('#slicebk-upload-text');
		var dropzone = $('#slicebk-dropzone');
		progress.hidden = false;
		dropzone.classList.add('is-disabled');
		resetRestore();
		/* translators: %s: file name. */
		announce(sprintf(__('Uploading %s.', D), file.name));

		function report() {
			var pct = file.size ? Math.min(100, Math.floor((offset / file.size) * 100)) : 0;
			var seconds = (Date.now() - startedAt) / 1000;
			var speed = seconds > 0 ? offset / seconds : 0;
			bar.style.width = pct + '%';
			bar.parentNode.setAttribute('aria-valuenow', String(pct));
			text.textContent = sprintf(__('Uploading %1$s — %2$d%% (%3$s of %4$s, %5$s/s)', D), file.name, pct, formatBytes(offset), formatBytes(file.size), formatBytes(speed));
		}

		function finish() {
			state.uploadController = null;
			dropzone.classList.remove('is-disabled');
			$('#slicebk-file').value = '';
		}

		function next() {
			report();
			var piece = file.slice(offset, offset + chunkSize);
			var sentAt = Date.now();
			return request('slice_backup_upload_chunk', {
				upload_id: uploadId,
				offset: offset,
				total_size: file.size,
				filename: file.name,
				chunk: piece
			}, { signal: controller.signal }).then(function (data) {
				retries = 0;
				if (data.complete) {
					offset = file.size;
					report();
					return data.filename;
				}
				offset = Number(data.received) || offset + piece.size;
				var took = (Date.now() - sentAt) / 1000;
				if (took < 4 && chunkSize * 2 <= maxSize) {
					chunkSize *= 2;
				} else if (took > 20 && chunkSize > safeSize) {
					chunkSize = Math.max(safeSize, Math.floor(chunkSize / 2));
				}
				return next();
			}).catch(function (error) {
				if (error && error.name === 'AbortError') {
					throw error;
				}
				if (error.status === 409 && error.data && error.data.expected !== undefined) {
					offset = Number(error.data.expected);
					return next();
				}
				if (piece.size > safeSize) {
					chunkSize = maxSize = safeSize;
					return next();
				}
				// A proxy in front of the server can allow less than PHP says.
				if (error.status === 413 && piece.size > 524288) {
					chunkSize = maxSize = safeSize = Math.floor(piece.size / 2);
					return next();
				}
				if (retries < 5 && (!error.status || error.status >= 500)) {
					retries++;
					text.textContent = sprintf(__('Connection problem, retrying (%d of 5)…', D), retries);
					announce(text.textContent);
					return delay(1500 * retries).then(next);
				}
				throw error;
			});
		}

		next().then(function (filename) {
			finish();
			progress.hidden = true;
			toast(sprintf(__('Uploaded %s.', D), filename));
			state.bundles = null;
			loadBackups().then(function () {
				setSource('saved');
				$('#slicebk-saved-select').value = filename;
			});
			selectBundle(filename);
		}).catch(function (error) {
			finish();
			progress.hidden = true;
			toast(error && error.name === 'AbortError' ? __('Upload cancelled.', D) : error.message, error && error.name === 'AbortError' ? 'info' : 'error');
		});
	}

	var fileInput = $('#slicebk-file');
	var dropzone = $('#slicebk-dropzone');
	if (fileInput && dropzone) {
		fileInput.addEventListener('change', function () {
			if (fileInput.files && fileInput.files[0]) {
				uploadFile(fileInput.files[0]);
			}
		});
		['dragenter', 'dragover'].forEach(function (type) {
			dropzone.addEventListener(type, function (event) {
				event.preventDefault();
				dropzone.classList.add('is-dragover');
			});
		});
		['dragleave', 'drop'].forEach(function (type) {
			dropzone.addEventListener(type, function (event) {
				event.preventDefault();
				dropzone.classList.remove('is-dragover');
			});
		});
		dropzone.addEventListener('drop', function (event) {
			var files = event.dataTransfer && event.dataTransfer.files;
			if (files && files[0]) {
				uploadFile(files[0]);
			}
		});
		$('#slicebk-upload-cancel').addEventListener('click', function () {
			if (state.uploadController) {
				state.uploadController.abort();
			}
		});
	}

	/* Restore ------------------------------------------------------------ */

	var restoreForm = $('#slicebk-restore-form');
	if (restoreForm) {
		restoreForm.addEventListener('change', function () {
			syncRestoreChecks();
			updateRestoreButton();
			updateRestoreNote();
		});

		restoreForm.addEventListener('submit', function (event) {
			event.preventDefault();
			if (!state.selectedBundle || state.busy) {
				return;
			}

			var chosen = $$('input[data-restore]', restoreForm).filter(function (b) { return b.checked && !b.disabled; }).map(function (b) { return b.dataset.restore; });
			var newUrl = $('#slicebk-new-url').value.trim();
			var oldUrl = $('#slicebk-old-url').value.trim();
			if ((oldUrl && !/^https?:\/\//i.test(oldUrl)) || (newUrl && !/^https?:\/\//i.test(newUrl))) {
				toast(__('Addresses must start with http:// or https://', D), 'error');
				return;
			}

			// Database tables and plugin/theme folders are swapped in and kept as a safety copy
			// (Undo this restore); every other part is copied straight into place.
			var undoable = ['db', 'plugins', 'themes'];
			var canUndo = chosen.filter(function (k) { return undoable.indexOf(k) !== -1; }).map(componentLabel);
			var inPlace = chosen.filter(function (k) { return undoable.indexOf(k) === -1; }).map(componentLabel);
			/* translators: 1: site address, 2: list of parts, for example "Database, Plugins". */
			var message = [sprintf(__('This replaces the following on %1$s: %2$s.', D), cfg.siteUrl, chosen.map(componentLabel).join(', '))];
			/* translators: %s: backup file name. */
			var origin = [sprintf(__('Backup file: %s', D), state.selectedBundle)];
			var made = state.manifest && state.manifest.createdAt ? new Date(state.manifest.createdAt) : null;
			if (state.manifest && state.manifest.siteurl) {
				/* translators: %s: address of the site the backup was made on. */
				origin.push(sprintf(__('Made on: %s', D), state.manifest.siteurl));
			}
			if (made && !isNaN(made)) {
				/* translators: %s: date and time. */
				origin.push(sprintf(__('Made at: %s', D), made.toLocaleString()));
			}
			message.unshift(origin.join('\n'));
			if (chosen.indexOf('db') !== -1) {
				message.push(__('All users on this site are replaced, so you will be logged out.', D));
			}
			if (canUndo.length) {
				/* translators: %s: list of parts, for example "Database, Plugins". */
				message.push(sprintf(__('These parts can be undone for 7 days with “Undo this restore”: %s.', D), canUndo.join(', ')));
			}
			if (state.safetyCopy) {
				/* translators: %s: date and time of the earlier restore. */
				message.push(sprintf(__('The safety copy from the restore on %s is deleted when this restore switches over, so that restore can no longer be undone.', D), state.safetyCopy));
			}
			if (inPlace.length) {
				/* translators: %s: list of parts, for example "Media library, Translations". */
				message.push(sprintf(__('These parts are copied straight into place and cannot be undone: %s.', D), inPlace.join(', ')));
			}

			confirmDialog({
				title: __('Restore this backup?', D),
				message: message.join('\n\n'),
				confirmLabel: __('Restore now', D),
				danger: true
			}).then(function (ok) {
				if (!ok) {
					return;
				}
				var data = {
					filename: state.selectedBundle,
					old_url: oldUrl,
					new_url: newUrl,
					isolate_conflicts: restoreForm.isolate_conflicts.checked,
					allow_damaged: restoreForm.allow_damaged ? restoreForm.allow_damaged.checked : false,
					passphrase: state.passphrase
				};
				if (restoreForm.old_network_domain) {
					data.old_network_domain = restoreForm.old_network_domain.value.trim();
					data.new_network_domain = restoreForm.new_network_domain.value.trim();
				}
				componentKeys.forEach(function (key) {
					data['restore_' + key] = chosen.indexOf(key) !== -1;
				});
				Jobs.start('restore', data, handlersFor('restore')).catch(function (error) {
					toast(error.message, 'error');
				});
			});
		});
	}

	// focus() alone centres a report that is longer than the screen, so its heading is out of view.
	function focusFromTop(target) {
		target.focus({ preventScroll: true });
		target.scrollIntoView({ block: 'start' });
	}

	function showRestoreResult(job) {
		var res = job.result || {};
		activateTab('import');
		$('#slicebk-restore-form').hidden = true;
		var target = $('#slicebk-restore-result');
		target.textContent = '';
		target.appendChild(renderReport(res, true, job));
		target.hidden = false;
		focusFromTop(target);
		toast(__('Restore finished.', D));
		refreshRollbackBanner();
		flowEvent('restore');
	}

	function showRestoreOutcome(job) {
		if (!job.actions || !job.actions.length) {
			refreshRollbackBanner();
			return;
		}
		activateTab('import');
		$('#slicebk-restore-form').hidden = true;
		var target = $('#slicebk-restore-result');
		target.textContent = '';
		var wrap = el('div', { className: 'slicebk-card slicebk-report' });
		wrap.appendChild(el('div', { className: 'slicebk-report__head' }, [
			el('span', { className: 'slicebk-result__icon dashicons dashicons-warning is-warn', 'aria-hidden': 'true' }),
			el('div', {}, [
				el('h2', { className: 'slicebk-card__title', text: job.status === 'cancelled' ? __('Restore cancelled', D) : __('Restore failed', D) }),
				el('p', { className: 'slicebk-muted', text: job.error || '' })
			])
		]));
		appendActionsAndLog(wrap, job.actions, job.logUrl);
		target.appendChild(wrap);
		target.hidden = false;
		focusFromTop(target);
		refreshRollbackBanner();
	}

	function refreshRollbackBanner() {
		request('slice_backup_rollback_info').then(function (data) {
			setRollbackBanner(data.rollback);
		}).catch(function () { /* leave the banner as it was */ });
	}

	function setRollbackBanner(rollback) {
		state.safetyCopy = rollback ? rollback.when : '';
		var banner = $('#slicebk-rollback-banner');
		if (!banner) {
			return;
		}
		if (!rollback) {
			banner.hidden = true;
			return;
		}
		$('#slicebk-rollback-text').textContent = sprintf(
			__('A safety copy from the restore on %1$s is available (%2$d database tables, %3$d plugin/theme folders).', D),
			rollback.when, rollback.tables, rollback.folders
		);
		banner.hidden = false;
	}

	// While one of the safety-copy actions runs, neither can be started again.
	function setRollbackButtons(disabled) {
		['#slicebk-rollback-undo', '#slicebk-rollback-discard'].forEach(function (selector) {
			var button = $(selector);
			if (button) {
				button.disabled = disabled;
			}
		});
	}

	var rollbackUndoBtn = $('#slicebk-rollback-undo');
	if (rollbackUndoBtn) {
		rollbackUndoBtn.addEventListener('click', function () {
			confirmDialog({
				title: __('Undo this restore?', D),
				message: __('The database, plugins and themes are put back exactly as they were before the restore. Anything changed in the database since the restore (new posts, users, settings) is lost. Media and other files are not changed. This cannot be undone a second time.', D),
				confirmLabel: __('Undo restore', D),
				danger: true
			}).then(function (ok) {
				if (!ok) {
					return;
				}
				rollbackUndoBtn.classList.add('is-busy');
				setRollbackButtons(true);
				request('slice_backup_rollback_undo').then(function (data) {
					toast(data.message);
					setRollbackBanner(null);
				}).catch(function (error) {
					toast(error.message, 'error');
				}).then(function () {
					rollbackUndoBtn.classList.remove('is-busy');
					setRollbackButtons(false);
				});
			});
		});
	}

	var rollbackDiscardBtn = $('#slicebk-rollback-discard');
	if (rollbackDiscardBtn) {
		rollbackDiscardBtn.addEventListener('click', function () {
			confirmDialog({
				title: __('Delete the safety copy?', D),
				message: __('You will no longer be able to undo the last restore.', D),
				confirmLabel: __('Delete safety copy', D),
				danger: true
			}).then(function (ok) {
				if (!ok) {
					return;
				}
				setRollbackButtons(true);
				request('slice_backup_rollback_discard').then(function (data) {
					toast(data.message);
					setRollbackBanner(null);
				}).catch(function (error) {
					toast(error.message, 'error');
				}).then(function () {
					setRollbackButtons(false);
				});
			});
		});
	}

	function statusBadge(status) {
		var labels = { compatible: __('OK', D), warning: __('Warning', D), conflict: __('Conflict', D) };
		var map = { compatible: 'ok', warning: 'warn', conflict: 'fail' };
		return el('span', { className: 'slicebk-badge slicebk-badge--' + (map[status] || 'info'), text: labels[status] || status });
	}

	function renderReport(res, fresh, job) {
		var wrap = el('div', { className: 'slicebk-card slicebk-report' });
		var summary = res.summary || {};
		var db = summary.database;
		var replace = summary.replace && summary.replace.from && summary.replace.from !== summary.replace.to ? summary.replace : null;
		var compat = res.compatibilityReport || { items: [], summary: {} };
		var hasErrors = (db && db.errors > 0) || (summary.skippedEntries || []).length > 0;

		wrap.appendChild(el('div', { className: 'slicebk-report__head' }, [
			el('span', { className: 'slicebk-result__icon dashicons ' + (hasErrors ? 'dashicons-warning is-warn' : 'dashicons-yes-alt'), 'aria-hidden': 'true' }),
			el('div', {}, [
				el('h2', { className: 'slicebk-card__title', text: hasErrors ? __('Restore finished with warnings', D) : __('Restore complete', D) }),
				el('p', { className: 'slicebk-muted', text: (res.filename || '') + (res.finishedAt ? ' · ' + res.finishedAt : '') })
			])
		]));

		if (fresh && res.reloginRequired) {
			wrap.appendChild(el('div', { className: 'slicebk-callout slicebk-callout--info' }, [
				icon('dashicons-admin-users'),
				el('div', {}, [
					el('p', { text: __('The database was replaced, so you are probably logged out. Log in with a user account from the restored site.', D) }),
					el('p', {}, [el('a', { className: 'button button-primary', href: cfg.loginUrl, text: __('Log in again', D) })])
				])
			]));
		}

		var stats = el('ul', { className: 'slicebk-stats' });
		if (db) {
			stats.appendChild(el('li', {}, [el('strong', { text: String(db.statements) }), el('span', { text: __('database commands run', D) })]));
			stats.appendChild(el('li', { className: db.errors ? 'is-warn' : '' }, [el('strong', { text: String(db.errors) }), el('span', { text: __('database errors', D) })]));
		}
		if (replace) {
			stats.appendChild(el('li', {}, [el('strong', { text: String(replace.rowsUpdated || 0) }), el('span', { text: __('rows with updated URLs', D) })]));
		}
		Object.keys(summary.files || {}).forEach(function (key) {
			var f = summary.files[key];
			stats.appendChild(el('li', { className: f.failed ? 'is-warn' : '' }, [
				el('strong', { text: String(f.copied) }),
				el('span', { text: sprintf(__('%s files restored', D), componentLabel(key)) + (f.failed ? ' · ' + sprintf(__('%d failed', D), f.failed) : '') })
			]));
		});
		if (stats.children.length) {
			wrap.appendChild(stats);
		}

		if (replace) {
			wrap.appendChild(el('p', { className: 'slicebk-muted' }, [sprintf(__('URLs changed from %1$s to %2$s.', D), replace.from, replace.to)]));
		}

		var notes = (summary.notes || []).slice();
		if (db && db.errorSamples && db.errorSamples.length) {
			notes.push(__('First database errors:', D) + ' ' + db.errorSamples.join(' | '));
		}
		if (replace && replace.skippedSerialized) {
			notes.push(sprintf(__('%d malformed serialized values were left unchanged.', D), replace.skippedSerialized));
		}
		if ((summary.skippedEntries || []).length) {
			notes.push(sprintf(_n('%d damaged file in the archive was skipped:', '%d damaged files in the archive were skipped:', summary.skippedEntries.length, D), summary.skippedEntries.length) + ' ' + summary.skippedEntries.slice(0, 10).join(', '));
		}
		notes.forEach(function (note) {
			wrap.appendChild(el('div', { className: 'slicebk-callout slicebk-callout--warning' }, [icon('dashicons-info-outline'), el('p', { text: note })]));
		});

		if (compat.items && compat.items.length) {
			var s = compat.summary || {};
			wrap.appendChild(el('h3', { className: 'slicebk-subtitle' }, [
				icon('dashicons-shield'),
				sprintf(__('Compatibility with PHP %1$s: %2$d OK, %3$d warnings, %4$d conflicts', D), compat.targetPhp, s.compatibleCount || 0, s.warningCount || 0, s.conflictCount || 0)
			]));
			if (compat.shieldApplied === false && (s.conflictCount || 0) > 0) {
				wrap.appendChild(el('p', { className: 'slicebk-muted', text: __('No plugin or theme was deactivated or switched, because that option was off. If one of these causes a fatal error, WordPress recovery mode pauses it; update it or deactivate it yourself.', D) }));
			}
			var tbody = el('tbody');
			compat.items.forEach(function (item) {
				tbody.appendChild(el('tr', { className: 'is-' + item.status }, [
					el('td', {}, [statusBadge(item.status)]),
					el('td', {}, [el('strong', { text: item.name }), el('span', { className: 'slicebk-muted slicebk-small slicebk-block', text: item.type === 'plugin' ? __('Plugin', D) : __('Theme', D) })]),
					el('td', {}, [
						el('span', { text: item.issue }),
						item.status !== 'compatible' && item.file ? el('code', { className: 'slicebk-small slicebk-block', text: item.file }) : null
					]),
					el('td', { text: item.actionTaken + (item.recommendation ? ' ' + item.recommendation : '') })
				]));
			});
			wrap.appendChild(el('div', { className: 'slicebk-table-wrap' }, [
				el('table', { className: 'slicebk-table slicebk-table--report' }, [
					el('thead', {}, [el('tr', {}, [
						el('th', { scope: 'col', text: __('Status', D) }),
						el('th', { scope: 'col', text: __('Name', D) }),
						el('th', { scope: 'col', text: __('Finding', D) }),
						el('th', { scope: 'col', text: __('Action', D) })
					])]),
					tbody
				])
			]));
		}

		appendRestoreDetails(wrap, res);

		// job.logUrl (built fresh for this browser) wins over res.logUrl, a snapshot saved
		// whenever the restore finished, possibly by an unauthenticated background request.
		appendActionsAndLog(wrap, res.actions || (job && job.actions), (job && job.logUrl) || res.logUrl);

		return wrap;
	}

	// What happened to each part, the address change and what to look at next.
	function appendRestoreDetails(wrap, res) {
		var summary = res.summary || {};
		var db = summary.database;
		var files = summary.files || {};
		var replace = summary.replace;

		var tbody = el('tbody');
		Object.keys(cfg.components || {}).forEach(function (key) {
			var text = __('Not part of this restore.', D);
			if (key === 'db' && db) {
				/* translators: 1: number of database commands, 2: number of errors. */
				text = sprintf(__('Replaced: %1$d commands run, %2$d errors.', D), db.statements, db.errors);
			} else if (files[key]) {
				/* translators: 1: files copied, 2: files that failed. */
				text = sprintf(__('%1$d files restored, %2$d failed.', D), files[key].copied || 0, files[key].failed || 0);
			}
			tbody.appendChild(el('tr', {}, [
				el('td', {}, [el('strong', { text: componentLabel(key) })]),
				el('td', { text: text })
			]));
		});
		wrap.appendChild(el('h3', { className: 'slicebk-subtitle' }, [icon('dashicons-yes'), __('Part by part', D)]));
		wrap.appendChild(el('div', { className: 'slicebk-table-wrap' }, [
			el('table', { className: 'slicebk-table slicebk-table--report' }, [
				el('thead', {}, [el('tr', {}, [
					el('th', { scope: 'col', text: __('Part', D) }),
					el('th', { scope: 'col', text: __('Result', D) })
				])]),
				tbody
			])
		]));

		if (replace && replace.from) {
			wrap.appendChild(el('h3', { className: 'slicebk-subtitle' }, [icon('dashicons-admin-links'), __('Site address', D)]));
			wrap.appendChild(el('p', {
				text: replace.from === replace.to
					? __('The backup was made at this address, so no links needed changing.', D)
					/* translators: 1: old address, 2: new address, 3: rows changed, 4: tables. */
					: sprintf(__('Links were changed from %1$s to %2$s: %3$d rows in %4$d tables.', D), replace.from, replace.to, replace.rowsUpdated || 0, replace.tables || 0)
			}));
		}

		var checks = [];
		if (db) {
			checks.push(__('Log in with a user account from the backup. The accounts that were on this site before are gone.', D));
		}
		checks.push(__('Open the front page and a few posts and pages, and check that they look right.', D));
		if (db) {
			checks.push(__('If pages show "Not found", open Settings > Permalinks and click Save Changes.', D));
		}
		if (files.uploads) {
			checks.push(__('Check that images load.', D));
		}
		if (files.plugins || files.themes) {
			checks.push(__('Check the Plugins and Themes screens: everything you need should be active.', D));
		}
		if (res.canRollback) {
			checks.push(__('If something is wrong, use "Undo this restore" on the Restore tab within 7 days.', D));
		}
		wrap.appendChild(el('h3', { className: 'slicebk-subtitle' }, [icon('dashicons-editor-ol'), __('What to check now', D)]));
		wrap.appendChild(el('ol', {}, checks.map(function (check) { return el('li', { text: check }); })));
	}

	// The saved log, fetched only when the section is opened.
	function logDetails(logUrl) {
		var text = el('pre', { className: 'slicebk-log', tabindex: '0', text: __('Loading…', D) });
		var box = el('details', { className: 'slicebk-details' }, [el('summary', { text: __('Show the step-by-step log', D) }), text]);
		var loaded = false;
		box.addEventListener('toggle', function () {
			if (!box.open || loaded) {
				return;
			}
			loaded = true;
			window.fetch(logUrl, { credentials: 'same-origin' }).then(function (response) {
				if (!response.ok) {
					throw new Error(String(response.status));
				}
				return response.text();
			}).then(function (log) {
				text.textContent = log;
			}).catch(function () {
				loaded = false;
				text.textContent = __('The log could not be loaded. Log in again, then open "Last restore report" on the Restore tab.', D);
			});
		});
		return box;
	}

	function appendActionsAndLog(wrap, actions, logUrl) {
		actions = actions || [];
		var levelIcon = { action: 'dashicons-admin-tools', warning: 'dashicons-warning', error: 'dashicons-dismiss', info: 'dashicons-info-outline' };
		var levelLabel = { action: __('Action taken', D), warning: __('Warning', D), error: __('Error', D), info: __('Note', D) };
		if (actions.length) {
			wrap.appendChild(el('h3', { className: 'slicebk-subtitle' }, [icon('dashicons-list-view'), __('What happened', D)]));
			var list = el('ul', { className: 'slicebk-action-log' });
			actions.forEach(function (a) {
				list.appendChild(el('li', { className: 'is-' + a.level }, [
					el('span', { className: 'dashicons ' + (levelIcon[a.level] || 'dashicons-info-outline'), 'aria-hidden': 'true' }),
					el('div', {}, [
						el('p', {}, [el('strong', { text: levelLabel[a.level] ? levelLabel[a.level] + ': ' : '' }), a.message]),
						a.followUp ? el('p', { className: 'slicebk-muted slicebk-small', text: a.followUp }) : null
					])
				]));
			});
			wrap.appendChild(list);
		}

		if (logUrl) {
			wrap.appendChild(logDetails(logUrl));
			wrap.appendChild(el('p', {}, [
				el('a', { className: 'button', href: logUrl, text: __('Download the full report', D) })
			]));
		}
	}

	var lastReport = $('#slicebk-last-report');
	if (lastReport) {
		lastReport.addEventListener('toggle', function () {
			if (!lastReport.open || lastReport.dataset.loaded) {
				return;
			}
			lastReport.dataset.loaded = '1';
			var body = $('#slicebk-last-report-body');
			request('slice_backup_report').then(function (data) {
				body.textContent = '';
				body.appendChild(data.report ? renderReport(data.report, false) : el('p', { className: 'slicebk-muted', text: __('No report available.', D) }));
			}).catch(function (error) {
				body.textContent = error.message;
			});
		});
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	$$('.slicebk-settings-nav a').forEach(function (link) {
		link.addEventListener('click', function (event) {
			event.preventDefault();
			var target = document.querySelector(link.getAttribute('href'));
			if (target) {
				target.scrollIntoView({ behavior: 'smooth', block: 'start' });
			}
		});
	});

	$$('form[data-section]').forEach(function (form) {
		form.addEventListener('submit', function (event) {
			event.preventDefault();
			var section = form.dataset.section;
			var data = formData(form);

			if (section === 'encryption') {
				if (data.passphrase !== data.passphrase_confirm) {
					toast(__('The two passphrases do not match.', D), 'error');
					return;
				}
				if (data.passphrase && data.passphrase.length < 8) {
					toast(__('The passphrase must be at least 8 characters.', D), 'error');
					return;
				}
				delete data.passphrase_confirm;
			}

			data.section = section;
			var button = form.querySelector('button[type="submit"]');
			button.disabled = true;
			request('slice_backup_save_settings', data).then(function (res) {
				cfg.settings = res.settings;
				cfg.cloudReady = res.cloudReady;
				if (section === 'schedule') {
					// The saved webhook address is never sent to the page: show that one exists, and where.
					var hook = $('input[name="webhook"]', form);
					var clearRow = $('[data-webhook-clear]', form);
					if (hook) {
						hook.value = '';
						hook.placeholder = res.settings.schedule.webhook_set
							? sprintf(__('Saved: %s (type a new address to replace it)', D), res.settings.schedule.webhook_host)
							: 'https://hooks.slack.com/…';
					}
					if (clearRow) {
						clearRow.hidden = !res.settings.schedule.webhook_set;
						$$('input', clearRow).forEach(function (box) { box.checked = false; });
					}
					showNextRun(res.nextRun, res.nextRunSite);
					$('#slicebk-schedule-now').disabled = !res.settings.schedule.enabled;
					if (res.settings.schedule.enabled) {
						flowEvent('schedule');
					}
				}
				if (section === 'encryption' || section === 'cloud') {
					// Labels elsewhere on the page depend on these settings.
					toast(res.message + ' ' + __('Reloading…', D));
					window.setTimeout(function () { window.location.reload(); }, 900);
					return;
				}
				toast(res.message || __('Settings saved.', D));
			}).catch(function (error) {
				toast(error.message, 'error');
			}).then(function () {
				button.disabled = false;
				$$('input[type="password"]', form).forEach(function (field) { field.value = ''; });
			});
		});
	});

	/* Cloud provider fields */
	var providerSelect = $('#slicebk-cloud-provider');
	function renderProvider() {
		var id = providerSelect.value;
		var p = (cfg.providers || {})[id];
		$('#slicebk-cloud-fields').hidden = !p;
		if (!p) {
			return;
		}
		$$('[data-cloud-kind]').forEach(function (group) {
			var active = group.dataset.cloudKind === p.kind;
			group.hidden = !active;
			// Hidden groups must not submit (or validate) their fields.
			$$('input, textarea, select', group).forEach(function (field) { field.disabled = !active; });
		});
		$('#slicebk-cloud-path-label').textContent = {
			s3: __('Folder in the bucket', D),
			sftp: __('Folder on the server', D),
			dropbox: __('Folder inside the app folder', D)
		}[p.kind] || __('Folder', D);
		$$('[data-cloud-field]').forEach(function (field) {
			field.hidden = (p.fields || []).indexOf(field.dataset.cloudField) === -1;
		});
		syncSftpAuth();
		var region = $('#slicebk-cloud-region');
		region.placeholder = p.region || '';

		var links = $('#slicebk-provider-links');
		links.textContent = '';
		var labels = { signup: __('Create an account', D), pricing: __('Pricing', D), keys: __('How to create access keys', D) };
		Object.keys(labels).forEach(function (key) {
			if (p.links && p.links[key]) {
				links.appendChild(el('a', { href: p.links[key], target: '_blank', rel: 'noopener noreferrer' }, [labels[key], el('span', { className: 'screen-reader-text', text: __('(opens in a new tab)', D) })]));
			}
		});
	}
	if (providerSelect) {
		providerSelect.addEventListener('change', renderProvider);
		renderProvider();

		$('#slicebk-cloud-test').addEventListener('click', function () {
			var form = $('#slicebk-set-cloud');
			var data = formData(form);
			var out = $('#slicebk-cloud-test-result');
			var button = this;
			button.disabled = true;
			out.className = 'slicebk-test-result';
			out.textContent = __('Testing…', D);
			request('slice_backup_cloud_test', data).then(function (res) {
				if (res.confirm) {
					// A new server: only its fingerprint was fetched, nothing was sent to it. A second click logs in.
					out.className = 'slicebk-test-result';
					out.textContent = res.message;
				} else {
					out.className = 'slicebk-test-result is-ok';
					out.textContent = res.message + (res.fingerprint ? ' ' + __('Save the settings to keep trusting this server.', D) : '');
				}
				if (res.fingerprint) {
					$('#slicebk-sftp-fingerprint').value = res.fingerprint;
				}
			}).catch(function (error) {
				out.className = 'slicebk-test-result is-fail';
				out.textContent = error.message;
			}).then(function () {
				button.disabled = false;
			});
		});
	}

	// A fingerprint that was shown for one server is forgotten when the server or port changes.
	['sftp_host', 'sftp_port'].forEach(function (name) {
		var field = $('input[name="' + name + '"]');
		if (field) {
			field.addEventListener('input', function () {
				var hidden = $('#slicebk-sftp-fingerprint');
				if (hidden) {
					hidden.value = '';
				}
			});
		}
	});

	function syncSftpAuth() {
		var chosen = $('input[name="sftp_auth"]:checked');
		var mode = chosen ? chosen.value : 'password';
		$$('[data-sftp-auth]').forEach(function (node) {
			var active = node.dataset.sftpAuth === mode && !node.closest('[data-cloud-kind]').hidden;
			node.hidden = node.dataset.sftpAuth !== mode;
			$$('input, textarea', node).forEach(function (field) { field.disabled = !active; });
		});
	}
	$$('input[name="sftp_auth"]').forEach(function (radio) {
		radio.addEventListener('change', syncSftpAuth);
	});

	/* Dropbox */
	var dropboxConnect = $('#slicebk-dropbox-connect');
	if (dropboxConnect) {
		dropboxConnect.addEventListener('click', function () {
			var key = $('#slicebk-dropbox-key').value.trim();
			if (!key) {
				toast(__('Paste your Dropbox app key first.', D), 'error');
				return;
			}
			// Open the window synchronously so pop-up blockers allow it.
			var popup = window.open('about:blank', '_blank');
			request('slice_backup_dropbox_start', { app_key: key }).then(function (res) {
				if (popup) {
					popup.opener = null;
					popup.location.href = res.url;
				} else {
					window.open(res.url, '_blank', 'noopener');
				}
				$('#slicebk-dropbox-code-row').hidden = false;
				$('#slicebk-dropbox-code').focus();
			}).catch(function (error) {
				if (popup) {
					popup.close();
				}
				toast(error.message, 'error');
			});
		});
		$('#slicebk-dropbox-finish').addEventListener('click', function () {
			var code = $('#slicebk-dropbox-code').value.trim();
			if (!code) {
				return;
			}
			var button = this;
			button.disabled = true;
			request('slice_backup_dropbox_finish', { code: code }).then(function (res) {
				toast(res.message + ' ' + __('Reloading…', D));
				window.setTimeout(function () { window.location.reload(); }, 900);
			}).catch(function (error) {
				toast(error.message, 'error');
				button.disabled = false;
			});
		});
	}

	/* Site-to-site transfer keys */
	var peerGenerate = $('#slicebk-peer-generate');
	if (peerGenerate) {
		peerGenerate.addEventListener('click', function () {
			var go = function () {
				request('slice_backup_peer_key', { hours: $('#slicebk-peer-hours').value }).then(function (res) {
					$('#slicebk-peer-key').value = res.key;
					$('#slicebk-peer-key-row').hidden = false;
					$('#slicebk-peer-revoke').disabled = false;
					var status = $('#slicebk-peer-status');
					status.textContent = '';
					status.appendChild(el('span', { className: 'slicebk-badge slicebk-badge--warn', text: __('Active', D) }));
					status.appendChild(document.createTextNode(' ' + sprintf(__('A transfer key is active until %s.', D), new Date(res.expires * 1000).toLocaleString())));
					if (res.warning) {
						status.appendChild(el('p', { className: 'description', text: res.warning }));
					}
					$('#slicebk-peer-key').select();
				}).catch(function (error) { toast(error.message, 'error'); });
			};
			if ($('#slicebk-peer-revoke').disabled) {
				go();
				return;
			}
			confirmDialog({
				title: __('Replace the transfer key?', D),
				message: __('The current key stops working immediately.', D),
				confirmLabel: __('Create new key', D)
			}).then(function (ok) { if (ok) { go(); } });
		});
		$('#slicebk-peer-revoke').addEventListener('click', function () {
			request('slice_backup_peer_revoke').then(function () {
				$('#slicebk-peer-key-row').hidden = true;
				$('#slicebk-peer-key').value = '';
				$('#slicebk-peer-revoke').disabled = true;
				var status = $('#slicebk-peer-status');
				status.textContent = '';
				status.appendChild(el('span', { className: 'slicebk-badge slicebk-badge--info', text: __('Off', D) }));
				status.appendChild(document.createTextNode(' ' + __('No transfer key. Other sites cannot connect.', D)));
				toast(__('Transfer key revoked.', D));
			}).catch(function (error) { toast(error.message, 'error'); });
		});
		$('#slicebk-peer-copy').addEventListener('click', function () {
			var text = $('#slicebk-peer-key').value;
			var done = function () { toast(__('Transfer key copied.', D)); };
			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(text).then(done).catch(function () { fallbackCopy(text); done(); });
			} else {
				fallbackCopy(text);
				done();
			}
		});
	}

	/* Pull from another site */
	var pullStart = $('#slicebk-pull-start');
	if (pullStart) {
		pullStart.addEventListener('click', function () {
			var key = $('#slicebk-pull-key').value.trim();
			checkPeerKey(key, $('#slicebk-pull-result'), pullStart).then(function (info) {
				if (!info || info.busy) {
					return;
				}
				Jobs.start('pull', { key: key, export_type: $('#slicebk-pull-preset').value }, handlersFor('pull')).catch(function (error) {
					toast(error.message, 'error');
				});
			});
		});
	}

	/* Fetch from a share link */
	var linkStart = $('#slicebk-link-start');
	if (linkStart) {
		linkStart.addEventListener('click', function () {
			var input = $('#slicebk-link-url');
			var url = input.value.trim();
			var result = $('#slicebk-link-result');
			result.textContent = '';
			if (!url) {
				result.textContent = __('Paste a link first.', D);
				return;
			}
			linkStart.classList.add('is-busy');
			linkStart.disabled = true;
			Jobs.start('link_import', { url: url }, handlersFor('link_import')).catch(function (error) {
				result.textContent = error.message;
			}).then(function () {
				linkStart.classList.remove('is-busy');
				linkStart.disabled = false;
			});
		});
	}

	/* Scheduled backup times: the site's time comes from the server, the viewer's from this browser. */
	function fillLocalTimes() {
		$$('[data-local-ts]').forEach(function (node) {
			var when = new Date(Number(node.getAttribute('data-local-ts')) * 1000);
			node.textContent = sprintf(__('Your time: %s', D), when.toLocaleString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', timeZoneName: 'short' }));
		});
	}

	function showNextRun(timestamp, siteText) {
		var out = $('#slicebk-next-run');
		out.textContent = '';
		if (!timestamp) {
			out.textContent = __('Not scheduled', D);
			return;
		}
		out.appendChild(el('span', { className: 'slicebk-block', text: sprintf(__('Site time: %s', D), siteText) }));
		var local = el('span', { className: 'slicebk-block' });
		local.setAttribute('data-local-ts', String(timestamp));
		out.appendChild(local);
		fillLocalTimes();
	}

	fillLocalTimes();

	/* Schedule */
	var freq = $('#slicebk-sched-frequency');
	if (freq) {
		var syncWeekday = function () { $('#slicebk-sched-weekday-field').hidden = freq.value !== 'slice_backup_weekly'; };
		freq.addEventListener('change', syncWeekday);
		syncWeekday();
	}
	var runNow = $('#slicebk-schedule-now');
	if (runNow) {
		runNow.addEventListener('click', function () {
			if (Jobs.current) {
				toast(__('Another job is running. Wait for it to finish.', D), 'error');
				return;
			}
			request('slice_backup_schedule_now').then(function (job) {
				Jobs.follow(job, job.token, handlersFor('export'));
				Jobs.reveal();
			}).catch(function (error) { toast(error.message, 'error'); });
		});
	}

	/* ------------------------------------------------------------------ */
	/* System                                                              */
	/* ------------------------------------------------------------------ */

	var statusText = { ok: __('Passed', D), warn: __('Warning', D), fail: __('Failed', D), info: __('Info', D) };

	function runProbe() {
		var row = $('[data-check="probe"]');
		if (!row) {
			return;
		}
		request('slice_backup_probe').then(function (data) {
			var r = data.row;
			row.className = 'slicebk-check-row is-' + r.status;
			var badge = row.querySelector('.slicebk-badge');
			badge.className = 'slicebk-badge slicebk-badge--' + r.status;
			badge.textContent = statusText[r.status] || r.status;
			row.querySelector('.slicebk-check-row__value').textContent = r.value;
			var help = row.querySelector('.slicebk-check-row__help');
			/* translators: %s: advice from the system check. */
			help.textContent = r.help && (r.status === 'fail' || r.status === 'warn') ? sprintf(__('What to do: %s', D), r.help) : (r.help || '');
			help.hidden = !r.help;
		}).catch(function () {
			row.querySelector('.slicebk-check-row__value').textContent = __('Could not test', D);
		});
	}

	var copyButton = $('#slicebk-copy-report');
	if (copyButton) {
		copyButton.addEventListener('click', function () {
			var lines = ['Slice Backup system report', cfg.siteUrl, ''];
			$$('.slicebk-check-row').forEach(function (row) {
				lines.push(
					row.querySelector('.slicebk-check-row__label').textContent.trim() + ': ' +
					row.querySelector('.slicebk-check-row__value').textContent.trim() + ' [' +
					row.querySelector('.slicebk-badge').textContent.trim() + ']'
				);
			});
			var text = lines.join('\n');
			var done = function () { toast(__('System report copied.', D)); };
			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(text).then(done).catch(function () { fallbackCopy(text); done(); });
			} else {
				fallbackCopy(text);
				done();
			}
		});
	}

	function fallbackCopy(text) {
		var area = el('textarea', { className: 'screen-reader-text' });
		area.value = text;
		document.body.appendChild(area);
		area.select();
		try { document.execCommand('copy'); } catch (e) { /* ignore */ }
		area.remove();
	}

	/* ------------------------------------------------------------------ */
	/* Redirects after moving a site                                       */
	/* ------------------------------------------------------------------ */

	var Redirects = (function () {
		var data = cfg.redirects || null;
		var body = $('#slicebk-redirects-body');

		function run(op, extra) {
			var payload = { op: op };
			Object.keys(extra || {}).forEach(function (key) { payload[key] = extra[key]; });
			return request('slice_backup_redirects', payload).then(function (response) {
				data = response.state;
				render();
				announce(__('Redirect settings saved.', D));
				return true;
			}).catch(function (error) {
				toast(error.message, 'error');
				return false;
			});
		}

		function ruleLabel(rule) {
			return rule.host + rule.prefix;
		}

		function button(label, handler, className) {
			return el('button', { type: 'button', className: className || 'button', text: label, onClick: handler });
		}

		function rulesTable() {
			var rows = data.rules.map(function (rule) {
				return el('tr', {}, [
					el('td', {}, [el('code', { text: ruleLabel(rule) })]),
					el('td', { text: rule.active ? __('On', D) : __('Off (not applied yet)', D) }),
					el('td', {}, [
						button(rule.active ? __('Turn off', D) : __('Turn on', D), function () {
							run('toggle', { id: rule.id, active: rule.active ? '0' : '1' });
						}),
						' ',
						button(__('Delete', D), function () {
							confirmDialog({
								title: __('Delete this rule?', D),
								message: sprintf(__('Visitors to %s will no longer be redirected.', D), ruleLabel(rule)),
								confirmLabel: __('Delete', D),
								danger: true
							}).then(function (ok) {
								if (ok) {
									run('delete', { id: rule.id });
								}
							});
						}, 'button-link slicebk-link-danger')
					])
				]);
			});
			return el('table', { className: 'widefat striped slicebk-table' }, [
				el('thead', {}, [el('tr', {}, [
					el('th', { text: __('Old address (this host and folder)', D) }),
					el('th', { text: __('Status', D) }),
					el('th', { text: __('Actions', D) })
				])]),
				el('tbody', {}, rows)
			]);
		}

		function copyText(text) {
			var done = function () { toast(__('Copied.', D)); };
			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(text).then(done).catch(function () { fallbackCopy(text); done(); });
			} else {
				fallbackCopy(text);
				done();
			}
		}

		// The recommended way: make the old domain reach this site, so the redirects can work.
		function aliasGuide(oldHost) {
			var newHost = data.currentHost;
			return el('div', { className: 'slicebk-callout slicebk-callout--info' }, [el('div', {}, [
				el('p', {}, [el('strong', { text: __('Recommended: point the old domain at this site', D) })]),
				el('p', { text: sprintf(__('A redirect from %s only works for visitors who actually reach this site. To make that happen:', D), oldHost) }),
				el('ol', {}, [
					el('li', { text: sprintf(__('In your hosting control panel, add %1$s as an alias of this site (%2$s). Hosts call this an alias domain, a parked domain or a domain pointer.', D), oldHost, newHost) }),
					el('li', { text: sprintf(__('At your domain registrar or DNS provider, point the DNS records of %1$s (the A record, the AAAA record if there is one, or a CNAME) to the same place as %2$s. Use the same values. A DNS change can take from a few minutes up to 48 hours.', D), oldHost, newHost) }),
					el('li', { text: __('Make sure the old domain also has an HTTPS certificate on this server. Without one, visitors see a security warning before the redirect happens.', D) }),
					el('li', { text: __('Turn the rule on below, then press "Test these redirects".', D) }),
					el('li', { text: __('Keep the old domain registered for as long as you want old links to keep working.', D) })
				]),
				el('p', { className: 'slicebk-muted slicebk-small', text: __('If you are discontinuing the old domain completely, you do not need any of this. If the old domain has to stay on its old server, use the rules for the old server that are shown under each rule.', D) })
			])]);
		}

		function snippetBlock(rule) {
			var kinds = [['apache', 'Apache (.htaccess)'], ['nginx', 'Nginx'], ['iis', 'IIS (web.config)']];
			var pre = el('pre', { className: 'slicebk-snippet', tabindex: '0', text: rule.snippets.apache });
			var select = el('select', { 'aria-label': __('Server type', D), onChange: function () { pre.textContent = rule.snippets[select.value]; } },
				kinds.map(function (k) { return el('option', { value: k[0], text: k[1] }); }));
			return el('details', { className: 'slicebk-details slicebk-details--minor' }, [
				el('summary', { text: sprintf(__('Rules for the old server: %s', D), ruleLabel(rule)) }),
				el('p', { className: 'slicebk-muted slicebk-small', text: __('Use this only if the old domain stays on its own server and cannot point here. Copy it into the old server. This plugin never changes server files.', D) }),
				el('p', {}, [select, ' ', button(__('Copy', D), function () { copyText(pre.textContent); })]),
				pre
			]);
		}

		var verdictText = {
			ok: __('Redirects correctly (301)', D),
			different: __('Redirects, but somewhere else', D),
			none: __('No redirect', D),
			temporary: __('Redirects, but not permanently', D),
			error: __('Could not test', D)
		};
		var afterText = {
			ok: __('The new address loads.', D),
			notfound: __('The new address shows "not found".', D),
			chain: __('The new address redirects again.', D),
			loop: __('Redirect loop.', D),
			other: ''
		};

		function testSection() {
			var box = el('div', { id: 'slicebk-redirect-test', 'aria-live': 'polite' });
			var run = button(__('Test these redirects', D), function () {
				run.disabled = true;
				box.textContent = __('Testing…', D);
				request('slice_backup_redirects_test').then(function (response) {
					box.textContent = '';
					var rows = response.results.map(function (r) {
						var result = verdictText[r.verdict] + (r.status && r.status !== '0' ? ' (' + r.status + ')' : '') + (r.error ? ': ' + r.error : '');
						return el('tr', {}, [
							el('td', {}, [el('code', { text: r.label })]),
							el('td', { text: result }),
							el('td', {}, [r.location ? el('code', { text: r.location }) : '']),
							el('td', { text: afterText[r.after] || '' })
						]);
					});
					box.appendChild(el('table', { className: 'widefat striped slicebk-table' }, [
						el('thead', {}, [el('tr', {}, [el('th', { text: __('Address tested', D) }), el('th', { text: __('Result', D) }), el('th', { text: __('Goes to', D) }), el('th', { text: __('Then', D) })])]),
						el('tbody', {}, rows)
					]));
					if (response.cut) {
						box.appendChild(el('p', { className: 'slicebk-muted slicebk-small', text: __('The test stopped early to stay within the time limit. Run it again after fixing any problems.', D) }));
					}
					announce(sprintf(__('%d addresses tested.', D), response.tested));
				}).catch(function (error) {
					box.textContent = '';
					toast(error.message, 'error');
				}).then(function () { run.disabled = false; });
			});
			return [
				el('h3', { className: 'slicebk-subtitle', text: __('Test these redirects', D) }),
				el('p', { className: 'slicebk-muted slicebk-small', text: __('Sends a few requests to this site as if a visitor used the old domain, and shows where each one goes. It cannot check DNS, so a pass here does not prove the old domain reaches this server: finish the alias and DNS steps above.', D) }),
				el('p', {}, [run]),
				box
			];
		}

		function render() {
			if (!body || !data) {
				return;
			}
			body.textContent = '';

			if (data.disabled) {
				body.appendChild(el('p', { className: 'slicebk-callout slicebk-callout--warning', text: __('Redirects are switched off by SLICE_BACKUP_DISABLE_REDIRECTS in wp-config.php.', D) }));
			}

			if (data.suggestion) {
				body.appendChild(el('p', { className: 'slicebk-callout slicebk-callout--info', text: sprintf(__('The address check found that the backup came from %s. You can redirect visitors who still use that address to this site.', D), data.suggestion.host + data.suggestion.prefix) }));
				body.appendChild(el('p', {}, [button(__('Add this rule', D), function () { run('add_detected'); }, 'button button-primary')]));
			}

			body.appendChild(el('h3', { className: 'slicebk-subtitle', text: __('Old domain or folder', D) }));
			var aliasHost = data.suggestion && data.suggestion.host !== data.currentHost ? data.suggestion.host : '';
			data.rules.forEach(function (rule) {
				if (!aliasHost && rule.host !== data.currentHost) {
					aliasHost = rule.host;
				}
			});
			if (aliasHost) {
				body.appendChild(aliasGuide(aliasHost));
			}
			if (data.rules.length) {
				body.appendChild(rulesTable());
				data.rules.forEach(function (rule) {
					if (rule.snippets) {
						body.appendChild(snippetBlock(rule));
					}
				});
				body.appendChild(el('p', { className: 'slicebk-muted slicebk-small', text: __('New rules start switched off. Check the address, then turn the rule on. An old domain is redirected only when it is pointed at this server; an old folder only where this site has no page.', D) }));
			} else {
				body.appendChild(el('p', { className: 'slicebk-muted', text: __('No rules yet.', D) }));
			}

			var hostInput = el('input', { type: 'text', id: 'slicebk-redirect-host', className: 'regular-text', placeholder: 'old-site.com', spellcheck: 'false', autocomplete: 'off' });
			var prefixInput = el('input', { type: 'text', id: 'slicebk-redirect-prefix', className: 'regular-text', placeholder: '/old-folder', spellcheck: 'false', autocomplete: 'off' });
			body.appendChild(el('div', { className: 'slicebk-url-row' }, [
				el('label', { className: 'slicebk-field' }, [el('span', { className: 'slicebk-field__label', text: __('Old domain', D) }), hostInput]),
				el('label', { className: 'slicebk-field' }, [el('span', { className: 'slicebk-field__label', text: __('Old folder (optional)', D) }), prefixInput])
			]));
			body.appendChild(el('p', {}, [button(__('Add rule', D), function () {
				run('add', { host: hostInput.value, prefix: prefixInput.value }).then(function (saved) {
					// Keep what was typed when the server refused the rule, so it can be corrected.
					if (saved) {
						hostInput.value = '';
						prefixInput.value = '';
					}
				});
			})]));

			testSection().forEach(function (node) { body.appendChild(node); });

			body.appendChild(el('h3', { className: 'slicebk-subtitle', text: __('Pages whose address changed', D) }));
			var paths = data.paths;
			if (!paths.available) {
				body.appendChild(el('p', { className: 'slicebk-muted', text: __('This uses the address check that runs after a restore. There is no check yet.', D) }));
				return;
			}
			if (data.mapCsvUrl) {
				body.appendChild(el('p', {}, [el('a', { className: 'button', href: data.mapCsvUrl, text: __('Download the redirect map (CSV)', D) })]));
			}
			body.appendChild(el('p', { text: sprintf(__('The last address check found %1$d addresses that now have a new address and %2$d that may match another page.', D), paths.moved, paths.suggested) }));
			var include = el('input', { type: 'checkbox', id: 'slicebk-redirect-include' });
			body.appendChild(el('label', { className: 'slicebk-check' }, [include, el('span', { text: __('Also include the ones that may match another page (review the list first)', D) })]));
			body.appendChild(el('p', {}, [button(paths.count ? __('Rebuild the list', D) : __('Create redirects for these addresses', D), function () {
				run('paths_apply', { include_suggested: include.checked ? '1' : '0' });
			})]));
			if (paths.count) {
				body.appendChild(el('p', { text: sprintf(paths.active ? __('%d redirects are on.', D) : __('%d redirects are stored but switched off.', D), paths.count) }));
				body.appendChild(el('p', {}, [
					button(paths.active ? __('Turn off', D) : __('Turn on', D), function () { run('paths_toggle', { active: paths.active ? '0' : '1' }); }),
					' ',
					button(__('Remove the list', D), function () {
						confirmDialog({
							title: __('Remove the redirect list?', D),
							message: sprintf(__('All %d stored page redirects are deleted. You can create them again from the last address check.', D), paths.count),
							confirmLabel: __('Remove', D),
							danger: true
						}).then(function (ok) {
							if (ok) {
								run('paths_clear');
							}
						});
					}, 'button-link slicebk-link-danger')
				]));
			}
		}

		render();
		return { render: render };
	}());

	/* ------------------------------------------------------------------ */
	/* Guided flows                                                        */
	/* ------------------------------------------------------------------ */

	// A flow only explains and points: every action uses the normal screens, so it sends the same requests.
	// A step with "waitFor" moves on by itself when that happens; "Next step" always works too.
	var checkStep = {
		title: __('Check this server', D),
		text: __('These checks ran when the page loaded. Fix anything marked Failed before you continue.', D),
		preflight: true
	};
	var finishOnNewSite = {
		title: __('Finish on the new site', D),
		text: __('Install WordPress and Slice Backup there. Open Slice Backup > Restore, upload the file, check the addresses, then restore. Afterwards log in with an account from this site.', D)
	};
	var downloadStep = {
		title: __('Download the file', D),
		text: __('Use "Download" on the "Backup ready" card, or later under Saved backups. The file may hold passwords and personal data, so keep it private.', D),
		actions: [{ label: __('Open saved backups', D), tab: 'backups' }]
	};

	var flows = {
		move: {
			title: __('Move to a new host', D),
			steps: [
				checkStep,
				{
					title: __('Create the backup', D),
					text: __('Keep "Everything" selected for a move, then select "Create backup". Progress is shown on this screen.', D),
					actions: [{ label: __('Go to the backup form', D), tab: 'export', focus: 'slicebk-export-start' }],
					waitFor: 'export'
				},
				downloadStep,
				finishOnNewSite
			]
		},
		staging: {
			title: __('Copy to staging', D),
			steps: [
				checkStep,
				{
					title: __('Get the staging site\'s key', D),
					text: __('You need a staging site that already has WordPress and Slice Backup: this plugin does not create one. There, open Slice Backup > Migration and create a transfer key.', D)
				},
				{
					title: __('Send this site', D),
					text: __('Paste the key, check it, then send. With "Restore it on the other site" ticked, you are asked to confirm before the staging site is overwritten.', D),
					actions: [{ label: __('Go to "Send this site"', D), tab: 'migrate', section: 'slicebk-migrate-send', focus: 'slicebk-push-key' }],
					waitFor: 'push'
				},
				{
					title: __('Check the staging site', D),
					text: __('Log in there with an account from this site and check some pages. If you sent without restoring, restore it there under Saved backups. Then revoke the transfer key on the staging site.', D)
				}
			]
		},
		subsite: {
			title: __('Extract a multisite subsite', D),
			steps: [
				checkStep,
				{
					title: __('Choose the site and create the backup', D),
					text: __('Choose "One site", pick it, keep "Convert to a standalone site" ticked, then select "Create backup".', D),
					actions: [{
						label: __('Choose the site', D),
						tab: 'export',
						focus: 'slicebk-subsite',
						run: function () {
							var radio = $('input[name="multisite_mode"][value="subsite"]');
							if (radio) {
								radio.click();
							}
						}
					}],
					waitFor: 'export'
				},
				downloadStep,
				finishOnNewSite
			]
		},
		schedule: {
			title: __('Schedule backups', D),
			steps: [
				checkStep,
				{
					title: __('Add cloud storage (optional)', D),
					text: __('A copy away from this server protects you if the server fails. Use your own storage account, then "Test connection" and save.', D),
					actions: [{ label: __('Open cloud storage', D), tab: 'settings', section: 'slicebk-set-cloud' }]
				},
				{
					title: __('Turn on the schedule', D),
					text: __('Tick "Back up automatically", choose how often and what to keep, then "Save schedule".', D),
					actions: [{ label: __('Open the schedule', D), tab: 'settings', section: 'slicebk-set-schedule' }],
					waitFor: 'schedule'
				},
				{
					title: __('Done', D),
					text: __('The next run is shown under Settings. Scheduled backups depend on WP-Cron, which runs when the site is visited: on a quiet site, add a server cron job.', D),
					actions: [{ label: __('See the next run', D), tab: 'settings', section: 'slicebk-set-schedule' }]
				}
			]
		},
		restore: {
			title: __('Restore my site', D),
			steps: [
				checkStep,
				{
					title: __('Choose the backup', D),
					text: __('Upload a backup file, or choose "Use a saved backup". Enter the passphrase if it is encrypted.', D),
					actions: [{ label: __('Choose a backup', D), tab: 'import' }],
					waitFor: 'bundle'
				},
				{
					title: __('Review and restore', D),
					text: __('Read what will be overwritten, tick the box, then "Restore now". You are asked to confirm once more.', D),
					actions: [{ label: __('Go to the restore button', D), tab: 'import', focus: 'slicebk-restore-confirm' }],
					waitFor: 'restore'
				},
				{
					title: __('After the restore', D),
					text: __('Log in with an account from the backup and check your pages. The database, plugins and themes can be put back for 7 days with "Undo this restore".', D),
					actions: [{ label: __('Open the restore report', D), tab: 'import' }]
				}
			]
		}
	};

	var flow = { key: null, step: 0 };

	function renderFlow() {
		var box = $('#slicebk-flow');
		if (!box) {
			return;
		}
		box.textContent = '';
		box.hidden = !flow.key;
		if (!flow.key) {
			return;
		}
		var current = flows[flow.key];
		var step = current.steps[flow.step];
		var last = flow.step === current.steps.length - 1;

		box.appendChild(el('div', { className: 'slicebk-flow__head' }, [
			el('h2', { className: 'slicebk-card__title', id: 'slicebk-flow-title', tabindex: '-1', text: current.title }),
			el('button', { type: 'button', className: 'button-link', text: __('Close guide', D), onClick: closeFlow })
		]));
		box.appendChild(el('ol', { className: 'slicebk-flow__steps' }, current.steps.map(function (s, index) {
			var done = index < flow.step;
			return el('li', { className: done ? 'is-done' : '', 'aria-current': index === flow.step ? 'step' : null }, [
				el('span', { className: 'slicebk-step', 'aria-hidden': 'true' }, [done ? icon('dashicons-yes') : String(index + 1)]),
				el('span', { text: s.title }),
				done ? el('span', { className: 'screen-reader-text', text: __('(done)', D) }) : null
			]);
		})));

		/* translators: 1: step number, 2: number of steps, 3: step title. */
		box.appendChild(el('h3', { className: 'slicebk-subtitle', text: sprintf(__('Step %1$d of %2$d: %3$s', D), flow.step + 1, current.steps.length, step.title) }));
		box.appendChild(el('p', { text: step.text }));
		var template = $('#slicebk-preflight');
		if (step.preflight && template && template.content) {
			box.appendChild(document.importNode(template.content, true));
		}

		var buttons = (step.actions || []).map(function (action) {
			return el('button', {
				type: 'button',
				className: 'button button-primary',
				text: action.label,
				'data-go-tab': action.tab,
				'data-go-section': action.section,
				'data-go-focus': action.focus,
				onClick: action.run
			});
		});
		if (flow.step > 0) {
			buttons.push(el('button', { type: 'button', className: 'button', text: __('Back', D), onClick: function () { setFlowStep(flow.step - 1, true); } }));
		}
		buttons.push(el('button', {
			type: 'button',
			className: 'button' + (step.actions ? '' : ' button-primary'),
			text: last ? __('Finish', D) : __('Next step', D),
			onClick: last ? closeFlow : function () { setFlowStep(flow.step + 1, true); }
		}));
		box.appendChild(el('div', { className: 'slicebk-inline slicebk-flow__actions' }, buttons));
	}

	function setFlowStep(step, focus) {
		flow.step = step;
		renderFlow();
		var current = flows[flow.key];
		announce(sprintf(__('Step %1$d of %2$d: %3$s', D), step + 1, current.steps.length, current.steps[step].title));
		if (focus) {
			$('#slicebk-flow-title').focus();
		}
	}

	function closeFlow() {
		var key = flow.key;
		flow.key = null;
		renderFlow();
		var card = $('[data-flow="' + key + '"]');
		if (card && card.offsetParent !== null) {
			card.focus();
		} else {
			var tab = $('.slicebk-tab.is-active');
			if (tab) {
				tab.focus();
			}
		}
	}

	/* Something the current step was waiting for has happened. Focus stays with the result. */
	function flowEvent(name) {
		if (!flow || !flow.key) {
			return;
		}
		var steps = flows[flow.key].steps;
		if (steps[flow.step].waitFor === name && flow.step < steps.length - 1) {
			setFlowStep(flow.step + 1, false);
		}
	}

	document.addEventListener('click', function (event) {
		var card = event.target.closest ? event.target.closest('[data-flow]') : null;
		if (card && flows[card.getAttribute('data-flow')]) {
			flow.key = card.getAttribute('data-flow');
			setFlowStep(0, true);
		}
	});

	/* ------------------------------------------------------------------ */
	/* Getting-started checklist                                           */
	/* ------------------------------------------------------------------ */

	// Only "dismissed" and "a backup was downloaded" are remembered, in this browser.
	(function () {
		var card = $('#slicebk-checklist');
		if (!card) {
			return;
		}
		var show = $('#slicebk-checklist-show');

		function read(key) {
			try {
				return window.localStorage.getItem('slicebk-' + key) === '1';
			} catch (e) {
				return false;
			}
		}

		function write(key, on) {
			try {
				window.localStorage.setItem('slicebk-' + key, on ? '1' : '0');
			} catch (e) { /* storage may be blocked; the choice then lasts for this page only */ }
		}

		function tick(key) {
			var item = $('[data-task="' + key + '"]', card);
			if (!item) {
				return;
			}
			item.classList.add('is-done');
			$('.dashicons', item).className = 'dashicons dashicons-yes-alt';
			$('.slicebk-tasks__state', item).textContent = __('Done:', D);
			$('.slicebk-tasks__go', item).hidden = true;
		}

		function count() {
			/* translators: 1: finished steps, 2: all steps. */
			$('#slicebk-checklist-count').textContent = sprintf(__('%1$d of %2$d done', D), $$('li.is-done', card).length, $$('li', card).length);
		}

		function setDismissed(dismissed) {
			card.hidden = dismissed;
			show.hidden = !dismissed;
		}

		if (read('downloaded')) {
			tick('offsite');
		}
		count();
		setDismissed(read('checklist-dismissed'));

		$('#slicebk-checklist-dismiss').addEventListener('click', function () {
			write('checklist-dismissed', true);
			setDismissed(true);
			show.focus();
		});
		show.addEventListener('click', function () {
			write('checklist-dismissed', false);
			setDismissed(false);
			$('#slicebk-checklist-dismiss').focus();
		});

		document.addEventListener('click', function (event) {
			var link = event.target.closest ? event.target.closest('a[href*="action=slice_backup_download"], #slicebk-export-download') : null;
			if (link) {
				write('downloaded', true);
				tick('offsite');
				count();
			}
		});
	}());

	/* ------------------------------------------------------------------ */
	/* Basic / Advanced                                                    */
	/* ------------------------------------------------------------------ */

	// Only a screen preference: it is kept in this browser and never sent to the server. The
	// controls stay in the same form while hidden, so a request carries the same fields either way.
	var Advanced = (function () {
		function apply(name, open) {
			var button = $('[data-adv="' + name + '"]');
			if (!button) {
				return;
			}
			button.setAttribute('aria-expanded', open ? 'true' : 'false');
			if (name === 'export') {
				var body = $('#slicebk-adv-export');
				if (body) {
					body.hidden = !open;
				}
				updateExportSummary();
			} else {
				$$('.slicebk-adv-only').forEach(function (node) {
					node.hidden = !open;
				});
				var active = $('[data-source].is-active');
				if (!open && active && active.classList.contains('slicebk-adv-only')) {
					setSource('upload');
				}
				updateRestoreNote();
			}
		}

		document.addEventListener('click', function (event) {
			var button = event.target.closest ? event.target.closest('[data-adv]') : null;
			if (button) {
				apply(button.dataset.adv, button.getAttribute('aria-expanded') !== 'true');
			}
		});

		// Always closed when the screen opens, so first-time users see only the simple view.
		apply('export', false);
		apply('import', false);
		return { apply: apply };
	}());

	/* ------------------------------------------------------------------ */
	/* Tables on small screens                                             */
	/* ------------------------------------------------------------------ */

	// Each row becomes a card on narrow screens, so every cell carries its column heading. The roles
	// keep the table meaning for screen readers when CSS changes the display.
	function labelTables() {
		$$('.slicebk-table').forEach(function (table) {
			var headings = $$('thead th', table).map(function (th) {
				th.setAttribute('role', 'columnheader');
				return th.textContent.trim();
			});
			table.setAttribute('role', 'table');
			$$('thead, tbody', table).forEach(function (group) { group.setAttribute('role', 'rowgroup'); });
			$$('tr', table).forEach(function (row) { row.setAttribute('role', 'row'); });
			$$('tbody tr', table).forEach(function (row) {
				$$('td', row).forEach(function (cell, index) {
					cell.setAttribute('role', 'cell');
					cell.setAttribute('data-label', headings[index] || '');
				});
			});
		});
	}

	var app = $('#slicebk-app');
	if (app && window.MutationObserver) {
		new window.MutationObserver(labelTables).observe(app, { childList: true, subtree: true });
	}
	labelTables();

	/* ------------------------------------------------------------------ */
	/* Start                                                               */
	/* ------------------------------------------------------------------ */

	activateTab((window.location.hash || '#home').slice(1));
	Jobs.resume();
}());
