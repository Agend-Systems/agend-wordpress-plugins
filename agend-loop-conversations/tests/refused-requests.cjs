const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { createServer } = require('node:http');
const { join } = require('node:path');
const { chromium } = require('playwright');

const channel = '60bfab5b-bf56-438f-9eb0-d00761557b2f';
const member = '9a024f69-dd20-4240-8936-c3662d067a62';
const peer = 'fe9d90db-7ead-4028-b3be-7198e27e36a9';
const removedPost = 'e9565832-c282-4b84-a850-9a2b3f52801c';
const reactRoot = process.env.WP_TEST_REACT_ROOT || join(__dirname, '../../node_modules');
const assets = {
	'/react.js': readFileSync(join(reactRoot, 'react/umd/react.production.min.js')),
	'/react-dom.js': readFileSync(join(reactRoot, 'react-dom/umd/react-dom.production.min.js')),
	'/conversation.js': readFileSync(process.env.WP_TEST_CONVERSATION_BUNDLE || join(__dirname, '../conversation.js')),
};
const post = { id: '5dce21eb-2f25-42d7-8d29-0ab13782a611', author_id: peer, parent_id: null, author: { display_name: 'Alex River' }, reactions: [], content: 'Minutes attached', created_at: '2026-12-07T01:00:00+00:00' };
const orphan = { id: '47a05d63-5edd-4ba1-a69f-d0be9202825a', parent_id: removedPost, created_at: '2026-12-07T02:00:00+00:00' };

let origin;
let signedIn = '11';
let nonce = 'aaaaaaaaaa';
let lastRead = '2026-12-07T01:30:00+00:00';
let sessions = 0;
let firstSessionReady = false;
let liveToken = 'fixture-1';
let removed = false;
const posts = [];
const drafts = { site: 'fixture', slot: 'member-a', key: Buffer.alloc(32, 1).toString('base64') };

const server = createServer(async (request, response) => {
	const url = new URL(request.url, origin);
	const path = url.pathname;
	const send = (value, status = 200) => response.writeHead(status, { 'Content-Type': 'application/json' }).end(JSON.stringify(value));
	if (assets[path]) return response.writeHead(200, { 'Content-Type': 'text/javascript' }).end(assets[path]);
	if (path === '/nonce') return response.end(nonce);
	let raw = '';
	for await (const part of request) raw += part;
	if (path.startsWith('/loop/')) {
		// WordPress checks the nonce first, then the plugin compares the page's member.
		if (request.headers['x-wp-nonce'] !== nonce) return send({ code: 'rest_cookie_invalid_nonce' }, 403);
		if (request.headers['x-agend-loop-user'] !== signedIn) return send({ code: 'loop_member_changed' }, 403);
		if (path === '/loop/session') {
			if (sessions++) assert.ok(firstSessionReady, 'Later sessions wait for the first one to be cached.');
			else {
				await new Promise((resolve) => setTimeout(resolve, 200));
				firstSessionReady = true;
			}
			if (removed) return send({ code: 'community_access' }, 403);
			return send({ url: origin, key: 'sb_publishable_fixture', token: liveToken, expires_in: 300, member, account: channel, name: 'Committee', draft: drafts });
		}
		if (path === '/loop/post') {
			posts.push(JSON.parse(raw));
			return send({ code: 'community_access' }, 403);
		}
		if (path === '/loop/files/upload') return send({ code: 'invalid_attachment' }, 400);
	}
	if (path === '/rest/v1/channel_memberships') {
		if (request.method === 'PATCH') {
			lastRead = JSON.parse(raw).last_read_at;
			return response.writeHead(204).end();
		}
		// Row level security hides everything from the token of an ended session.
		if (removed || request.headers.authorization !== 'Bearer ' + liveToken) return send([]);
		return send([{ channel_id: channel, last_read_at: lastRead, role: 'member' }]);
	}
	if (path === '/rest/v1/channels') return send([{ name: 'Test Committee', is_locked: false, is_archived: false, channel_type: 'committee' }]);
	if (path === '/rest/v1/messages') {
		const select = url.searchParams.get('select');
		if (select.startsWith('id,parent_id,created_at')) {
			const withoutOrphans = url.searchParams.get('or') === '(parent_id.is.null,parent.not.is.null)'
				&& url.searchParams.get('parent.is_deleted') === 'eq.false';
			const unread = withoutOrphans ? [] : [orphan];
			response.setHeader('Content-Range', unread.length ? `0-${unread.length - 1}/${unread.length}` : '*/0');
			return send(unread);
		}
		return send(select.includes('reactions:') ? [post] : []);
	}
	if (path.startsWith('/rest/v1/rpc/')) return send([]);
	if (path !== '/') return response.writeHead(404).end();
	const connection = `data-user="11" data-nonce="aaaaaaaaaa" data-nonce-url="${origin}/nonce"`;
	response.writeHead(200, { 'Content-Type': 'text/html' }).end(`<!doctype html><script src="/react.js"></script><script src="/react-dom.js"></script>
		<div class="agend-conversation" data-channel="${channel}" data-permalink="${origin}/" data-session-url="${origin}/loop/session" data-post-url="${origin}/loop/post" data-attachments-url="${origin}/loop/files" ${connection}></div>
		<div data-loop-directory><p role="status"></p><div data-loop-entry data-channel="${channel}" data-url="${origin}/" data-session-url="${origin}/loop/session" ${connection}></div></div>
		<div data-loop-attention data-catchup="0" data-placements="{}" data-session-url="${origin}/loop/session" ${connection}></div>
		<script>window.wp = { element: { ...React, ...ReactDOM } };</script><script src="/conversation.js"></script>`);
});

