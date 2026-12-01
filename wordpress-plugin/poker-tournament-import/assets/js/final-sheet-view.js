/* global tdwpFinalSheet, TDWPFinalSheet, HyperFormula */
/**
 * Final Chip Sheet: computed table renderer (members, guests, admin preview).
 */
(function () {
	'use strict';

	var cfg = window.tdwpFinalSheet || { restUrl: '', nonce: '', i18n: {} };
	var t = cfg.i18n || {};

	/** URL for a path, either pretty (/wp-json/...) or plain (?rest_route=...). */
	function apiUrl(path, plain) {
		if (plain && cfg.restRouteUrl) {
			return cfg.restRouteUrl.replace('__PATH__', encodeURIComponent(path).replace(/%2F/g, '/'));
		}
		return cfg.restUrl + path;
	}

	/** Short readable description of a non-JSON (usually HTML) response. */
	function describeHtml(res, text) {
		var m = /<title[^>]*>([^<]*)<\/title>/i.exec(text || '');
		var title = m ? m[1].trim() : '';
		return 'Server returned HTTP ' + res.status + ' (' + (title || 'an HTML page instead of data') +
			'). Check that the REST API is reachable (Settings > Permalinks > Save) and the PHP error log.';
	}

	function request(path, opts, plain) {
		var headers = { 'X-WP-Nonce': cfg.nonce, Accept: 'application/json' };
		if (opts.body) { headers['Content-Type'] = 'application/json'; }
		return fetch(apiUrl(path, plain), {
			method: opts.method || 'GET',
			credentials: 'same-origin',
			headers: headers,
			body: opts.body ? JSON.stringify(opts.body) : undefined
		}).then(function (res) {
			return res.text().then(function (text) {
				var data;
				try {
					data = JSON.parse(text);
				} catch (e) {
					var err = new Error(describeHtml(res, text));
					err.status = res.status;
					err.code = 'invalid_json';
					throw err;
				}
				if (!res.ok) {
					var err2 = new Error((data && data.message) || res.statusText);
					err2.status = res.status;
					err2.code = data && data.code;
					throw err2;
				}
				return data;
			});
		});
	}

	function api(path, opts) {
		opts = opts || {};
		return request(path, opts, false).catch(function (e) {
			// Pretty /wp-json/ URLs break when rewrite rules are flushed or a
			// plugin intercepts them; retry with the plain ?rest_route= form.
			// Only retry when the request can't have run (404) or is a safe GET.
			if (e.code === 'invalid_json' && cfg.restRouteUrl && (e.status === 404 || !opts.method || opts.method === 'GET')) {
				return request(path, opts, true);
			}
			throw e;
		});
	}

	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'text') { node.textContent = attrs[k]; } else if (k === 'class') { node.className = attrs[k]; } else { node.setAttribute(k, attrs[k]); }
		});
		(children || []).forEach(function (c) { if (c) { node.appendChild(c); } });
		return node;
	}

	function format(v) {
		if (v === null || v === undefined) { return ''; }
		if (typeof v === 'number') {
			return Number.isInteger(v) ? v.toLocaleString() : v.toLocaleString(undefined, { maximumFractionDigits: 2 });
		}
		if (typeof v === 'boolean') { return v ? 'TRUE' : 'FALSE'; }
		return String(v);
	}

	/** Column index of a binding in the template player row, or -1. */
	function bindingColumn(template, name) {
		return (template.row || []).findIndex(function (raw) {
			return typeof raw === 'string' && raw.trim().toLowerCase() === '@' + name;
		});
	}

	/** Evaluate a payload into {values, dataStart, players}. */
	function evaluate(payload, template) {
		template = template || payload.template;
		var expanded = TDWPFinalSheet.expand(template, payload.players);
		var values = TDWPFinalSheet.compute(expanded.grid, payload.names, window.HyperFormula);
		return { values: values, dataStart: expanded.dataStart, players: payload.players, template: template };
	}

	/**
	 * Render a computed sheet into a container.
	 * opts: {admin: bool, onToggle(field, value, player)}
	 */
	function render(container, payload, opts) {
		opts = opts || {};
		var result;
		try {
			result = evaluate(payload, opts.template);
		} catch (e) {
			container.innerHTML = '';
			container.appendChild(el('p', { class: 'tdwp-fs-error', text: e.message }));
			return;
		}
		var admin = !!opts.admin;
		var template = result.template;
		var hidden = admin && !opts.memberPreview ? [] : ((payload.settings && payload.settings.hidden_columns) || []);
		var attCol = bindingColumn(template, 'attending');
		var llCol = (payload.settings && payload.settings.last_longer_enabled) ? bindingColumn(template, 'last_longer') : -1;
		var showAll = admin && !opts.memberPreview;
		var open = payload.status === 'open';
		var width = 0;
		result.values.forEach(function (r) { width = Math.max(width, r.length); });

		container.innerHTML = '';
		var heading = payload.season_title || payload.title;
		if (heading && !opts.noHeading) {
			container.appendChild(el('h1', { class: 'tdwp-fs-title', text: heading }));
		}

		// Status line for the current member.
		var me = payload.me || {};
		var msg = '';
		if (!showAll) {
			if (!me.logged_in) { msg = t.loginToTick; } else if (!me.player_uuid) { msg = t.notLinked; } else if (!me.on_sheet) { msg = t.notOnSheet; } else if (!open) { msg = t.locked; }
		}
		if (msg) { container.appendChild(el('p', { class: 'tdwp-fs-notice', text: msg })); }

		var table = el('table', { class: 'tdwp-fs-table' });
		var tbody = el('tbody');
		var visibleData = 0;

		result.values.forEach(function (row, r) {
			var isData = r >= result.dataStart && r < result.dataStart + result.players.length;
			var player = isData ? result.players[r - result.dataStart] : null;
			var isBlankData = r >= result.dataStart && r < result.dataStart + Math.max(result.players.length, 1) && !player;
			if (isBlankData) { return; }
			if (player && !showAll && !player.attending && !player.is_me) { return; }
			if (player) { visibleData++; }
			var tr = el('tr', { class: player ? ('tdwp-fs-player' + (player.attending ? ' is-attending' : ' is-absent') + (player.is_me ? ' is-me' : '')) : (r < result.dataStart ? 'tdwp-fs-head' : 'tdwp-fs-foot') });
			for (var c = 0; c < width; c++) {
				if (hidden.indexOf(c) >= 0) { continue; }
				var td = el(r < result.dataStart ? 'th' : 'td');
				var v = row[c];
				if (player && (c === attCol || c === llCol)) {
					var field = c === attCol ? 'attending' : 'last_longer';
					var canEdit = admin || (player.is_me && open);
					if (canEdit && opts.onToggle) {
						var box = el('input', { type: 'checkbox', 'aria-label': (field === 'attending' ? t.attending : t.lastLonger) + ' ' + player.name });
						box.checked = !!player[field];
						(function (f, p, b) {
							b.addEventListener('change', function () { opts.onToggle(f, b.checked, p, b); });
						}(field, player, box));
						td.appendChild(box);
					} else {
						td.textContent = player[field] ? '✓' : '';
					}
					td.className = 'tdwp-fs-check';
				} else {
					td.textContent = format(v);
					if (typeof v === 'number') { td.className = 'tdwp-fs-num'; }
					if (typeof v === 'string' && v.charAt(0) === '#') { td.className = 'tdwp-fs-err'; }
				}
				tr.appendChild(td);
			}
			tbody.appendChild(tr);
		});
		table.appendChild(tbody);
		appendPrizeFooters(tbody, payload, width - hidden.filter(function (h) { return h < width; }).length);
		var wrap = el('div', { class: 'tdwp-fs-scroll' }, [table]);
		container.appendChild(wrap);
		if (!showAll && visibleData === 0) {
			container.appendChild(el('p', { class: 'tdwp-fs-notice', text: t.nobody }));
		}
	}

	var PLACES = ['1:a', '2:a', '3:e', '4:e', '5:e', '6:e', '7:e', '8:e', '9:e', '10:e'];

	/** One auto footer block: title row + one row per paid place. */
	function prizeBlock(tbody, cols, title, pool, entrants, tiers) {
		var amounts = TDWPFinalSheet.splitPool(pool, entrants, tiers);
		if (!amounts.length) { return; }
		function row(label, value, cls) {
			var tr = el('tr', { class: 'tdwp-fs-prize ' + (cls || '') });
			tr.appendChild(el('td', { colspan: String(Math.max(1, cols - 1)), text: label }));
			tr.appendChild(el('td', { class: 'tdwp-fs-num', text: format(value) }));
			tbody.appendChild(tr);
		}
		row(title + ' (' + entrants + ')', pool, 'tdwp-fs-prize-title');
		amounts.forEach(function (a, i) { row(PLACES[i] || (i + 1) + ':e', a); });
	}

	/** Prize pool and Last Longer payouts, added automatically when configured. */
	function appendPrizeFooters(tbody, payload, cols) {
		var s = payload.settings || {};
		var n = payload.names || {};
		var tiers = TDWPFinalSheet.parseTiers(s.payout_tiers);
		var players = payload.players || [];
		var attending = players.filter(function (p) { return p.attending; }).length;
		var ll = players.filter(function (p) { return p.last_longer; }).length;
		if (n.PRIZE_POOL > 0) {
			prizeBlock(tbody, cols, t.prizePool || 'Prispott', n.PRIZE_POOL, attending, tiers);
		}
		if (s.last_longer_enabled && n.LL_COST > 0 && ll > 0) {
			prizeBlock(tbody, cols, t.llPool || 'Last Longer', ll * n.LL_COST, ll, tiers);
		}
	}

	/** Toggle handler shared by view and admin. */
	function toggler(sheetId, refresh, extra) {
		return function (field, value, player, box) {
			box.disabled = true;
			var body = { field: field, value: value ? 1 : 0 };
			if (extra && extra.admin) { body.player_uuid = player.uuid; }
			api('/' + sheetId + '/attendance', { method: 'POST', body: body })
				.then(refresh)
				.catch(function (e) {
					box.checked = !value;
					box.disabled = false;
					window.alert((t.saveFailed || 'Error') + ' ' + e.message);
				});
		};
	}

	function mountView(container) {
		var id = container.getAttribute('data-sheet-id');
		function draw(payload) {
			render(container, payload, { onToggle: toggler(id, draw) });
		}
		function load() {
			return api('/' + id).then(draw).catch(function (e) {
				container.innerHTML = '';
				container.appendChild(el('p', { class: 'tdwp-fs-notice', text: e.message }));
			});
		}
		load();
		setInterval(function () {
			if (!document.hidden && !container.querySelector('input:disabled')) { load(); }
		}, 30000);
	}

	window.TDWPFinalSheetView = { api: api, el: el, render: render, evaluate: evaluate, toggler: toggler, format: format };

	document.addEventListener('DOMContentLoaded', function () {
		document.querySelectorAll('.tdwp-final-sheet[data-mode="view"]').forEach(mountView);
	});
}());
