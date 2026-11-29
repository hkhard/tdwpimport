/* global tdwpFinalSheetAdmin, TDWPFinalSheet, TDWPFinalSheetView */
/**
 * Final Chip Sheet: admin editor.
 */
(function () {
	'use strict';

	var V = window.TDWPFinalSheetView;
	var E = window.TDWPFinalSheet;
	var data = window.tdwpFinalSheetAdmin || { seasons: [], events: [], players: [], users: [] };
	var el = V.el;

	var state = { sheetId: null, payload: null, template: null, dirty: false, sel: null, memberPreview: false };
	var root;

	function clone(o) { return JSON.parse(JSON.stringify(o)); }

	/* Template coordinates: header rows, then the player row, then footer rows. */
	function rowsOf(tpl) {
		var rows = [];
		tpl.header.forEach(function (r, i) { rows.push({ part: 'header', index: i, cells: r }); });
		rows.push({ part: 'row', index: 0, cells: tpl.row });
		tpl.footer.forEach(function (r, i) { rows.push({ part: 'footer', index: i, cells: r }); });
		return rows;
	}

	function width(tpl) {
		var w = 0;
		rowsOf(tpl).forEach(function (r) { w = Math.max(w, r.cells.length); });
		return Math.max(w, 1);
	}

	function setCell(r, c, value) {
		var row = rowsOf(state.template)[r];
		while (row.cells.length <= c) { row.cells.push(''); }
		row.cells[c] = value;
		markDirty();
	}

	function markDirty() {
		state.dirty = true;
		var s = root.querySelector('.tdwp-fs-save');
		if (s) { s.classList.add('button-primary'); s.textContent = 'Save changes'; }
		schedulePreview();
	}

	var previewTimer = null;
	function schedulePreview() {
		clearTimeout(previewTimer);
		previewTimer = setTimeout(drawPreview, 250);
	}

	/* ---------------- Rendering ---------------- */

	function option(value, label, selected) {
		var o = el('option', { value: String(value), text: label });
		if (selected) { o.selected = true; }
		return o;
	}

	function field(label, input, help) {
		return el('label', { class: 'tdwp-fs-field' }, [el('span', { text: label }), input, help ? el('small', { text: help }) : null]);
	}

	function drawToolbar(list) {
		var sel = el('select', { class: 'tdwp-fs-sheet-select' });
		if (!list.length) { sel.appendChild(option('', '- no sheets yet -')); }
		list.forEach(function (s) { sel.appendChild(option(s.id, s.title + ' (#' + s.id + ')', s.id === state.sheetId)); });
		sel.addEventListener('change', function () {
			if (state.dirty && !window.confirm('Discard unsaved changes?')) { sel.value = state.sheetId; return; }
			loadSheet(parseInt(sel.value, 10));
		});
		var create = el('button', { class: 'button', type: 'button', text: 'New sheet' });
		create.addEventListener('click', function () {
			var title = window.prompt('Title for the new sheet', 'Final');
			if (title === null) { return; }
			V.api('', { method: 'POST', body: { title: title } }).then(function (r) { init(r.id); });
		});
		var del = el('button', { class: 'button button-link-delete', type: 'button', text: 'Delete sheet' });
		del.addEventListener('click', function () {
			if (!state.sheetId || !window.confirm('Delete this sheet and its attendance? This cannot be undone.')) { return; }
			V.api('/' + state.sheetId, { method: 'DELETE' }).then(function () { init(null); });
		});
		var bar = el('div', { class: 'tdwp-fs-toolbar' }, [sel, create, state.sheetId ? del : null]);
		if (state.sheetId) {
			bar.appendChild(el('code', { text: '[tdwp_final_sheet id="' + state.sheetId + '"]' }));
		}
		return bar;
	}

	function drawSettings() {
		var p = state.payload;
		var s = p.settings;
		var box = el('div', { class: 'tdwp-fs-settings' });

		var title = el('input', { type: 'text', value: p.title });
		title.addEventListener('input', function () { p.title = title.value; markDirty(); });

		var season = el('select');
		season.appendChild(option(0, '- choose season -'));
		data.seasons.forEach(function (x) { season.appendChild(option(x.id, x.title, x.id === p.season_id)); });
		season.addEventListener('change', function () { p.season_id = parseInt(season.value, 10); markDirty(); });

		var base = el('input', { type: 'number', min: '0', step: '100', value: String(s.base_chips) });
		base.addEventListener('input', function () { s.base_chips = parseInt(base.value, 10) || 0; p.names.BASE_CHIPS = s.base_chips; markDirty(); });

		var factor = el('input', { type: 'number', min: '1', step: '1000', value: String(s.chip_factor || 25000) });
		factor.addEventListener('input', function () { s.chip_factor = Math.max(1, parseInt(factor.value, 10) || 1); p.names.CHIP_FACTOR = s.chip_factor; markDirty(); });

		var tcount = el('input', { type: 'number', min: '0', step: '1', value: String(s.season_tournaments || 0) });
		var autoCount = p.names.SEASON_TOURNAMENTS;
		tcount.addEventListener('input', function () { s.season_tournaments = Math.max(0, parseInt(tcount.value, 10) || 0); p.names.SEASON_TOURNAMENTS = s.season_tournaments || autoCount; markDirty(); });

		var fee = el('input', { type: 'number', min: '0', step: '10', value: String(s.tournament_cost || 0) });
		fee.addEventListener('input', function () { s.tournament_cost = Math.max(0, parseInt(fee.value, 10) || 0); p.names.TOURNAMENT_COST = s.tournament_cost; markDirty(); });

		var ll = el('input', { type: 'number', min: '1', step: '10', value: String(s.ll_cost || 200) });
		ll.addEventListener('input', function () { s.ll_cost = parseInt(ll.value, 10) || 0; p.names.LL_COST = s.ll_cost; ll.setCustomValidity(s.ll_cost > 0 ? '' : 'Must be more than 0'); ll.reportValidity(); markDirty(); });

		var event = el('select');

		var prize = el('input', { type: 'number', min: '0', step: '100', value: String(s.prize_pool || 0) });
		prize.addEventListener('input', function () { s.prize_pool = Math.max(0, parseInt(prize.value, 10) || 0); p.names.PRIZE_POOL = s.prize_pool; markDirty(); });

		var tiers = el('textarea', { rows: '4', class: 'tdwp-fs-tiers' });
		tiers.value = s.payout_tiers || E.DEFAULT_TIERS;
		tiers.addEventListener('input', function () { s.payout_tiers = tiers.value; markDirty(); });
		event.appendChild(option(0, p.rtec ? '- no event linked -' : '- RTEC not active -'));
		data.events.forEach(function (x) { event.appendChild(option(x.id, x.title, x.id === s.rtec_event_id)); });
		event.addEventListener('change', function () { s.rtec_event_id = parseInt(event.value, 10); markDirty(); });

		function check(key, label) {
			var c = el('input', { type: 'checkbox' });
			c.checked = !!s[key];
			c.addEventListener('change', function () { s[key] = c.checked; markDirty(); });
			return el('label', { class: 'tdwp-fs-check-field' }, [c, el('span', { text: ' ' + label })]);
		}

		var hidden = el('input', { type: 'text', value: (s.hidden_columns || []).map(E.indexToCol).join(', '), placeholder: 'e.g. H, J' });
		hidden.addEventListener('input', function () {
			s.hidden_columns = hidden.value.split(/[\s,;]+/).filter(Boolean).map(function (x) { return E.colToIndex(x.toUpperCase()); }).filter(function (n) { return n >= 0; });
			markDirty();
		});

		var status = el('select');
		status.appendChild(option('open', 'Open: members can tick', p.status === 'open'));
		status.appendChild(option('locked', 'Locked: attendance closed', p.status === 'locked'));
		status.addEventListener('change', function () { p.status = status.value; markDirty(); });

		box.appendChild(field('Title', title));
		box.appendChild(field('Season (shown as heading)', season));
		box.appendChild(field('Base chip count', base, 'Use BASE_CHIPS in formulas'));
		box.appendChild(field('Chip factor (Markerfaktor)', factor, 'Average target stack per player. CHIP_FACTOR'));
		box.appendChild(field('Tournaments in season', tcount, '0 = count automatically. SEASON_TOURNAMENTS'));
		box.appendChild(field('Tournament cost (kr)', fee, '0 allowed. TOURNAMENT_COST in formulas'));
		box.appendChild(field('Last Longer cost (kr)', ll, 'Must be over 0. LL_COST in formulas'));
		box.appendChild(field('Total prize pool (kr)', prize, 'Over 0 adds a payout footer. PRIZE_POOL in formulas'));
		box.appendChild(field('Payout split by entrants', tiers, 'One line per tier: "from players: % per place", e.g. 13: 40/27/20/13. Used for prize pool and Last Longer.'));
		box.appendChild(field('Events Calendar event', event, 'Registrations mark players as attending'));
		box.appendChild(field('Columns hidden from members', hidden));
		box.appendChild(field('Status', status));
		box.appendChild(check('guest_view', 'Visitors who are not logged in can view'));
		box.appendChild(check('last_longer_enabled', 'Members can tick "Last longer"'));
		return box;
	}

	function drawEditor() {
		var tpl = state.template;
		var w = width(tpl);
		var rows = rowsOf(tpl);
		var wrap = el('div', { class: 'tdwp-fs-editor' });

		var ref = el('span', { class: 'tdwp-fs-ref', text: '' });
		var bar = el('input', { type: 'text', class: 'tdwp-fs-formula-bar', placeholder: 'Select a cell. Type a value, =FORMULA, or @binding' });
		var bindSel = el('select', { class: 'tdwp-fs-bind' });
		bindSel.appendChild(option('', 'Insert…'));
		E.BINDINGS.forEach(function (b) { bindSel.appendChild(option('@' + b, '@' + b + ' (player data)')); });
		['BASE_CHIPS', 'CHIP_FACTOR', 'TOURNAMENT_COST', 'LL_COST', 'PRIZE_POOL', 'SEASON_TOURNAMENTS', 'PLAYER_COUNT', 'ATTENDING_COUNT'].forEach(function (n) { bindSel.appendChild(option(n, n + ' (value)')); });
		bindSel.addEventListener('change', function () {
			if (!state.sel || !bindSel.value) { return; }
			var v = bindSel.value.charAt(0) === '@' ? bindSel.value : (bar.value.charAt(0) === '=' ? bar.value + bindSel.value : '=' + bindSel.value);
			bar.value = v;
			commitBar();
			bindSel.value = '';
		});
		wrap.appendChild(el('div', { class: 'tdwp-fs-formula' }, [ref, bar, bindSel]));

		function commitBar() {
			if (!state.sel) { return; }
			setCell(state.sel.r, state.sel.c, bar.value);
			var input = wrap.querySelector('input[data-r="' + state.sel.r + '"][data-c="' + state.sel.c + '"]');
			if (input) { input.value = bar.value; }
		}
		bar.addEventListener('input', commitBar);
		bar.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); moveSel(1, 0); } });

		function moveSel(dr, dc) {
			if (!state.sel) { return; }
			var nr = Math.max(0, Math.min(rows.length - 1, state.sel.r + dr));
			var nc = Math.max(0, Math.min(w - 1, state.sel.c + dc));
			var input = wrap.querySelector('input[data-r="' + nr + '"][data-c="' + nc + '"]');
			if (input) { input.focus(); }
		}

		var table = el('table', { class: 'tdwp-fs-grid' });
		var head = el('tr', {}, [el('th', { text: '' })]);
		for (var c = 0; c < w; c++) { head.appendChild(el('th', { text: E.indexToCol(c) })); }
		head.appendChild(el('th', { text: '' }));
		table.appendChild(head);

		rows.forEach(function (row, r) {
			var label = row.part === 'row' ? (r + 1) + ' ↻' : String(r + 1);
			var tr = el('tr', { class: 'tdwp-fs-part-' + row.part }, [el('th', { text: label, title: row.part === 'row' ? 'Player row: repeated once per player' : '' })]);
			for (var c2 = 0; c2 < w; c2++) {
				var input = el('input', { type: 'text', 'data-r': String(r), 'data-c': String(c2), value: row.cells[c2] == null ? '' : String(row.cells[c2]) });
				if (/^=/.test(input.value)) { input.classList.add('is-formula'); }
				if (/^@/.test(input.value)) { input.classList.add('is-binding'); }
				(function (rr, cc, inp) {
					inp.addEventListener('focus', function () {
						state.sel = { r: rr, c: cc };
						ref.textContent = E.indexToCol(cc) + (rr + 1);
						bar.value = inp.value;
						wrap.querySelectorAll('input.is-selected').forEach(function (x) { x.classList.remove('is-selected'); });
						inp.classList.add('is-selected');
					});
					inp.addEventListener('input', function () {
						setCell(rr, cc, inp.value);
						bar.value = inp.value;
						inp.classList.toggle('is-formula', /^=/.test(inp.value));
						inp.classList.toggle('is-binding', /^@/.test(inp.value));
					});
					inp.addEventListener('keydown', function (e) {
						if (e.key === 'Enter') { e.preventDefault(); moveSel(e.shiftKey ? -1 : 1, 0); }
						if (e.key === 'ArrowDown') { moveSel(1, 0); }
						if (e.key === 'ArrowUp') { moveSel(-1, 0); }
					});
				}(r, c2, input));
				tr.appendChild(el('td', {}, [input]));
			}
			var actions = el('td', { class: 'tdwp-fs-row-actions' });
			if (row.part !== 'row') {
				var rm = el('button', { type: 'button', class: 'button-link', title: 'Remove row', text: '✕' });
				rm.addEventListener('click', function () {
					state.template[row.part].splice(row.index, 1);
					rebaseRemoved(r);
					markDirty();
					drawAll();
				});
				actions.appendChild(rm);
			}
			tr.appendChild(actions);
			table.appendChild(tr);
		});
		wrap.appendChild(el('div', { class: 'tdwp-fs-scroll' }, [table]));

		function btn(text, fn) {
			var b = el('button', { type: 'button', class: 'button', text: text });
			b.addEventListener('click', function () { fn(); markDirty(); drawAll(); });
			return b;
		}
		wrap.appendChild(el('div', { class: 'tdwp-fs-grid-actions' }, [
			btn('+ Header row', function () { insertRow('header'); }),
			btn('+ Footer row', function () { insertRow('footer'); }),
			btn('+ Column', function () { rowsOf(state.template).forEach(function (rr) { while (rr.cells.length < w + 1) { rr.cells.push(''); } }); }),
			btn('− Last column', function () { rowsOf(state.template).forEach(function (rr) { rr.cells.length = Math.min(rr.cells.length, w - 1); }); }),
			btn('Reset to default template', function () {
				if (data.defaultTemplate && window.confirm('Replace this template with the latest default (incl. Last Longer payouts)? Your formula edits are lost.')) {
					state.template = clone(data.defaultTemplate);
				}
			})
		]));
		wrap.appendChild(el('p', { class: 'description', text: 'The ↻ row is repeated for every player in the season. Write formulas for that row as if it were the only one (like the first row in Excel): relative references move down per player, and SUM ranges over the ↻ row cover all players. Data tokens: @rank @name @tournaments @points @attending @last_longer.' }));
		return wrap;
	}

	/* Keep references valid when a row is inserted/removed in template coordinates. */
	function shiftAll(fn) {
		rowsOf(state.template).forEach(function (row) {
			row.cells = row.cells.map(function (raw) {
				return typeof raw === 'string' && raw.charAt(0) === '=' ? E.rewriteRefs(raw, fn) : raw;
			});
			if (row.part === 'row') { state.template.row = row.cells; } else { state.template[row.part][row.index] = row.cells; }
		});
	}

	function insertRow(part) {
		var tpl = state.template;
		var at = part === 'header' ? tpl.header.length : tpl.header.length + 1 + tpl.footer.length;
		shiftAll(function (r) { return r >= at ? r + 1 : r; });
		tpl[part].push([]);
	}

	function rebaseRemoved(at) {
		shiftAll(function (r) { return r > at ? r - 1 : r; });
	}

	function drawImport() {
		var box = el('details', { class: 'tdwp-fs-import' });
		box.appendChild(el('summary', { text: 'Import from Excel (paste)' }));
		var ta = el('textarea', { rows: '6', placeholder: 'Copy the whole sheet in Excel (with formulas shown: Ctrl+` / Formulas › Show formulas) and paste here.' });
		var first = el('input', { type: 'number', min: '1', value: '3' });
		var last = el('input', { type: 'number', min: '1', value: '27' });
		var binds = el('input', { type: 'text', value: 'A=rank, B=name, C=tournaments, D=points, F=attending, I=last_longer' });
		var go = el('button', { type: 'button', class: 'button', text: 'Replace template with pasted sheet' });
		go.addEventListener('click', function () {
			var grid = E.parseTsv(ta.value);
			var f = parseInt(first.value, 10) - 1;
			var l = parseInt(last.value, 10) - 1;
			if (!grid.length || f < 0 || l < f || l >= grid.length) { window.alert('Check the pasted data and the player row numbers.'); return; }
			var map = {};
			binds.value.split(',').forEach(function (pair) {
				var m = pair.trim().match(/^([A-Za-z]+)\s*=\s*([a-z_]+)$/);
				if (m && E.BINDINGS.indexOf(m[2]) >= 0) { map[E.colToIndex(m[1].toUpperCase())] = m[2]; }
			});
			if (!window.confirm('Replace the current template?')) { return; }
			state.template = E.fromGrid(grid, f, l, map);
			markDirty();
			drawAll();
		});
		box.appendChild(ta);
		box.appendChild(el('div', { class: 'tdwp-fs-import-row' }, [field('First player row', first), field('Last player row', last), field('Data columns', binds)]));
		box.appendChild(go);
		return box;
	}

	function drawLinks() {
		var box = el('details', { class: 'tdwp-fs-links' });
		var unmatched = state.payload.unmatched || [];
		box.appendChild(el('summary', { text: 'Members ↔ players' + (unmatched.length ? ' (' + unmatched.length + ' registrations not matched)' : '') }));
		if (unmatched.length) {
			var ul = el('ul', { class: 'tdwp-fs-unmatched' });
			unmatched.forEach(function (u) { ul.appendChild(el('li', { text: u })); });
			box.appendChild(el('p', { text: 'Events Calendar registrations that could not be matched to a player:' }));
			box.appendChild(ul);
		}
		box.appendChild(el('p', { class: 'description', text: 'Members are matched automatically by short name, then by email. Pick a player to override.' }));
		var table = el('table', { class: 'widefat striped' });
		table.appendChild(el('tr', {}, [el('th', { text: 'User' }), el('th', { text: 'Email' }), el('th', { text: 'Player' })]));
		data.users.forEach(function (u) {
			var sel = el('select');
			sel.appendChild(option('', u.player_uuid && !u.manual ? '(auto) ' + playerName(u.player_uuid) : '- automatic -'));
			data.players.forEach(function (p) { sel.appendChild(option(p.uuid, p.name, u.manual && p.uuid === u.player_uuid)); });
			sel.addEventListener('change', function () {
				V.api('/link-user', { method: 'POST', body: { user_id: u.id, player_uuid: sel.value } }).then(function () {
					u.player_uuid = sel.value; u.manual = !!sel.value;
				}).catch(function (e) { window.alert(e.message); });
			});
			table.appendChild(el('tr', {}, [el('td', { text: u.name }), el('td', { text: u.email }), el('td', {}, [sel])]));
		});
		box.appendChild(table);
		return box;
	}

	function playerName(uuid) {
		var p = data.players.find(function (x) { return x.uuid === uuid; });
		return p ? p.name : uuid;
	}

	var previewBox;
	function drawPreview() {
		if (!previewBox || !state.payload) { return; }
		var payload = clone(state.payload);
		V.render(previewBox, payload, {
			admin: true,
			memberPreview: state.memberPreview,
			template: state.template,
			noHeading: false,
			onToggle: V.toggler(state.sheetId, function (fresh) {
				state.payload.players = fresh.players;
				state.payload.names = fresh.names;
				drawPreview();
			}, { admin: true })
		});
	}

	function drawActions() {
		var save = el('button', { type: 'button', class: 'button tdwp-fs-save' + (state.dirty ? ' button-primary' : ''), text: state.dirty ? 'Save changes' : 'Saved' });
		save.addEventListener('click', saveSheet);
		var sync = el('button', { type: 'button', class: 'button', text: 'Resync from Events Calendar' });
		sync.disabled = !state.payload.settings.rtec_event_id;
		sync.addEventListener('click', function () {
			V.api('/' + state.sheetId + '/sync', { method: 'POST' }).then(function (r) {
				state.payload.players = r.sheet.players;
				state.payload.names = r.sheet.names;
				state.payload.unmatched = r.sheet.unmatched;
				window.alert('Added ' + r.sync.add.length + ', removed ' + r.sync.remove.length + ', unmatched ' + r.sync.unmatched.length + '.');
				drawAll();
			}).catch(function (e) { window.alert(e.message); });
		});
		var mp = el('input', { type: 'checkbox' });
		mp.checked = state.memberPreview;
		mp.addEventListener('change', function () { state.memberPreview = mp.checked; drawPreview(); });
		return el('div', { class: 'tdwp-fs-actions' }, [save, sync, el('label', {}, [mp, el('span', { text: ' Preview as member' })])]);
	}

	function saveSheet() {
		var p = state.payload;
		if (!(p.settings.ll_cost > 0)) { window.alert('Last Longer cost must be more than 0.'); return; }
		V.api('/' + state.sheetId, {
			method: 'POST',
			body: { version: p.version, title: p.title, season_id: p.season_id, status: p.status, settings: p.settings, template: state.template }
		}).then(function (fresh) {
			state.payload = fresh;
			state.template = clone(fresh.template);
			state.dirty = false;
			drawAll();
		}).catch(function (e) {
			window.alert(e.status === 409 ? e.message : 'Save failed: ' + e.message);
		});
	}

	function drawAll() {
		V.api('').then(function (list) {
			root.innerHTML = '';
			root.appendChild(drawToolbar(list));
			if (!state.payload) {
				root.appendChild(el('p', { text: 'Create a sheet to get started. It starts from the Final-Marker template.' }));
				return;
			}
			var cols = el('div', { class: 'tdwp-fs-admin-cols' });
			cols.appendChild(drawSettings());
			root.appendChild(cols);
			root.appendChild(drawActions());
			root.appendChild(el('h2', { text: 'Template' }));
			root.appendChild(drawEditor());
			root.appendChild(drawImport());
			root.appendChild(el('h2', { text: 'Live result' }));
			previewBox = el('div', { class: 'tdwp-fs-preview' });
			root.appendChild(previewBox);
			drawPreview();
			root.appendChild(drawLinks());
		});
	}

	function loadSheet(id) {
		state.sheetId = id;
		return V.api('/' + id).then(function (payload) {
			state.payload = payload;
			state.template = clone(payload.template);
			state.dirty = false;
			drawAll();
		});
	}

	function init(id) {
		state = { sheetId: null, payload: null, template: null, dirty: false, sel: null, memberPreview: false };
		V.api('').then(function (list) {
			var pick = id || (list[0] && list[0].id);
			if (pick) { loadSheet(pick); } else { drawAll(); }
		});
	}

	window.addEventListener('beforeunload', function (e) {
		if (state.dirty) { e.preventDefault(); e.returnValue = ''; }
	});

	document.addEventListener('DOMContentLoaded', function () {
		root = document.getElementById('tdwp-final-sheet-admin');
		if (root) { init(null); }
	});
}());
