const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { createServer } = require('node:http');
const { dirname, join } = require('node:path');
const { buildSync } = require('esbuild');
const { chromium } = require('playwright');

const root = dirname(__dirname);
const reactRoot = process.env.WP_TEST_REACT_ROOT || join(root, '../node_modules');
const react = readFileSync(join(reactRoot, 'react/umd/react.production.min.js'));
const reactDom = readFileSync(join(reactRoot, 'react-dom/umd/react-dom.production.min.js'));
const css = ['attachments.css', 'conversation.css'].map((name) => readFileSync(join(root, name), 'utf8')).join('\n');
const { outputFiles: [fixture] } = buildSync({
	stdin: {
		resolveDir: root,
		loader: 'jsx',
		contents: `
			import { MessageComposer } from './src/message-composer.jsx';
			import { createComposerState } from './src/composer-state.mjs';
			import { LiveAnnouncement } from './src/live-announcement.jsx';
			import { enableLocalDrafts, readDraft } from './src/local-drafts.mjs';
			const React = window.wp.element;
			const root = document.getElementById('surface');
			const [kind, target] = ['committee', 'committee-fixture'];
			const draftKey = 'channel';
			let savedSend;
			window.fixture = {
				credentials(slot = 'test-slot') {
					enableLocalDrafts(root, { site: 'fixture', slot, key: btoa('a'.repeat(32)) });
				},
				read() { return readDraft(root, [kind, target, draftKey].join(':')); },
				finishSend() { savedSend({ id: 'sent' }); },
				sending() { return Boolean(savedSend); },
			};
			function Harness() {
				const [text, setText] = React.useState('');
				const [rows, setRows] = React.useState([]);
				const [view, setView] = React.useState('committee');
				const [quiet, setQuiet] = React.useState(false);
				const [attempts] = React.useState(createComposerState);
				const field = React.useRef(null);
				window.fixture.setHistory = (next, key, mute) => {
					setRows(next); setView(key); setQuiet(mute);
				};
				return <>
					<h1>Committee conversation</h1>
					<LiveAnnouncement rows={rows} view={view} ready quiet={quiet} member="self" replies={view === 'thread'} />
					<MessageComposer root={root} targetKind={kind} targetId={target} draftKey={draftKey}
						attempts={attempts} field={field} value={text} label="Write a message"
						onChange={(value, expected) => setText((current) => expected === undefined || current === expected ? value : current)}
						send={() => new Promise((resolve) => { savedSend = resolve; })}
						onSaved={() => {}} />
				</>;
			}
			React.createRoot(root).render(<Harness />);
			if (!location.search.includes('late')) window.fixture.credentials();
		`,
	},
	bundle: true,
	write: false,
});

const server = createServer((request, response) => {
	const path = new URL(request.url, 'http://localhost').pathname;
	if (path === '/fixture.js') return response.writeHead(200, { 'Content-Type': 'application/javascript' }).end(fixture.contents);
	if (path === '/react.js') return response.writeHead(200, { 'Content-Type': 'application/javascript' }).end(react);
	if (path === '/react-dom.js') return response.writeHead(200, { 'Content-Type': 'application/javascript' }).end(reactDom);
	if (path === '/conversation.css') return response.writeHead(200, { 'Content-Type': 'text/css' }).end(css);
	response.writeHead(200, { 'Content-Type': 'text/html' }).end(`<!doctype html>
		<html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
		<title>Committee test</title>
		<link rel="stylesheet" href="/conversation.css"><div class="agend-conversation" id="surface"></div>
		<script src="/react.js"></script><script src="/react-dom.js"></script>
		<script>window.wp = { element: { ...React, ...ReactDOM } };</script><script src="/fixture.js"></script></html>`);
});

const row = (id, content, author = 'member') => ({ id, content, author_id: author, author: { display_name: 'Alex' } });

async function setHistory(page, rows, view = 'committee', quiet = false) {
	await page.evaluate(async ({ rows, view, quiet }) => {
		window.fixture.setHistory(rows, view, quiet);
		await new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done)));
	}, { rows, view, quiet });
}

function draftInput(page) {
	return page.getByRole('textbox', { name: 'Write a message' });
}

async function waitForDraft(page, value) {
	await page.waitForFunction(async (text) => ((await window.fixture.read())?.value ?? '') === text, value);
}

async function checkAccessibility(page) {
	const status = page.getByRole('status');
	const current = row('m2', 'Initial history');
	await setHistory(page, [current], 'thread');
	assert.equal(await status.textContent(), '');
	await setHistory(page, [row('m1', 'Earlier history'), current], 'thread', true);
	assert.equal(await status.textContent(), '');
	const own = row('m3', 'Own reply', 'self');
	await setHistory(page, [current, own], 'thread');
	assert.equal(await status.textContent(), '');
	const incoming = row('m4', 'Please read the latest minutes');
	await setHistory(page, [current, own, incoming], 'thread');
	assert.equal(await status.textContent(), 'New reply from Alex. Please read the latest minutes');

	const afterRemoval = row('m4b', 'Posted as another message was removed');
	await setHistory(page, [current, own, afterRemoval], 'thread');
	assert.equal(await status.textContent(), 'New reply from Alex. Posted as another message was removed');
	await setHistory(page, [current, row('m3b', 'Arrived late'), own, afterRemoval], 'thread');
	assert.equal(await status.textContent(), 'New reply from Alex. Arrived late');

	const session = await page.context().newCDPSession(page);
	try {
		const { root: dom } = await session.send('DOM.getDocument');
		const { nodeId } = await session.send('DOM.querySelector', { nodeId: dom.nodeId, selector: '.loop-sr-announcement' });
		const { nodes: [statusNode] } = await session.send('Accessibility.getPartialAXTree', { nodeId });
		assert.equal(statusNode.ignored, false);
		assert.equal(statusNode.role.value, 'status');
		const properties = Object.fromEntries(statusNode.properties.map(({ name, value }) => [name, value.value]));
		assert.equal(properties.live, 'polite');
		assert.equal(properties.atomic, true);
	} finally {
		await session.detach();
	}
	await setHistory(page, [row('m5', 'Different thread')], 'committee');
	assert.equal(await status.textContent(), '');

	for (let i = 0; i < 12; i++) {
		await page.keyboard.press('Tab');
		if (await draftInput(page).evaluate((input) => input === document.activeElement)) break;
	}
	assert.equal(await draftInput(page).evaluate((input) => input === document.activeElement), true);
	await page.keyboard.type('Keyboard draft');
	assert.equal(await draftInput(page).inputValue(), 'Keyboard draft');
}

