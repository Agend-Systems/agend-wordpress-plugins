import assert from 'node:assert/strict';
import test from 'node:test';

import {
	attentionMessageUrl,
	clearMentionDraft,
	encodeMentions,
	mentionQuery,
	nativeMentionIds,
	placeMention,
	syncMentionDraft,
} from '../src/attention-data.mjs';
import { formatMessage } from '../src/message-content.mjs';

const alex = { id: 'b0000000-0000-4000-8000-000000000001', display_name: 'Alex Cook' };
const otherAlex = { id: 'b0000000-0000-4000-8000-000000000002', display_name: 'Alex Cook' };
const token = (user) => '@[' + user.id + ']';

test('finds a multiword mention at the caret without matching an email address', () => {
	assert.deepEqual(mentionQuery('Hi @Alex C to review', 10), { start: 3, end: 10, text: 'Alex C' });
	assert.equal(mentionQuery('name@example.test', 17), null);
});

test('two people with the same display name retain different selected identities', () => {
	const root = {};
	const first = placeMention(root, 'thread', '@', { start: 0, end: 1 }, alex);
	assert.equal(first.value, '@Alex Cook ');
	const next = first.value + '@Al';
	syncMentionDraft(root, 'thread', next);
	const second = placeMention(root, 'thread', next, { start: first.value.length, end: next.length }, otherAlex);
	assert.equal(encodeMentions(root, second.value, 'thread'), token(alex) + ' ' + token(otherAlex) + ' ');
});

test('inserting the same text by hand leaves only the selected range actionable', () => {
	const root = {};
	const first = placeMention(root, 'channel', '@', { start: 0, end: 1 }, alex);
	const text = first.value + first.value;
	syncMentionDraft(root, 'channel', text, { start: 0, end: 0 });
	assert.equal(encodeMentions(root, text), '@Alex Cook ' + token(alex) + ' ');
	syncMentionDraft(root, 'channel', text, { start: 11, end: 21 });
	assert.equal(encodeMentions(root, text), text);
	assert.equal(encodeMentions(root, token(alex)), '@ [' + alex.id + ']');
});

test('ranges survive ordinary typing, maintain thread isolation, and clear after a send', () => {
	const root = {};
	const first = placeMention(root, 'thread', '@', { start: 0, end: 1 }, alex);
	const greeting = 'Hi ' + first.value;
	syncMentionDraft(root, 'thread', greeting, { start: 0, end: 0 });
	const prefixed = greeting + 'please review';
	syncMentionDraft(root, 'thread', prefixed, { start: greeting.length, end: greeting.length });
	assert.equal(encodeMentions(root, prefixed, 'thread'), 'Hi ' + token(alex) + ' please review');
	assert.equal(encodeMentions(root, prefixed, 'other'), prefixed);
	clearMentionDraft(root, 'thread', 'an older value');
	assert.equal(encodeMentions(root, prefixed, 'thread'), 'Hi ' + token(alex) + ' please review');
	clearMentionDraft(root, 'thread', prefixed);
	assert.equal(encodeMentions(root, prefixed, 'thread'), prefixed);
});

test('a native token renders as an identity marker nested inside formatted content', () => {
	const text = 'Please ask **' + token(alex) + '**.';
	assert.deepEqual(nativeMentionIds(text + token(alex)), [alex.id]);
	assert.deepEqual(formatMessage(text), [
		'Please ask ',
		{ type: 'strong', children: [{ type: 'mention', id: alex.id }] },
		'.',
	]);
});

test('links retain the local placement URL and include the exact message under its root', () => {
	const result = new URL(attentionMessageUrl('https://example.test/education/?preset=1', {
		channel_id: 'channel', thread_id: 'root', message_id: 'reply',
	}));
	assert.deepEqual(Object.fromEntries(result.searchParams), {
		preset: '1', loop_channel: 'channel', loop_thread: 'root', loop_message: 'reply',
	});
	assert.equal(attentionMessageUrl('javascript:alert(1)', {}), null);
});
