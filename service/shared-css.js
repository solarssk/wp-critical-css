import postcss from 'postcss';
import { createHash } from 'node:crypto';
import { gzipSync } from 'node:zlib';

// Deliberately bounded: a single page must not turn deduplication into
// another expensive rendering job. A rejected optimization is not a failed render.
const MAX_BYTES = 524288;
const MAX_NODES = 12000;
const MAX_DEPTH = 32;
const MAX_CELLS = 2000000;
const MAX_RUNS = 2048;

const sha256 = (css) => createHash('sha256').update(css).digest('hex');
const bytes = (css) => Buffer.byteLength(css, 'utf8');

// Global names and cascade layers must not be coalesced. Font faces and
// keyframes are retained, in order, in their original viewport media group.
// Unknown at-rules (including layer, namespace, import and property) make
// the entire pair ineligible, even if they occur inside an otherwise safe group.
function classify(node, depth, budget) {
	if (++budget.nodes > MAX_NODES || depth > MAX_DEPTH) {
		throw new Error('CSS optimization limit');
	}
	if (node.type === 'decl' || node.type === 'comment') return true;
	if (node.type !== 'rule' && node.type !== 'atrule') {
		throw new Error('Unsupported CSS node');
	}
	let shared = true;
	if (node.type === 'atrule') {
		const name = node.name.toLowerCase();
		if (!['media', 'supports', 'font-face', 'keyframes', '-webkit-keyframes'].includes(name) || !Array.isArray(node.nodes)) {
			throw new Error('Unsupported CSS at-rule');
		}
		shared = name === 'media' || name === 'supports';
	}
	for (const child of node.nodes ?? []) {
		if (!classify(child, depth + 1, budget)) shared = false;
	}
	return shared;
}

function tokenize(css, ids, budget) {
	const root = postcss.parse(css, { from: undefined });
	const tokens = [];
	let offset = 0;
	for (const node of root.nodes) {
		if (node.type === 'decl') throw new Error('Top-level declaration');
		const shared = classify(node, 0, budget);
		const end = node.source?.end?.offset;
		const start = node.source?.start?.offset;
		if (!Number.isInteger(start) || !Number.isInteger(end) || start < offset || end <= start || end > css.length ||
			!/^\s*$/.test(css.slice(offset, start))) {
			throw new Error('Unrecognized CSS boundary');
		}
		const value = css.slice(offset, end);
		// Comments on their own do not justify opening a new media group.
		let id = 0;
		if (shared && node.type !== 'comment') {
			if (!ids.has(value)) ids.set(value, ids.size + 1);
			id = ids.get(value);
		}
		tokens.push({ id, value, length: bytes(value) });
		offset = end;
	}
	const tail = css.slice(offset);
	if (!/^\s*$/.test(tail) || root.toString() !== css) throw new Error('CSS did not round-trip');
	if (tail) tokens.push({ id: 0, value: tail, length: bytes(tail) });
	return tokens;
}

function alignmentTable(mobile, desktop, columns, cells) {
	// IDs avoid repeatedly comparing potentially long CSS strings in the DP.
	const lcs = new Uint16Array(cells);
	for (let i = mobile.length - 1; i >= 0; i--) {
		for (let j = desktop.length - 1; j >= 0; j--) {
			const k = i * columns + j;
			lcs[k] = mobile[i].id !== 0 && mobile[i].id === desktop[j].id
				? 1 + lcs[k + columns + 1]
				: Math.max(lcs[k + columns], lcs[k + 1]);
		}
	}
	return lcs;
}

function align(mobile, desktop) {
	const columns = desktop.length + 1;
	const cells = (mobile.length + 1) * columns;
	if (cells > MAX_CELLS) return null;
	const lcs = alignmentTable(mobile, desktop, columns, cells);
	const runs = [];
	const pieces = [];
	function append(mask, token) {
		const last = runs.at(-1);
		if (last?.[0] === mask) {
			last[1] += token.length;
			pieces.at(-1).push(token.value);
		} else {
			runs.push([mask, token.length]);
			pieces.push([token.value]);
		}
	}
	let i = 0;
	let j = 0;
	while (i < mobile.length || j < desktop.length) {
		if (i < mobile.length && j < desktop.length && mobile[i].id !== 0 && mobile[i].id === desktop[j].id) {
			append(3, mobile[i]);
			i++;
			j++;
		} else if (i < mobile.length && (j === desktop.length || lcs[(i + 1) * columns + j] >= lcs[i * columns + j + 1])) {
			append(1, mobile[i++]);
		} else {
			append(2, desktop[j++]);
		}
		if (runs.length > MAX_RUNS) return null;
	}
	return { runs, pieces: pieces.map((parts) => parts.join('')) };
}

// Match the injector's exact inclusive integer bounds, including the
// fractional-width gap and print. Never emit shared CSS unconditionally.
function wrap(mask, css, breakpoint) {
	const mobile = '(max-width:' + breakpoint + 'px)';
	const desktop = '(min-width:' + (breakpoint + 1) + 'px)';
	let condition = mask === 1 ? mobile : desktop;
	if (mask === 3) condition = mobile + ',' + desktop;
	return '@media ' + condition + '{' + css + '}';
}

/**
 * Return a versioned, byte-length-only plan or null. The receiver/injector
 * retains both source streams; no arbitrary new CSS is accepted from a plan.
 * Masks 1, 2, 3 consume bytes from mobile, desktop, or both respectively.
 * A shared run consumes identical bytes in both streams.
 */
export function buildSharedCssPlan(mobile, desktop) {
	if (typeof mobile !== 'string' || typeof desktop !== 'string' || !mobile || !desktop ||
		bytes(mobile) > MAX_BYTES || bytes(desktop) > MAX_BYTES) return null;
	try {
		const ids = new Map();
		const budget = { nodes: 0 };
		const m = tokenize(mobile, ids, budget);
		const d = tokenize(desktop, ids, budget);
		const aligned = align(m, d);
		if (!aligned?.runs.some(([mask]) => mask === 3)) return null;
		const original = wrap(1, mobile, 782) + wrap(2, desktop, 782);
		const combined = aligned.runs.map(([mask], i) => wrap(mask, aligned.pieces[i], 782)).join('');
		if (bytes(combined) >= bytes(original)) return null;
		const before = gzipSync(original).length;
		const after = gzipSync(combined).length;
		if (before - after < 128 || after > before * 0.95) return null;
		return {
			version: 1,
			mobile_sha256: sha256(mobile),
			desktop_sha256: sha256(desktop),
			runs: aligned.runs,
		};
	} catch {
		// Invalid or unsupported input keeps the two original CSS streams.
		return null;
	}
}
