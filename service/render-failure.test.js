import test from 'node:test';
import assert from 'node:assert/strict';
import { renderFailure } from './lib.js';

test('render diagnostics expose only defined codes', () => {
	assert.equal(renderFailure({ code: 'PAGE_FAILED' }), 'PAGE_FAILED');
	assert.equal(renderFailure(new Error('Timed out fetching a private URL')), 'TIMEOUT');
	assert.equal(renderFailure({ code: 'sensitive text', message: 'query string' }), 'RENDER_FAILED');
});
