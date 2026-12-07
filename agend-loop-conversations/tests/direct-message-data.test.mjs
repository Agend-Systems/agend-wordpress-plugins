import assert from 'node:assert/strict';
import test from 'node:test';
import { loadInbox, mergeMessages, sendAttempt } from '../src/dm-data.mjs';

test('loads conversation 51 and includes its unread activity', async () => {
	const firstPage = Array.from({ length: 50 }, (_, n) => ({
		id: String(n + 1),
		last_message_at: '2026-12-07T01:00:00.123456+00:00',
		unread_count: 1,
	}));
	const older = { id: '51', last_message_at: '2026-12-06T01:00:00Z', unread_count: 3 };
	const requests = [];
	const result = await loadInbox(async (cursor) => {
		requests.push(cursor);
		return { member: 'member', conversations: cursor ? [older] : firstPage };
	});

	assert.deepEqual(requests, [undefined, {
		beforeConversationId: '50',
		beforeMessageAt: firstPage.at(-1).last_message_at,
	}]);
	assert.deepEqual(result.conversations, [...firstPage, older]);
	assert.equal(result.conversations.reduce((total, row) => total + row.unread_count, 0), 53);
});

test('discards an in-flight inbox if the member changes between pages', async () => {
	const conversations = Array.from({ length: 50 }, (_, n) => ({
		id: String(n + 1),
		last_message_at: '2026-12-07T01:00:00Z',
	}));
	await assert.rejects(
		loadInbox(async (cursor) => cursor
			? { member: 'different-member', conversations: [] }
			: { member: 'first-member', conversations }),
		{ status: 403 }
	);
});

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
