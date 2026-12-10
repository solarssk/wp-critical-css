import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import postcss from 'postcss';
import { buildSharedCssPlan } from './shared-css.js';

function sharedRules(count = 700) {
	return Array.from({ length: count }, (_, i) =>
		'.shared-' + i + '{color:#' + ((i * 91927) % 0x1000000).toString(16).padStart(6, '0') +
		';padding:' + i + 'px;--value:"example-' + i + '-é-😀"}').join('');
}

function reconstruct(plan, mobile, desktop) {
	assert.ok(plan);
	assert.equal(plan.version, 1);
	assert.equal(plan.mobile_sha256, createHash('sha256').update(mobile).digest('hex'));
	assert.equal(plan.desktop_sha256, createHash('sha256').update(desktop).digest('hex'));
	const buffers = [Buffer.from(mobile), Buffer.from(desktop)];
	const positions = [0, 0];
	const chunks = [[], []];
	for (const [mask, length] of plan.runs) {
		assert.ok([1, 2, 3].includes(mask));
		assert.ok(Number.isInteger(length) && length > 0);
		const consumed = [];
		for (let i = 0; i < 2; i++) {
			if (!(mask & (i + 1))) continue;
			const chunk = buffers[i].subarray(positions[i], positions[i] + length);
			assert.equal(chunk.length, length);
			positions[i] += length;
			chunks[i].push(chunk);
			consumed.push(chunk);
		}
		if (mask === 3) assert.deepEqual(consumed[0], consumed[1]);
	}
	assert.equal(Buffer.concat(chunks[0]).toString(), mobile);
	assert.equal(Buffer.concat(chunks[1]).toString(), desktop);
	assert.deepEqual(positions, buffers.map((b) => b.length));
	return plan;
}

test('reconstructs both original byte streams, including multibyte content and conflicting rule order', () => {
	const shared = sharedRules();
	const mobile = '.x{color:red}' + shared + '.x{color:blue}';
	const desktop = '.x{color:blue}' + shared + '.x{color:red}';
	const plan = reconstruct(buildSharedCssPlan(mobile, desktop), mobile, desktop);
	assert.ok(plan.runs.some(([mask]) => mask === 3));
});

test('repeated rules, escaped selectors, comments, custom properties and nested conditional rules', () => {
	const shared = sharedRules();
	const block = ' /* shared */ @media (orientation:landscape){@supports(display:grid){.x\\:y{--s:"a}b";display:grid}}}';
	const m = '.repeat{color:red}' + shared + block + '.repeat{color:red}  ';
	const d = block + '.repeat{color:red}' + shared + '.repeat{color:red}\n';
	reconstruct(buildSharedCssPlan(m, d), m, d);
});

test('keeps global font and animation definitions private', () => {
	const common = sharedRules();
	const global = '@font-face{font-family:a;src:url(a.woff2)}@keyframes a{from{opacity:0}to{opacity:1}}';
	const m = global + common;
	const d = global + common;
	const plan = reconstruct(buildSharedCssPlan(m, d), m, d);
	assert.deepEqual(plan.runs.slice(0, 2), [[1, Buffer.byteLength(global)], [2, Buffer.byteLength(global)]]);
});

test('nested font-face group stays private', () => {
	const global = '@media (orientation:portrait){@font-face{font-family:a;src:url(a.woff2)}}';
	const css = global + sharedRules();
	const plan = reconstruct(buildSharedCssPlan(css, css), css, css);
	assert.deepEqual(plan.runs.slice(0, 2), [[1, Buffer.byteLength(global)], [2, Buffer.byteLength(global)]]);
});

test('fails closed on unsupported at-rules or malformed CSS', () => {
	const common = sharedRules();
	for (const invalid of ['@layer a{.x{color:red}}', '@import "x.css";', '@namespace svg url(x);',
		'@property --a{syntax:"<color>";inherits:false;initial-value:red}', '@unknown x;',
		'@media (width:1px){@layer x{.x{a:b}}}', '.broken{', '@charset "utf-8";']) {
		assert.equal(buildSharedCssPlan(common + invalid, common), null, invalid);
	}
});

test('absent viewport, no common rules, tiny benefit, oversized and excessive work fall back', () => {
	const common = sharedRules();
	assert.equal(buildSharedCssPlan('', common), null);
	assert.equal(buildSharedCssPlan(common, undefined), null);
	assert.equal(buildSharedCssPlan('.x{color:red}', '.x{color:blue}'), null);
	assert.equal(buildSharedCssPlan('.x{color:red}', '.x{color:red}'), null);
	assert.equal(buildSharedCssPlan(common.repeat(200), common), null);
	const large = sharedRules(1500);
	assert.equal(buildSharedCssPlan(large, large), null);
});

test('very deep nesting is rejected before serializing', () => {
	const nested = '@media (width:1px){'.repeat(40) + sharedRules() + '}'.repeat(40);
	assert.equal(buildSharedCssPlan(nested, nested), null);
});

test('rejects unexpected parser nodes instead of guessing at their semantics', (t) => {
	const css = sharedRules();
	const parse = postcss.parse;
	t.mock.method(postcss, 'parse', (...args) => {
		const root = parse(...args);
		// Fault injection: a parser regression or future unsupported AST node.
		root.nodes[0].type = 'unknown';
		return root;
	});
	assert.equal(buildSharedCssPlan(css, css), null);
});

test('rejects inconsistent parser source offsets before extracting rule bytes', (t) => {
	const css = sharedRules();
	const parse = postcss.parse;
	t.mock.method(postcss, 'parse', (...args) => {
		const root = parse(...args);
		// A missing or corrupt boundary must never produce a partial rule.
		root.nodes[0].source.end.offset = css.length + 1;
		return root;
	});
	assert.equal(buildSharedCssPlan(css, css), null);
});

test('rejects top-level declarations and preserves harmless rule separators', () => {
	const css = sharedRules();
	assert.equal(buildSharedCssPlan('color:red;' + css, css), null);
	const mobile = 'a{};' + css;
	reconstruct(buildSharedCssPlan(mobile, css), mobile, css);
});

test('rejects more than the maximum number of alternating runs', () => {
	// 685 distinct anchors require 2,055 runs, but only 1,879,641
	// alignment cells; the run limit, not the table limit, must reject.
	const anchors = Array.from({ length: 685 }, (_, i) => '.shared' + i + '{color:red}');
	const mobile = anchors.map((rule, i) => '.m' + i + '{color:blue}' + rule).join('');
	const desktop = anchors.map((rule, i) => '.d' + i + '{color:green}' + rule).join('');
	assert.equal(buildSharedCssPlan(mobile, desktop), null);
});
