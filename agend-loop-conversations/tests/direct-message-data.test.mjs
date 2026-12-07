import assert from 'node:assert/strict';
import test from 'node:test';
import { mergeMessages, sendAttempt } from '../src/dm-data.mjs';

test('a reconnect inserts a received message once and retains ordered history', () => {
	const oldest = { id: 'z', created_at: '2026-12-07T01:00:00.123455+00:00' };
	const saved = { id: 'a', created_at: '2026-12-07T01:00:00.123456+00:00' };
	const latest = { id: 'b', created_at: '2026-12-07T01:00:01+00:00' };
	assert.deepEqual(mergeMessages([oldest, saved], [saved, latest]), [oldest, saved, latest]);
});

test('the same failed send retains its request ID, while editing or sending anew makes a distinct request', () => {
	let next = 0;
	const generate = () => ++next;
	const initial = sendAttempt(null, 'Draft', generate);
	assert.deepEqual(sendAttempt(initial, 'Draft', generate), { content: 'Draft', requestId: 1 });
	assert.deepEqual(sendAttempt(initial, 'New draft', generate), { content: 'New draft', requestId: 2 });
	assert.deepEqual(sendAttempt(null, 'Draft', generate), { content: 'Draft', requestId: 3 });
});
