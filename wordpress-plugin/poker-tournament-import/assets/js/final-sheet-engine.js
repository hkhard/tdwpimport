/**
 * Final Chip Sheet engine.
 *
 * A sheet is stored as a TEMPLATE:
 *   header : rows above the player rows (array of arrays of raw cell strings)
 *   row    : ONE player row; repeated once per season player
 *   footer : rows below the player rows
 *
 * Raw cells are numbers/text or Excel formulas ("=..."). Cells in the player
 * row may be bound to live data with tokens: @rank @name @tournaments
 * @points @attending @last_longer.
 *
 * Formulas are written in TEMPLATE coordinates (exactly as the admin sees the
 * template grid). expand() turns the template into a full grid for N players,
 * rewriting A1 references the way Excel does when filling down / inserting
 * rows: relative refs in the player row shift per row, refs into the footer
 * move down by N-1, and ranges that cover the player row grow to cover all
 * player rows. compute() evaluates the grid with HyperFormula.
 *
 * Works in the browser (window.TDWPFinalSheet) and in Node (module.exports).
 */
(function (root, factory) {
	if (typeof module === 'object' && module.exports) {
		module.exports = factory();
	} else {
		root.TDWPFinalSheet = factory();
	}
}(typeof self !== 'undefined' ? self : this, function () {
	'use strict';

	var BINDINGS = ['rank', 'name', 'tournaments', 'points', 'attending', 'last_longer'];

	function colToIndex(col) {
		var n = 0;
		for (var i = 0; i < col.length; i++) {
			n = n * 26 + (col.charCodeAt(i) - 64);
		}
		return n - 1;
	}

	function indexToCol(index) {
		var s = '';
		index += 1;
		while (index > 0) {
			var m = (index - 1) % 26;
			s = String.fromCharCode(65 + m) + s;
			index = Math.floor((index - 1) / 26);
		}
		return s;
	}

	// A1 reference, optionally a range. Excludes function names (followed by "(")
	// and identifiers (letters/digits/_ around it).
	var REF_RE = /(^|[^A-Za-z0-9_.$])(\$?)([A-Za-z]{1,3})(\$?)([0-9]+)(?::(\$?)([A-Za-z]{1,3})(\$?)([0-9]+))?(?![A-Za-z0-9_(])/g;

	/**
	 * Rewrite every A1 reference outside string literals.
	 * mapRow(row0, isAbsolute, isRangeEnd) -> new row0.
	 */
	function rewriteRefs(formula, mapRow) {
		var parts = formula.split('"');
		for (var p = 0; p < parts.length; p += 2) { // even parts are outside quotes
			parts[p] = parts[p].replace(REF_RE, function (m, pre, c1a, c1, r1a, r1, c2a, c2, r2a, r2) {
				var a = parseInt(r1, 10) - 1;
				if (r2 === undefined) {
					return pre + c1a + c1.toUpperCase() + r1a + (mapRow(a, r1a === '$', false) + 1);
				}
				var b = parseInt(r2, 10) - 1;
				var lo = Math.min(a, b);
				var hi = Math.max(a, b);
				var nlo = mapRow(lo, (a <= b ? r1a : r2a) === '$', false);
				var nhi = mapRow(hi, (a <= b ? r2a : r1a) === '$', true);
				return pre + c1a + c1.toUpperCase() + (a <= b ? r1a : r2a) + (nlo + 1) +
					':' + c2a + c2.toUpperCase() + (a <= b ? r2a : r1a) + (nhi + 1);
			});
		}
		return parts.join('"');
	}

	function isFormula(raw) {
		return typeof raw === 'string' && raw.charAt(0) === '=';
	}

	function bindingOf(raw) {
		if (typeof raw !== 'string' || raw.charAt(0) !== '@') {
			return null;
		}
		var key = raw.slice(1).trim().toLowerCase();
		return BINDINGS.indexOf(key) >= 0 ? key : null;
	}

	/** Value of a binding for one player, as a formula literal. */
	function bindingLiteral(player, key) {
		var v = player ? player[key] : null;
		if (key === 'attending' || key === 'last_longer') { return v ? '1' : '0'; }
		if (v === null || v === undefined || v === '') { return key === 'name' ? '""' : '0'; }
		if (typeof v === 'number') { return String(v); }
		return '"' + String(v).replace(/"/g, "'") + '"'; // HyperFormula has no "" escape
	}

	/** Replace @tokens inside a formula (outside string literals). */
	function substituteBindings(formula, player) {
		var parts = formula.split('"');
		for (var p = 0; p < parts.length; p += 2) {
			parts[p] = parts[p].replace(/@([A-Za-z_]+)/g, function (m, key) {
				key = key.toLowerCase();
				return BINDINGS.indexOf(key) >= 0 ? bindingLiteral(player, key) : m;
			});
		}
		return parts.join('"');
	}

	/**
	 * Expand a template into a full grid.
	 *
	 * @param {Object} template {header, row, footer}
	 * @param {Array}  players  [{rank,name,tournaments,points,attending,last_longer}]
	 * @return {Object} {grid, dataStart, dataCount}
	 */
	function expand(template, players) {
		var header = template.header || [];
		var row = template.row || [];
		var footer = template.footer || [];
		var H = header.length;               // template row index of the player row
		var n = Math.max(players.length, 1); // keep one (blank) row when empty
		var shift = n - 1;

		function mapOuter(r, abs, isEnd) {
			if (r < H) { return r; }
			if (r === H) { return isEnd ? H + shift : H; }
			return r + shift;
		}

		function outerCell(raw) {
			return isFormula(raw) ? rewriteRefs(raw, mapOuter) : raw;
		}

		var grid = [];
		var i, c;
		for (i = 0; i < H; i++) {
			grid.push((header[i] || []).map(outerCell));
		}
		for (i = 0; i < n; i++) {
			var player = players[i] || null;
			var out = [];
			for (c = 0; c < row.length; c++) {
				var raw = row[c];
				var bind = bindingOf(raw);
				// "@last_longer*LL_COST" (no leading =) is treated as a formula.
				if (!bind && typeof raw === 'string' && raw.charAt(0) === '@') { raw = '=' + raw; }
				if (bind) {
					if (!player) {
						out.push(bind === 'attending' || bind === 'last_longer' ? 0 : null);
					} else if (bind === 'attending' || bind === 'last_longer') {
						out.push(player[bind] ? 1 : 0);
					} else {
						out.push(player[bind] === undefined ? null : player[bind]);
					}
				} else if (isFormula(raw)) {
					(function (offset) {
						out.push(substituteBindings(rewriteRefs(raw, function (r, abs, isEnd) {
							if (abs) { return mapOuter(r, abs, isEnd); }
							// Relative: Excel fill-down semantics.
							return (r === H ? H : mapOuter(r, abs, isEnd)) + offset;
						}), player));
					}(i));
				} else {
					out.push(raw === undefined ? null : raw);
				}
			}
			grid.push(out);
		}
		for (i = 0; i < footer.length; i++) {
			grid.push((footer[i] || []).map(outerCell));
		}
		return { grid: grid, dataStart: H, dataCount: players.length };
	}

	/**
	 * Convert a full pasted sheet (e.g. from Excel, tab separated) into a
	 * template. Rows firstData..lastData (0-based, inclusive) are the player
	 * rows; the first of them becomes the template row.
	 *
	 * @param {Array}  grid      Full grid of raw strings.
	 * @param {number} firstData 0-based first player row.
	 * @param {number} lastData  0-based last player row.
	 * @param {Object} bindings  {colIndex: bindingName}
	 */
	function fromGrid(grid, firstData, lastData, bindings) {
		var k = lastData - firstData + 1;
		var shrink = k - 1;
		bindings = bindings || {};

		function mapBack(r, abs, isEnd) {
			if (r < firstData) { return r; }
			if (r <= lastData) { return firstData; }
			return r - shrink;
		}

		function back(raw) {
			return isFormula(raw) ? rewriteRefs(raw, mapBack) : raw;
		}

		var tpl = {
			header: grid.slice(0, firstData).map(function (r) { return r.map(back); }),
			row: [],
			footer: grid.slice(lastData + 1).map(function (r) { return r.map(back); })
		};
		var src = grid[firstData] || [];
		var width = src.length;
		Object.keys(bindings).forEach(function (c) {
			width = Math.max(width, parseInt(c, 10) + 1);
		});
		for (var c = 0; c < width; c++) {
			if (bindings[c]) {
				tpl.row.push('@' + bindings[c]);
			} else if (isFormula(src[c])) {
				tpl.row.push(rewriteRefs(src[c], function (r, abs, isEnd) {
					if (abs) { return mapBack(r, abs, isEnd); }
					return r >= firstData && r <= lastData ? firstData : mapBack(r, abs, isEnd);
				}));
			} else {
				tpl.row.push(src[c] === undefined ? '' : src[c]);
			}
		}
		return tpl;
	}

	/** Parse tab separated text (Excel clipboard / Final-Marker.md format). */
	function parseTsv(text) {
		var lines = String(text).replace(/\r\n?/g, '\n').split('\n');
		while (lines.length && lines[lines.length - 1].trim() === '') {
			lines.pop();
		}
		return lines.map(function (line) {
			return line.split('\t').map(function (cell) {
				cell = cell.replace(/<\/?strong>/g, '').replace(/#colspan#/g, '').trim();
				return cell;
			});
		});
	}

	function normalizeCell(v) {
		if (v === null || v === undefined || v === '') { return null; }
		if (typeof v === 'number' || typeof v === 'boolean') { return v; }
		if (typeof v === 'string' && /^-?\d+(\.\d+)?$/.test(v.trim())) { return parseFloat(v); }
		return v;
	}

	/**
	 * Evaluate a grid with HyperFormula.
	 *
	 * @param {Array}  grid  Full grid.
	 * @param {Object} names Named expressions {BASE_CHIPS: 5000, ...}.
	 * @param {Object} HF    HyperFormula class (window.HyperFormula or require()).
	 * @return {Array} 2D array of values (errors as strings like "#DIV/0!").
	 */
	function compute(grid, names, HF) {
		var width = 0;
		grid.forEach(function (r) { width = Math.max(width, r.length); });
		var data = grid.map(function (r) {
			var out = [];
			for (var c = 0; c < width; c++) { out.push(normalizeCell(r[c])); }
			return out;
		});
		var named = Object.keys(names || {}).map(function (k) {
			return { name: k, expression: '=' + Number(names[k] || 0) };
		});
		var hf = HF.buildFromArray(data, { licenseKey: 'gpl-v3', useArrayArithmetic: true }, named);
		var values = hf.getSheetValues(0).map(function (r) {
			return r.map(function (v) {
				if (v && typeof v === 'object' && v.value !== undefined) { return v.value; } // CellError
				return v;
			});
		});
		hf.destroy();
		return values;
	}

	var DEFAULT_TIERS = '1: 50/30/20\n13: 40/27/20/13\n16: 35/25/18/13/9\n21: 30/22/17/13/10/8';

	/**
	 * Parse payout tiers, one per line: "from: p1/p2/p3" (percent per place).
	 */
	function parseTiers(text) {
		var tiers = [];
		String(text || DEFAULT_TIERS).split(/[\n;]+/).forEach(function (line) {
			var m = line.match(/^\s*(\d+)\s*[:=]\s*([\d.,\/\s]+)$/);
			if (!m) { return; }
			var pcts = m[2].split('/').map(function (x) { return parseFloat(x.replace(',', '.')); }).filter(function (x) { return x > 0; });
			if (pcts.length) { tiers.push({ from: parseInt(m[1], 10), pcts: pcts }); }
		});
		return tiers.sort(function (a, b) { return a.from - b.from; });
	}

	/**
	 * Split a pool by the tier matching the number of entrants. Amounts are
	 * rounded to 10; the rounding difference goes to 1st place so the sum is exact.
	 */
	function splitPool(pool, entrants, tiers) {
		pool = Number(pool) || 0;
		if (pool <= 0 || entrants <= 0) { return []; }
		var tier = null;
		(tiers || parseTiers(DEFAULT_TIERS)).forEach(function (t) { if (entrants >= t.from) { tier = t; } });
		if (!tier) { return []; }
		var pcts = tier.pcts.slice(0, Math.max(1, entrants));
		var total = pcts.reduce(function (a, b) { return a + b; }, 0);
		var amounts = pcts.map(function (p) { return Math.round(pool * p / total / 10) * 10; });
		amounts[0] += pool - amounts.reduce(function (a, b) { return a + b; }, 0);
		return amounts;
	}

	return {
		parseTiers: parseTiers,
		splitPool: splitPool,
		DEFAULT_TIERS: DEFAULT_TIERS,
		BINDINGS: BINDINGS,
		colToIndex: colToIndex,
		indexToCol: indexToCol,
		rewriteRefs: rewriteRefs,
		expand: expand,
		fromGrid: fromGrid,
		parseTsv: parseTsv,
		compute: compute
	};
}));
