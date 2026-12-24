import assert from 'node:assert/strict';
import test from 'node:test';
import { postSession } from '../src/wp-rest.mjs';

const root = { dataset: { nonce: 'aaaaaaaaaa', user: '11' } };
const settle = () => new Promise((resolve) => setImmediate(resolve));

test('a stalled session delays the others for five seconds and never strands a later one', async (t) => {
	t.mock.timers.enable({ apis: ['setTimeout'] });
	const requests = [];
	t.mock.method(globalThis, 'fetch', (url) => new Promise((resolve) => {
		requests.push({ url, finish: () => resolve({ ok: true, status: 200, json: async () => ({ url }) }) });
	}));
	const started = () => requests.map(({ url }) => url);

	const first = postSession(root, 'first');
	const second = postSession(root, 'second');
	await settle();
	assert.deepEqual(started(), ['first']);
	t.mock.timers.tick(5000);
	await settle();
	assert.deepEqual(started(), ['first', 'second']);

	const third = postSession(root, 'third');
	const fourth = postSession(root, 'fourth');
	await settle();
	assert.deepEqual(started(), ['first', 'second', 'third']);
	requests[0].finish();
	await first;
	await settle();
	assert.deepEqual(started(), ['first', 'second', 'third'], 'A late first session does not release the third one.');
	requests[2].finish();
	await third;
	await settle();
	assert.deepEqual(started(), ['first', 'second', 'third', 'fourth']);
	requests[1].finish();
	requests[3].finish();
	assert.deepEqual((await Promise.all([second, fourth])).map(({ url }) => url), ['second', 'fourth']);
});