async function checkDrafts(context, origin, first) {
	await waitForDraft(first, 'Keyboard draft');
	const storage = await first.evaluate(() => JSON.stringify(localStorage));
	assert.doesNotMatch(storage, /Keyboard draft/);
	await first.reload();
	await first.waitForFunction(() => document.querySelector('textarea')?.value === 'Keyboard draft');

	const second = await context.newPage();
	try {
		await second.goto(origin);
		await second.waitForFunction(() => document.querySelector('textarea')?.value === 'Keyboard draft');
		await first.getByRole('button', { name: 'Send', exact: true }).click();
		await first.waitForFunction(() => window.fixture.sending());
		await draftInput(second).fill('Draft typed while another tab sends');
		await waitForDraft(second, 'Draft typed while another tab sends');
		await first.evaluate(() => window.fixture.finishSend());
		await first.waitForFunction(() => document.querySelector('textarea')?.value === '');
		assert.equal(await second.evaluate(async () => (await window.fixture.read())?.value),
			'Draft typed while another tab sends', 'a completed send cannot remove newer text saved by another tab');
	} finally {
		await second.close();
	}

	await first.goto(origin + '?late');
	await draftInput(first).fill('Edits made before local draft credentials arrive');
	await draftInput(first).fill('');
	await first.evaluate(() => window.fixture.credentials());
	await waitForDraft(first, '');
	await first.reload();
	assert.equal(await draftInput(first).inputValue(), '');
}

async function checkAttachmentLayout(page) {
	const tools = page.getByRole('group', { name: 'Message tools' });
	const picker = page.getByLabel('Attach files');
	const names = ['ai-agents-setup.jpeg', 'committee-' + 'a'.repeat(140) + '.jpeg'];
	await tools.getByRole('button', { name: 'Link', exact: true }).click();
	await page.getByRole('button', { name: 'Insert link', exact: true }).click();
	const invalidAddress = page.getByText(/Enter an http or https address/);
	await invalidAddress.waitFor();
	await page.getByLabel('Web address').fill('https://example.org/');
	await invalidAddress.waitFor({ state: 'detached' });
	for (const width of [960, 390, 320]) {
		await page.setViewportSize({ width, height: 840 });
		const initialHeight = (await tools.boundingBox()).height;
		await picker.setInputFiles(names.map((name) => ({
			name, mimeType: 'image/jpeg', buffer: Buffer.from('fixture'),
		})));
		const files = page.locator('.loop-attachment-drafts');
		await files.waitFor();
		assert.equal((await tools.boundingBox()).height, initialHeight);
		assert.ok(await files.evaluate((list) => list.scrollWidth <= list.clientWidth));
		for (const name of names) {
			const remove = page.getByRole('button', { name: 'Remove ' + name });
			assert.ok(await remove.evaluate((button) => {
				const range = document.createRange();
				range.selectNodeContents(button);
				const rect = button.getBoundingClientRect();
				return range.getClientRects().length === 1 && rect.right <= window.innerWidth;
			}));
			await remove.click();
		}
		assert.equal(await files.count(), 0);
		assert.equal(await page.getByLabel('Web address').inputValue(), 'https://example.org/');
	}
	await page.getByRole('button', { name: 'Cancel', exact: true }).click();
	await page.setViewportSize({ width: 390, height: 840 });
}

(async () => {
	await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
	const origin = `http://127.0.0.1:${server.address().port}`;
	const browser = await chromium.launch({ channel: process.env.CHROME_CHANNEL, headless: true });
	try {
		const context = await browser.newContext({ viewport: { width: 390, height: 840 } });
		const page = await context.newPage();
		await page.goto(origin);
		await draftInput(page).waitFor();
		await checkAttachmentLayout(page);
		console.log('Attachment layout and removal passed with link fields open at 960, 390 and 320 px.');
		await page.reload();
		await draftInput(page).waitFor();
		await checkAccessibility(page);
		console.log('Keyboard entry and browser accessibility tree passed. Only a new reply announced.');
		if (process.env.LOOP_AX_ONLY !== '1') {
			await checkDrafts(context, origin, page);
			console.log('Encrypted recovery, late credentials and concurrent tab submission passed.');
		}
	} finally {
		await browser.close();
	}
})().catch((error) => { console.error(error); process.exitCode = 1; })
	.finally(() => server.close());