(async () => {
	await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
	origin = `http://127.0.0.1:${server.address().port}`;
	const browser = await chromium.launch({ channel: process.env.CHROME_CHANNEL });
	try {
		const page = await browser.newPage();
		page.setDefaultTimeout(8000);
		await page.goto(origin);
		const committee = page.getByRole('region', { name: 'Committee conversation' });
		const field = committee.getByRole('textbox', { name: 'Write a message' });
		await committee.getByText('Minutes attached', { exact: true }).waitFor();
		await page.getByRole('link', { name: 'Test Committee', exact: true }).waitFor();
		assert.equal(await committee.getByRole('button', { name: /Go to next unread/ }).count(), 0, 'A reply to a removed post is not unread.');
		while (sessions < 2) await page.waitForTimeout(50);

		await field.fill('Reply to a thread that just closed');
		await committee.getByRole('button', { name: 'Send', exact: true }).click();
		await committee.getByRole('alert').filter({ hasText: 'was not posted' }).waitFor();
		assert.equal(await field.inputValue(), 'Reply to a thread that just closed');
		assert.equal(await committee.getByText('Minutes attached', { exact: true }).count(), 1, 'A refused post keeps the conversation open.');

		await committee.getByLabel('Attach files').setInputFiles({ name: 'renamed.png', mimeType: 'image/png', buffer: Buffer.from('not an image') });
		await committee.getByRole('button', { name: 'Send', exact: true }).click();
		await committee.getByText(/renamed\.png was not accepted/).waitFor();
		assert.deepEqual(await committee.locator('form.loop-compose').getByText(/try again/i).allTextContents(), []);
		await committee.getByRole('button', { name: 'Remove renamed.png' }).click();
		assert.equal(await committee.getByText(/was not accepted/).count(), 0);
		assert.equal(posts.length, 1);

		// The member's Agend session ends elsewhere, so the page's token stops working.
		await field.fill('Draft kept while the session is replaced');
		liveToken = 'fixture-2';
		const before = sessions;
		await page.evaluate(() => window.dispatchEvent(new Event('online')));
		await page.waitForTimeout(1500);
		assert.equal(await page.getByText('This conversation is available to committee members.').count(), 0, 'An ended session is not mistaken for a removed member.');
		assert.equal(sessions, before + 2, 'The conversation and the directory each replace it once.');
		assert.equal(await field.inputValue(), 'Draft kept while the session is replaced');
		assert.equal(await committee.getByText('Minutes attached', { exact: true }).count(), 1);

		const left = await browser.newPage();
		await left.goto(origin);
		await left.getByText('Minutes attached', { exact: true }).waitFor();
		removed = true;
		await left.evaluate(() => window.dispatchEvent(new Event('online')));
		await left.getByText('This conversation is available to committee members.').waitFor();
		assert.equal(await left.getByText('Minutes attached', { exact: true }).count(), 0, 'A removed member still loses the conversation.');
		await left.close();
		removed = false;

		// Another member signs in on this browser while the first member's page stays open.
		await field.fill('Private draft from the first member');
		signedIn = '12';
		nonce = 'bbbbbbbbbb';
		Object.assign(drafts, { slot: 'member-b', key: Buffer.alloc(32, 2).toString('base64') });
		await committee.getByRole('button', { name: 'Send', exact: true }).click();
		await page.getByRole('alert').filter({ hasText: 'signed in as a different member' }).waitFor();
		assert.equal(await page.getByText('Test Committee').count(), 0, 'The committee directory is cleared too.');
		assert.equal(posts.length, 1, 'The first member\'s message is not posted as the second member.');
		assert.equal(await page.getByRole('textbox').count(), 0);
		assert.equal(await page.getByText('Minutes attached').count(), 0);
		assert.equal(await page.evaluate(() => Object.keys(localStorage).some((name) => name.includes('member-b'))), false);
		console.log('Passed member switch, refused post, refused file, reply to a removed post and shared session start, and a session ended elsewhere.');
	} finally {
		await browser.close();
	}
})().catch((error) => { console.error(error); process.exitCode = 1; })
	.finally(() => server.close());
