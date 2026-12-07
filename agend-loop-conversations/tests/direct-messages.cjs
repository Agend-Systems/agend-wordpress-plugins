const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { createServer } = require('node:http');
const { join } = require('node:path');
const { chromium } = require('playwright');

const member = '9a024f69-dd20-4240-8936-c3662d067a62';
const recipient = 'fe9d90db-7ead-4028-b3be-7198e27e36a9';
const channel = '60bfab5b-bf56-438f-9eb0-d00761557b2f';
const source = 'e9565832-c282-4b84-a850-9a2b3f52801c';
const otherSource = '5dce21eb-2f25-42d7-8d29-0ab13782a611';
const conversation = '08563a7a-0a0b-412a-ae48-85a240f48639';
const replyId = '47a05d63-5edd-4ba1-a69f-d0be9202825a';
const firstId = 'bf94cbde-f1e0-4724-a4c8-2a21b2afb016';
const sent = {
	id: firstId, sender_id: member, content: 'Private **hello**', conversation_id: conversation,
	created_at: '2026-12-07T01:00:00+00:00',
};
const reply = {
	id: replyId, sender_id: recipient, content: 'Reply from Loop', conversation_id: conversation,
	created_at: '2026-12-07T01:02:00+00:00',
};
const reactScripts = ['react', 'react-dom'].map((name) => {
	const base = process.env.WP_TEST_REACT_ROOT || join(__dirname, '../../node_modules');
	return readFileSync(join(base, name, 'umd', `${name}.production.min.js`));
});
const css = readFileSync(join(__dirname, '../conversation.css'));
const script = readFileSync(join(__dirname, '../conversation.js'));
const attempts = [];
const reads = [];
let messages = [];
let unread = false;
let allowed = true;
let pagedInbox = [];
let denyNextInboxPage = false;
let committeeRows = [
	{ id: source, author_id: recipient, author: { display_name: 'Alex River' }, reactions: [{ id: firstId, emoji: '👍', user_id: recipient }], content: 'Hello committee', created_at: sent.created_at },
	{ id: otherSource, author_id: channel, author: { display_name: 'Taylor Rowe' }, reactions: [], content: 'Other committee post', created_at: reply.created_at },
];
let origin;

function send(response, value, code = 200) {
	response.writeHead(code, { 'Content-Type': 'application/json' }).end(JSON.stringify(value));
}

