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
	created_at: '2026-12-07T01:00:00+00:00', can_correct: true,
};
const reply = {
	id: replyId, sender_id: recipient, content: 'Reply from Loop', conversation_id: conversation,
	created_at: '2026-12-07T01:02:00+00:00',
};
const reactScripts = ['react', 'react-dom'].map((name) => {
	const base = process.env.WP_TEST_REACT_ROOT || join(__dirname, '../../node_modules');
	return readFileSync(join(base, name, 'umd', `${name}.production.min.js`));
});
const css = ['conversation.css', 'attachments.css'].map((file) => readFileSync(join(__dirname, '..', file), 'utf8')).join('\n');
const script = readFileSync(process.env.WP_TEST_CONVERSATION_BUNDLE || join(__dirname, '../conversation.js'));
const attempts = [];
const reads = [];
let messages = [];
const corrections = [];
const reports = [];
const saves = [];
let blockedByViewer = false;
let blockedByPeer = false;
let unread = false;
let allowed = true;
let pagedInbox = [];
let denyNextInboxPage = false;
let committeeRows = [
	{ id: source, author_id: recipient, author: { display_name: 'Alex River' }, reactions: [{ id: firstId, emoji: '👍', user_id: recipient }], content: 'Hello committee', created_at: sent.created_at },
	{ id: otherSource, author_id: channel, author: { display_name: 'Taylor Rowe' }, reactions: [], content: '## Other committee post\n\n- First\n- Second', created_at: reply.created_at },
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
	if (path === '/rest/v1/rpc/wordpress_loop_committee_people') return send(response, [{ id: recipient, display_name: 'Alex River' }]);
	if (path === '/rest/v1/channels') return send(response, [{ name: 'Test Committee', is_locked: false, is_archived: false, channel_type: 'committee' }]);
	if (path === '/rest/v1/rpc/loop_wp_correct_dm') {
		let raw = '';
		for await (const part of request) raw += part;
		const body = JSON.parse(raw);
		assert.equal(request.headers.authorization, 'Bearer fixture_token');
		assert.equal(body.p_conversation_id, conversation);
		assert.equal(body.p_message_id, firstId);
		assert.equal(Object.hasOwn(body, 'p_user_id'), false);
		corrections.push(body);
		messages = body.p_delete ? messages.filter((item) => item.id !== firstId)
			: messages.map((item) => item.id === firstId ? { ...item, content: body.p_content, is_edited: true } : item);
		return send(response, null);
	}
	if (path === '/rest/v1/messages') {
		const select = url.searchParams.get('select');
		if (!select.includes('reactions:')) return send(response, []);
		return send(response, committeeRows);
	}
	if (path === '/safety') {
		let raw = '';
		for await (const part of request) raw += part;
		const body = JSON.parse(raw);
		if (body.operation === 'report') {
			reports.push(body);
			return send(response, { report_id: crypto.randomUUID() });
		}
		assert.equal(body.conversation_id, conversation);
		if (body.operation === 'block') blockedByViewer = body.blocked;
		return send(response, { blocked_by_you: blockedByViewer, can_send: !blockedByViewer && !blockedByPeer });
	}

	if (path.startsWith('/committee/') || path.startsWith('/dms/')) {
		let raw = '';
		for await (const part of request) raw += part;
		const body = raw ? JSON.parse(raw) : {};
		if (path === '/committee/session' || path === '/dms/session') return send(response, sessions);
		if (path === '/committee/profile') return send(response, { badges: [], canMessage: body.message === source });
		if (!allowed) return send(response, { code: 'private_conversation_unavailable' }, 403);
		if (path === '/committee/save') {
			saves.push(body);
			return send(response, { ok: true });
		}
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
	const committee = `<div class="agend-conversation" data-channel="${channel}" data-permalink="${origin}/" data-session-url="${origin}/committee/session" data-saved-url="${origin}/committee/save" data-profile-url="${origin}/committee/profile" data-safety-url="${origin}/safety" data-nonce="fixture"></div>`;
	response.writeHead(200, { 'Content-Type': 'text/html' }).end(`<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">
		<link rel="stylesheet" href="/conversation.css"><script src="/react.js"></script><script src="/react-dom.js"></script>
		<main ${inInbox ? 'class="agend-loop-dm-page"' : ''}>
		<div class="agend-loop-dm" data-loop-dm="${inInbox ? 'inbox' : 'link'}" data-endpoint="${origin}/dms/" data-inbox-url="${origin}/?loop_inbox=1" data-safety-url="${origin}/safety" data-nonce="fixture"></div>
		${inInbox ? '' : committee}</main><script>window.wp = { element: {...React, ...ReactDOM} };</script><script src="/conversation.js"></script>`);
});

