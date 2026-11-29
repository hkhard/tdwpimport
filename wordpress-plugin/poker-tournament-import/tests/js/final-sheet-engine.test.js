/* Run: node --test tests/js/ */
'use strict';
const test = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const path = require('path');
const HF = require('../../assets/vendor/hyperformula/hyperformula.full.min.js').HyperFormula;
const E = require('../../assets/js/final-sheet-engine.js');

const tsv = fs.readFileSync(path.join(__dirname, '../fixtures/final-marker.tsv'), 'utf8');

test('rewriteRefs leaves functions and strings alone', () => {
	const out = E.rewriteRefs('=ROUND(D3/$D$29,-2)&"A3"+LOG10(F3:F27)', (r) => r + 1);
	assert.strictEqual(out, '=ROUND(D4/$D$30,-2)&"A3"+LOG10(F4:F28)');
});

test('template expansion reproduces the original Final-Marker sheet', () => {
	const grid = E.parseTsv(tsv);
	// Rows 3..27 (1-based) are player rows in the sheet.
	const first = 2, last = 26;
	const bindings = { 0: 'rank', 1: 'name', 2: 'tournaments', 3: 'points', 5: 'attending', 8: 'last_longer' };
	const tpl = E.fromGrid(grid, first, last, bindings);
	assert.strictEqual(tpl.header.length, 2);
	// Footer refs are rebased to template coordinates (footer starts at row 4).
	assert.strictEqual(tpl.row[4], '=(ROUND(((D3/$D$5)*($E$8*$F$4)),-2)+ROUND((C3/$E$9)*$E$8,-2))*F3');
	const players = [];
	for (let r = first; r <= last; r++) {
		const g = grid[r];
		players.push({
			rank: g[0] === '' ? null : +g[0], name: g[1] || null,
			tournaments: g[2] === '' ? null : +g[2], points: g[3] === '' ? null : +g[3],
			attending: +g[5] || 0, last_longer: +g[8] || 0,
		});
	}
	const expanded = E.expand(tpl, players).grid;
	// Bound cells become typed values; compare computed results.
	const a = E.compute(grid, {}, HF);
	const b = E.compute(expanded, {}, HF);
	assert.strictEqual(b.length, a.length);
	for (let r = 0; r < a.length; r++) {
		for (let c = 0; c < a[r].length; c++) {
			const av = a[r][c] === '' ? null : a[r][c];
			const bv = b[r][c] === '' ? null : b[r][c];
			// The original sheet left E blank in its two spare rows; the template fills it (0).
			if (av === null && r >= first && r <= last && !grid[r][1]) { continue; }
			assert.deepStrictEqual(bv, av, `cell ${E.indexToCol(c)}${r + 1}`);
		}
	}
	// Sanity: Fredrik's adjusted chips are a number.
	assert.strictEqual(typeof b[2][4], 'number');
});

test('expansion grows ranges and shifts footer refs for more players', () => {
	const tpl = { header: [['Name', 'Pts']], row: ['@name', '@points', '=B2/$B$3'], footer: [['Total', '=SUM(B2:B2)']] };
	const g = E.expand(tpl, [{ name: 'a', points: 1 }, { name: 'b', points: 3 }]).grid;
	assert.strictEqual(g[1][2], '=B2/$B$4');
	assert.strictEqual(g[2][2], '=B3/$B$4');
	assert.strictEqual(g[3][1], '=SUM(B2:B3)');
	const v = E.compute(g, {}, HF);
	assert.strictEqual(v[3][1], 4);
	assert.strictEqual(v[2][2], 0.75);
});

test('named expressions such as BASE_CHIPS are available', () => {
	const v = E.compute([['=BASE_CHIPS*2']], { BASE_CHIPS: 5000 }, HF);
	assert.strictEqual(v[0][0], 10000);
});

test('@tokens work inside formulas, with or without a leading =', () => {
	const tpl = { header: [], row: ['@name', '@last_longer*LL_COST', '=@points/2+IF(@attending,1,0)', '=@name&"!"'], footer: [['=SUM(B1:B1)']] };
	const g = E.expand(tpl, [{ name: 'A"x', points: 10, attending: 1, last_longer: 1 }, { name: 'B', points: 4, attending: 0, last_longer: 0 }]).grid;
	const v = E.compute(g, { LL_COST: 200 }, HF);
	assert.deepStrictEqual(v[0].slice(1), [200, 6, 'A\'x!']);
	assert.deepStrictEqual(v[1].slice(1), [0, 2, 'B!']);
	assert.strictEqual(v[2][0], 200);
});

test('prize pool split follows the entrant tiers and sums exactly', () => {
	const tiers = E.parseTiers(E.DEFAULT_TIERS);
	assert.deepStrictEqual(E.splitPool(10000, 12, tiers), [5000, 3000, 2000]);
	assert.deepStrictEqual(E.splitPool(10000, 13, tiers), [4000, 2700, 2000, 1300]);
	assert.deepStrictEqual(E.splitPool(10000, 16, tiers).length, 5);
	assert.deepStrictEqual(E.splitPool(10000, 25, tiers).length, 6);
	const odd = E.splitPool(3330, 14, tiers);
	assert.strictEqual(odd.reduce((a, b) => a + b, 0), 3330);
	assert.deepStrictEqual(E.splitPool(1000, 2, tiers), [620, 380], 'fewer entrants than places: renormalized');
	assert.deepStrictEqual(E.splitPool(0, 10, tiers), []);
	assert.deepStrictEqual(E.parseTiers('13: 40/27/20/13\njunk\n1: 50/30/20').map(t => t.from), [1, 13]);
});