const server = createServer(async (request, response) => {
	const url = new URL(request.url, origin);
	const path = url.pathname;
	const sessions = { url: origin, key: 'sb_publishable_fixture', token: 'fixture_token', expires_in: 300, member, account: channel, name: 'Committee' };
	if (path === '/react.js') return response.writeHead(200, { 'Content-Type': 'text/javascript' }).end(reactScripts[0]);
	if (path === '/react-dom.js') return response.writeHead(200, { 'Content-Type': 'text/javascript' }).end(reactScripts[1]);
	if (path === '/conversation.js') return response.writeHead(200, { 'Content-Type': 'text/javascript' }).end(script);
	if (path === '/conversation.css') return response.writeHead(200, { 'Content-Type': 'text/css' }).end(css);
	if (path === '/rest/v1/channel_memberships') return send(response, [{ channel_id: channel, last_read_at: '2026-12-07T10:00:00Z', role: 'member' }]);
	if (path === '/rest/v1/channels') return send(response, [{ name: 'Test Committee', is_locked: false, is_archived: false }]);
	if (path === '/rest/v1/messages') {
		const select = url.searchParams.get('select');
		if (!select.includes('reactions:')) return send(response, []);
		return send(response, committeeRows);
	}
	if (path.startsWith('/committee/') || path.startsWith('/dms/')) {
		let raw = '';
		for await (const part of request) raw += part;
		const body = raw ? JSON.parse(raw) : {};
		if (path === '/committee/session' || path === '/dms/session') return send(response, sessions);
		if (path === '/committee/profile') return send(response, { badges: [], canMessage: body.message === source });
		if (!allowed) return send(response, { code: 'private_conversation_unavailable' }, 403);
		if (path === '/dms/inbox' && pagedInbox.length) {
			if (body.beforeConversationId && denyNextInboxPage) {
				return send(response, { code: 'private_conversation_unavailable' }, 403);
			}
			const after = body.beforeConversationId
				? pagedInbox.findIndex((row) => row.id === body.beforeConversationId && row.last_message_at === body.beforeMessageAt) + 1
				: 0;
			return send(response, { member, conversations: pagedInbox.slice(after, after + 50) });
		}
		if (path === '/dms/inbox') return send(response, { member, conversations: messages.length ? [
			{ id: conversation, display_name: 'Alex River', last_message: messages.at(-1).content, unread_count: unread ? 1 : 0 },
		] : [] });
		if (path === '/dms/start') {
			attempts.push(body);
			messages = [sent];
			if (attempts.length === 1) return send(response, { code: 'timed_out_after_commit' }, 503);
			return send(response, { conversation_id: conversation, message: sent });
		}
		if (path === '/dms/transcript') {
			const before = body.before ? messages.findIndex((item) => item.id === body.before) : messages.length;
			return send(response, messages.slice(Math.max(0, before - 50), before).map((item) => ({ ...item, first_unread: unread && item.id === replyId })));
		}
		if (path === '/dms/read') {
			reads.push(body);
			unread = false;
			return send(response, { id: body.message });
		}
	}
	if (path !== '/') return response.writeHead(404).end();
	const inInbox = url.searchParams.has('loop_inbox');
	const committee = `<div class="agend-conversation" data-channel="${channel}" data-permalink="${origin}/" data-session-url="${origin}/committee/session" data-profile-url="${origin}/committee/profile" data-nonce="fixture"></div>`;
	response.writeHead(200, { 'Content-Type': 'text/html' }).end(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
		<link rel="stylesheet" href="/conversation.css"><script src="/react.js"></script><script src="/react-dom.js"></script>
		<main ${inInbox ? 'class="agend-loop-dm-page"' : ''}>
		<div class="agend-loop-dm" data-loop-dm="${inInbox ? 'inbox' : 'link'}" data-endpoint="${origin}/dms/" data-inbox-url="${origin}/?loop_inbox=1" data-nonce="fixture"></div>
		${inInbox ? '' : committee}</main><script>window.wp = { element: {...React, ...ReactDOM} };</script><script src="/conversation.js"></script>`);
});

(async () => {
	await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
	origin = `http://127.0.0.1:${server.address().port}`;
	const browser = await chromium.launch();
	try {
		const page = await browser.newPage({ viewport: { width: 390, height: 650 } });
		page.on('pageerror', (error) => console.error(error));
		const joins = new Map();
		await page.routeWebSocket('**/realtime/v1/websocket?**', (socket) => {
			socket.onMessage((message) => {
				const [joinRef, ref, topic, event, payload] = JSON.parse(message);
				if (event !== 'phx_join' && event !== 'heartbeat' && event !== 'phx_leave') return;
				const filters = (payload.config?.postgres_changes ?? []).map((filter, index) => ({ ...filter, id: index + 1 }));
				if (event === 'phx_join') joins.set(topic, { socket, joinRef, filters });
				socket.send(JSON.stringify([joinRef, ref, topic, 'phx_reply', { status: 'ok', response: { postgres_changes: filters } }]));
			});
		});
		await page.goto(origin);
		const committee = page.getByRole('region', { name: 'Committee conversation' });
		const discussion = committee.getByRole('textbox', { name: 'Write a message' });
		await discussion.fill('Keep my committee draft');
		await committee.getByText('Live', { exact: true }).waitFor();
		const committeeTopic = `realtime:wp-conversation:${channel}`;
		const expected = {
			messages: `channel_id=eq.${channel}`,
			channels: `id=eq.${channel}`,
			message_reactions: undefined,
			channel_memberships: `user_id=eq.${member}`,
		};
		assert.deepEqual(joins.get(committeeTopic).filters.map(({ id, ...filter }) => filter),
			Object.entries(expected).flatMap(([table, filter]) => ['INSERT', 'UPDATE'].map((event) => ({
				schema: 'public', table, event, ...(filter ? { filter } : {}),
			})))
		);
		await page.getByRole('button', { name: 'View profile for Taylor Rowe' }).press('Enter');
		await page.getByRole('dialog', { name: 'Taylor Rowe' }).waitFor();
		assert.equal(await page.getByRole('button', { name: 'Message', exact: true }).count(), 0);
		await page.getByRole('button', { name: 'Close profile' }).press('Escape');
		const author = page.getByRole('button', { name: 'View profile for Alex River' });
		await author.press('Enter');
		await page.getByRole('button', { name: 'Message', exact: true }).press('Enter');
		const dialog = page.getByRole('dialog', { name: 'Private message to Alex River' });
		const draft = dialog.getByRole('textbox', { name: 'Write a private message' });
		assert.ok(await draft.evaluate((input) => input === document.activeElement));
		await draft.fill(sent.content);
		await dialog.getByRole('button', { name: 'Send message' }).click();
		await dialog.getByRole('alert').waitFor();
		assert.equal(await draft.inputValue(), sent.content);
		await dialog.getByRole('button', { name: 'Send message' }).click();
		await dialog.getByText('Private hello', { exact: true }).waitFor();
		assert.equal(await dialog.locator('article').count(), 1);
		assert.equal(attempts[0].message, source);
		assert.equal(attempts[0].requestId, attempts[1].requestId);
		assert.equal(await dialog.locator('article strong', { hasText: 'hello' }).count(), 1);
		assert.equal(await discussion.inputValue(), 'Keep my committee draft');
		await dialog.getByRole('button', { name: 'Close private messages' }).press('Escape');
		await dialog.waitFor({ state: 'detached' });
		await author.and(page.locator(':focus')).waitFor();
		const reaction = committee.getByRole('button', { name: '👍 reaction' });
		await reaction.waitFor();
		const invalidationTopic = `realtime:wp-conversation-invalidations:${channel}`;
		const invalidations = joins.get(invalidationTopic);
		assert.deepEqual(invalidations.filters.map(({ id, ...filter }) => filter), ['INSERT', 'UPDATE'].map((event) => ({
			schema: 'public', table: 'loop_committee_invalidations', event, filter: `channel_id=eq.${channel}`,
		})));
		const sendInvalidation = (type) => {
			invalidations.socket.send(JSON.stringify([invalidations.joinRef, null, invalidationTopic, 'postgres_changes', {
				ids: [invalidations.filters.find(({ event }) => event === type).id],
				data: { type, schema: 'public', table: 'loop_committee_invalidations', columns: [], record: { channel_id: channel } },
			}]));
		};
		committeeRows[0] = { ...committeeRows[0], reactions: [] };
		sendInvalidation('INSERT');
		await reaction.waitFor({ state: 'detached' });
		committeeRows.pop();
		sendInvalidation('UPDATE');
		await committee.getByText('Other committee post').waitFor({ state: 'detached' });
		assert.equal(await discussion.inputValue(), 'Keep my committee draft');

		// The fixture API returns newest first, as PostgREST does for this query.
		const addCommitteePost = (index) => {
			committeeRows.unshift({
				...committeeRows[0], id: crypto.randomUUID(), content: 'Committee update ' + index,
			});
		};
		for (let index = 1; index <= 12; index++) addCommitteePost(index);
		sendInvalidation('UPDATE');
		await committee.getByText('Committee update 12', { exact: true }).waitFor();
		await committee.getByText('Committee update 4', { exact: true })
			.evaluate((row) => row.scrollIntoView({ block: 'center' }));
		const readingAt = await page.evaluate(() => window.scrollY);
		assert.ok(readingAt > 0, 'Reading a long discussion scrolls the WordPress page.');
		addCommitteePost(13);
		sendInvalidation('UPDATE');
		const jump = committee.getByRole('button', { name: 'New messages ↓' });
		await jump.waitFor();
		assert.equal(await page.evaluate(() => window.scrollY), readingAt);
		await jump.click();
		await jump.waitFor({ state: 'detached' });
		const newest = committee.locator('article').last();
		assert.ok(await newest.evaluate((row) => row.getBoundingClientRect().bottom <= innerHeight + 1));
		assert.equal(await committee.locator('.messages').evaluate((list) => list.scrollTop), 0);
		addCommitteePost(14);
		sendInvalidation('UPDATE');
		await committee.getByText('Committee update 14', { exact: true }).waitFor();
		assert.ok(await newest.evaluate((row) => row.getBoundingClientRect().bottom <= innerHeight + 1));

		messages.push(reply);
		unread = true;
		await page.getByRole('link', { name: /^Private messages/ }).click();
		const thread = page.getByRole('link', { name: /Alex River/ });
		await thread.waitFor();
		assert.equal(reads.length, 0, 'Listing a preview does not mark it read');
		await thread.press('Enter');
		await page.getByText(reply.content, { exact: true }).waitFor();
		await page.waitForFunction(() => !document.querySelector('.loop-dm-new'));
		assert.deepEqual(reads, [{ conversation, message: replyId }]);
		assert.ok(page.url().includes(`loop_dm=${conversation}`));
		await page.getByRole('textbox', { name: 'Write a private message' }).fill('Keep my reply');
		await page.evaluate(() => window.dispatchEvent(new Event('online')));
		await page.waitForTimeout(400);
		assert.equal(await page.getByRole('textbox', { name: 'Write a private message' }).inputValue(), 'Keep my reply');
		assert.equal(await page.getByText(reply.content, { exact: true }).count(), 1);
		messages.shift();
		await page.evaluate(() => window.dispatchEvent(new Event('online')));
		await page.getByText('Private hello', { exact: true }).waitFor({ state: 'detached' });
		assert.equal(await page.getByRole('textbox', { name: 'Write a private message' }).inputValue(), 'Keep my reply');
		const base = Date.parse('2026-12-07T01:03:00Z');
		messages = Array.from({ length: 54 }, (_, index) => ({
			...reply,
			id: `9a024f69-dd20-4240-8936-${String(index).padStart(12, '0')}`,
			content: `Conversation history ${index}`,
			created_at: new Date(base + index * 60000).toISOString(),
		}));
		await page.reload();
		await page.getByRole('button', { name: 'Load earlier messages' }).click();
		const olderMessage = page.getByText('Conversation history 0', { exact: true });
		await olderMessage.waitFor();
		messages.shift();
		await page.evaluate(() => window.dispatchEvent(new Event('online')));
		await olderMessage.waitFor({ state: 'detached' });
		assert.equal(await page.getByText('Conversation history 1', { exact: true }).count(), 1);
		allowed = false;
		await page.evaluate(() => window.dispatchEvent(new Event('online')));
		await page.getByText('This private conversation is unavailable.').waitFor();
		assert.equal(await page.getByText('Conversation history 1', { exact: true }).count(), 0);
		allowed = true;
		pagedInbox = Array.from({ length: 51 }, (_, index) => ({
			id: `eb991e22-8888-4444-a9d9-${String(index).padStart(12, '0')}`,
			display_name: `Private peer ${index + 1}`,
			last_message: 'Inbox preview',
			last_message_at: '2026-12-07T01:00:00.123456+00:00',
			unread_count: index === 50 ? 3 : 1,
		}));
		await page.goto(origin);
		await page.getByLabel('53 unread').waitFor();
		await page.getByRole('link', { name: /^Private messages/ }).click();
		await page.getByRole('link', { name: /Private peer 51/ }).waitFor();
		assert.equal(await page.locator('.loop-dm-inbox li').count(), 51);
		denyNextInboxPage = true;
		await page.evaluate(() => window.dispatchEvent(new Event('online')));
		await page.getByText('This private conversation is unavailable.').waitFor();
		assert.equal(await page.locator('.loop-dm-inbox li').count(), 0);
		console.log('Passed committee reaction and post removal, mobile profile, focus, draft retry, 51-conversation inbox and unread badge, read reconciliation, reconnect and revocation.');
	} finally {
		await browser.close();
	}
})().catch((error) => {
	console.error(error);
	process.exitCode = 1;
}).finally(() => server.close());