(async () => {
	await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
	origin = `http://127.0.0.1:${server.address().port}`;
	const browser = await chromium.launch({ channel: process.env.CHROME_CHANNEL });
	try {
		const page = await browser.newPage({ viewport: { width: 390, height: 650 } });
		page.on('pageerror', (error) => console.error(error));
		const joins = new Map();
		let holdUpdates = true;
		const announceUpdates = (topic, status = 'ok') => {
			const { socket, joinRef } = joins.get(topic);
			socket.send(JSON.stringify([joinRef, null, topic, 'system', { extension: 'postgres_changes', status, message: 'Fixture', channel: topic }]));
		};
		await page.routeWebSocket('**/realtime/v1/websocket?**', (socket) => {
			socket.onMessage((message) => {
				const [joinRef, ref, topic, event, payload] = JSON.parse(message);
				if (event !== 'phx_join' && event !== 'heartbeat' && event !== 'phx_leave') return;
				const filters = (payload.config?.postgres_changes ?? []).map((filter, index) => ({ ...filter, id: index + 1 }));
				if (event === 'phx_join') joins.set(topic, { socket, joinRef, filters });
				socket.send(JSON.stringify([joinRef, ref, topic, 'phx_reply', { status: 'ok', response: { postgres_changes: filters } }]));
				if (event === 'phx_join' && filters.length && !holdUpdates) announceUpdates(topic);
			});
		});
		await page.goto(origin);
		const committee = page.getByRole('region', { name: 'Committee conversation' });
		const committeeTopic = `realtime:wp-conversation:${channel}`;
		const invalidationTopic = `realtime:wp-conversation-invalidations:${channel}`;
		const privateTopic = `realtime:wp-dm:${channel}:${member}`;
		await committee.locator('.loop-message-heading').first().waitFor();
		for (let wait = 0; wait < 50 && ![committeeTopic, invalidationTopic, privateTopic].every((topic) => joins.has(topic)); wait++) await page.waitForTimeout(100);
		await page.waitForTimeout(500);
		assert.deepEqual([...joins.keys()].sort(), [committeeTopic, invalidationTopic, privateTopic].sort(), 'A channel the member may not join delays every other update.');
		assert.equal(await committee.getByText('Live', { exact: true }).count(), 0, 'A joined channel is not live until database changes start.');
		const early = { ...committeeRows[1], id: crypto.randomUUID(), content: 'Posted before updates started' };
		const earlyPost = committee.getByText(early.content, { exact: true });
		committeeRows.unshift(early);
		await page.waitForTimeout(500);
		assert.equal(await earlyPost.count(), 0, 'Nothing else refreshes the page before updates start.');
		announceUpdates(committeeTopic);
		await committee.getByText('Live', { exact: true }).waitFor({ timeout: 5000 });
		await earlyPost.waitFor({ timeout: 5000 });
		committeeRows.shift();
		announceUpdates(invalidationTopic);
		await earlyPost.waitFor({ state: 'detached', timeout: 5000 });
		announceUpdates(committeeTopic, 'error');
		await committee.getByText('Reconnecting…', { exact: true }).waitFor({ timeout: 5000 });
		announceUpdates(committeeTopic);
		const unreadBadge = page.getByLabel('1 unread');
		messages = [reply];
		unread = true;
		announceUpdates(privateTopic);
		await unreadBadge.waitFor({ timeout: 5000 });
		messages = [];
		unread = false;
		announceUpdates(privateTopic);
		await unreadBadge.waitFor({ state: 'detached', timeout: 5000 });
		holdUpdates = false;
		const discussion = committee.getByRole('textbox', { name: 'Write a message' });
		await committee.getByRole('button', { name: 'Mention member' }).click();
		const suggestion = committee.locator('[data-loop-mention-result]').first();
		await suggestion.waitFor({ timeout: 5000 });
		assert.ok((await suggestion.boundingBox()).width > 150);
		await suggestion.click();
		assert.equal((await discussion.inputValue()).trim(), '@Alex River');
		await discussion.fill('Keep my committee draft');
		await committee.getByText('Live', { exact: true }).waitFor();
		const actions = committee.locator('[data-message="' + source + '"] .loop-actions');
		const saveMessage = actions.getByRole('button', { name: 'Save message for later' });
		await saveMessage.waitFor();
		await committee.locator('.loop-message-heading').first().waitFor();
		assert.equal(await committee.locator('.loop-message-heading').first().textContent(), 'Other committee post');
		assert.equal(await committee.locator('article li').count(), 2);
		const searchField = await committee.getByRole('searchbox').boundingBox();
		const searchButton = await committee.getByRole('button', { name: 'Search', exact: true }).boundingBox();
		assert.ok(Math.abs(searchField.y - searchButton.y) < 4);
		assert.deepEqual(await actions.locator('.loop-quiet-action').allTextContents(), ['Save', 'React', 'Report']);
		assert.equal(await actions.locator('summary').count(), 0);
		await saveMessage.click();
		await actions.getByText('Saved', { exact: true }).waitFor();
		assert.deepEqual(saves, [{ operation: 'save', kind: 'committee', message_id: source }]);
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
		await dialog.getByRole('button', { name: 'Block member' }).click();
		await page.getByRole('dialog', { name: 'Block Alex River?' }).getByRole('button', { name: 'Cancel' }).click();
		await page.getByRole('dialog', { name: 'Block Alex River?' }).waitFor({ state: 'detached' });
		assert.equal(await dialog.count(), 1, 'Cancelling a block keeps the private message open.');
		await dialog.getByRole('button', { name: 'Close private messages' }).press('Escape');
		await dialog.waitFor({ state: 'detached' });
		await author.and(page.locator(':focus')).waitFor();
		await committee.locator(`[data-message="${source}"]`).getByRole('button', { name: 'Report message' }).click();
		const committeeReport = page.getByRole('dialog', { name: 'Report message' });
		await committeeReport.getByText('Hello committee', { exact: true }).waitFor();
		await committeeReport.getByRole('button', { name: 'Send report' }).click();
		await committee.getByText('Report sent for moderation.').waitFor();
		assert.equal(reports[0].kind, 'committee');
		assert.equal(reports[0].location_id, channel);
		assert.equal(reports[0].message_id, source);

		const reaction = committee.getByRole('button', { name: '👍 reaction' });
		await reaction.waitFor();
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
		const own = page.locator('[data-dm-id="' + firstId + '"]');
		const peer = page.locator('[data-dm-id="' + replyId + '"]');
		assert.equal(await peer.getByRole('button', { name: 'Edit message' }).count(), 0);
		assert.equal(await peer.getByRole('button', { name: 'Remove message' }).count(), 0);
		await own.getByRole('button', { name: 'Edit message' }).click({ timeout: 5000 });
		const edit = own.getByRole('textbox', { name: 'Edit message' });
		assert.ok(await edit.evaluate((input) => input === document.activeElement));
		assert.equal(await edit.inputValue(), sent.content);
		await edit.fill('Corrected private **hello**');
		await own.getByRole('button', { name: 'Save changes' }).click();
		await own.getByText('Corrected private hello', { exact: true }).waitFor();
		await own.getByText('Edited', { exact: true }).waitFor();
		await own.getByRole('button', { name: 'Edit message' }).and(page.locator(':focus')).waitFor({ timeout: 5000 });
		await own.getByRole('button', { name: 'Remove message' }).click();
		await own.getByRole('button', { name: 'Cancel' }).click();
		assert.equal(corrections.length, 1);
		await own.getByRole('button', { name: 'Remove message' }).click();
		await own.getByRole('button', { name: 'Confirm removal' }).click();
		await own.waitFor({ state: 'detached' });
		assert.equal(corrections.length, 2);
		assert.equal(await page.getByRole('textbox', { name: 'Write a private message' }).inputValue(), 'Keep my reply');
		await peer.getByRole('button', { name: 'Report message' }).click();
		const privateReport = page.getByRole('dialog', { name: 'Report message' });
		await privateReport.getByText(reply.content, { exact: true }).waitFor();
		await privateReport.getByRole('combobox', { name: 'Reason' }).selectOption('harassment');
		await privateReport.getByRole('textbox', { name: 'Details (optional)' }).fill('Only this reply');
		await privateReport.getByRole('button', { name: 'Send report' }).click();
		await peer.getByText('Report sent for moderation.').waitFor();
		const { request_id: reportId, ...privatePayload } = reports[1];
		assert.equal(typeof reportId, 'string');
		assert.deepEqual(privatePayload, {
			operation: 'report',
			kind: 'dm',
			location_id: conversation,
			message_id: replyId,
			expected_content: reply.content,
			reason: 'harassment',
			details: 'Only this reply',
		});
		await page.getByRole('button', { name: 'Block member' }).click();
		await page.getByRole('dialog', { name: 'Block Alex River?' }).getByRole('button', { name: 'Block member' }).click();
		await page.getByText('New messages are unavailable in this conversation.').waitFor();
		await peer.getByText(reply.content, { exact: true }).waitFor();
		assert.equal(await page.getByRole('textbox', { name: 'Write a private message' }).count(), 0);
		await page.getByRole('button', { name: 'Unblock member' }).click();
		await page.getByRole('dialog', { name: 'Unblock Alex River?' }).getByRole('button', { name: 'Unblock member' }).click();
		await page.getByRole('textbox', { name: 'Write a private message' }).waitFor();
		assert.equal(await page.getByRole('textbox', { name: 'Write a private message' }).inputValue(), 'Keep my reply');
		blockedByPeer = true;
		await page.evaluate(() => window.dispatchEvent(new Event('online')));
		await page.getByText('New messages are unavailable in this conversation.').waitFor();
		await peer.getByText(reply.content, { exact: true }).waitFor();
		assert.equal(await page.getByRole('button', { name: 'Unblock member' }).count(), 0);
		blockedByPeer = false;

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
		console.log('Passed updates missed while live updates start, committee reaction and post removal, mobile profile, focus, draft retry, 51-conversation inbox and unread badge, read reconciliation, reconnect, revocation, reporting and bidirectional block controls.');
	} finally {
		await browser.close();
	}
})().catch((error) => {
	console.error(error);
	process.exitCode = 1;
}).finally(() => server.close());
