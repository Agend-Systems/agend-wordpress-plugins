const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { readFile } = require('node:fs/promises');
const { createServer } = require('node:http');
const { join } = require('node:path');
const { chromium } = require('playwright');

const member = '9a024f69-dd20-4240-8936-c3662d067a62';
const correspondent = 'fe9d90db-7ead-4028-b3be-7198e27e36a9';
const conversation = '08563a7a-0a0b-412a-ae48-85a240f48639';
const attachment = 'e9565832-c282-4b84-a850-9a2b3f52801c';
const filename = 'meeting-papers.pdf';
const pdf = Buffer.from('%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n');
const reactRoot = process.env.WP_TEST_REACT_ROOT || join(__dirname, '../../node_modules');
const react = readFileSync(join(reactRoot, 'react/umd/react.production.min.js'));
const reactDom = readFileSync(join(reactRoot, 'react-dom/umd/react-dom.production.min.js'));
const bundle = readFileSync(process.env.WP_TEST_CONVERSATION_BUNDLE || join(__dirname, '../conversation.js'));
const css = ['conversation.css', 'attachments.css'].map((file) => readFileSync(join(__dirname, '..', file), 'utf8')).join('\n');

const rows = Array.from({ length: 53 }, (_, index) => ({
	id: 'a0000000-0000-4000-8000-' + String(index + 1).padStart(12, '0'),
	sender_id: correspondent,
	content: 'Fixture message ' + (index + 1),
	created_at: new Date(Date.UTC(2026, 0, 1, 0, index)).toISOString(),
}));
const [olderMessage, successor, earliestRetainedHistory] = rows;
olderMessage.content = 'Older private message with meeting papers';
olderMessage.attachments = [{ id: attachment, file_name: filename, mime_type: 'application/pdf' }];
const latestMessage = rows.at(-1);
const savedFile = {
	id: attachment,
	container_id: conversation,
	message_id: olderMessage.id,
	attachment_id: attachment,
	label: filename,
};

let origin;
let removeSuccessor = false;
let sourceLookupUnavailable = false;
let sourceLookupFailures = 0;
const downloadRequests = [];
const cursorRequests = [];

function send(response, data, status = 200) {
	response.writeHead(status, { 'Content-Type': 'application/json' }).end(JSON.stringify(data));
}

async function readJson(request) {
	let content = '';
	for await (const chunk of request) content += chunk;
	return JSON.parse(content || '{}');
}

const server = createServer(async (request, response) => {
	const url = new URL(request.url, origin);
	switch (url.pathname) {
		case '/react.js':
			return response.writeHead(200, { 'Content-Type': 'text/javascript' }).end(react);
		case '/react-dom.js':
			return response.writeHead(200, { 'Content-Type': 'text/javascript' }).end(reactDom);
		case '/conversation.js':
			return response.writeHead(200, { 'Content-Type': 'text/javascript' }).end(bundle);
		case '/conversation.css':
			return response.writeHead(200, { 'Content-Type': 'text/css' }).end(css);
		case '/dms/session':
			return send(response, { token: 'fixture_session', expires_in: 300 });
		case '/dms/inbox':
			return send(response, { member, conversations: [{
				id: conversation,
				display_name: 'Test Member',
				last_message_at: latestMessage.created_at,
				last_message: latestMessage.content,
				unread_count: 0,
			}] });
		case '/dms/transcript': {
			const { conversation: requested, before } = await readJson(request);
			if (requested !== conversation) return send(response, {}, 404);
			const visible = removeSuccessor ? rows.filter(({ id }) => id !== successor.id) : rows;
			if (!before) return send(response, visible.slice(-50));
			const index = visible.findIndex(({ id }) => id === before);
			cursorRequests.push({ before, status: index < 0 ? 404 : 200 });
			return index < 0 ? send(response, {}, 404) : send(response, visible.slice(Math.max(0, index - 50), index));
		}
		case '/saved-items': {
			const body = await readJson(request);
			if (body.operation === 'list') return send(response, body.kind === 'dm' ? [savedFile] : []);
			if (body.operation === 'open' && body.kind === 'dm' && body.message_id === olderMessage.id && body.attachment_id === attachment) {
				if (sourceLookupUnavailable) {
					sourceLookupFailures++;
					return send(response, {}, 503);
				}
				return send(response, [{ ...savedFile, next_id: successor.id }]);
			}
			return send(response, {}, 404);
		}
		case '/attachments/resolve': {
			const details = await readJson(request);
			downloadRequests.push(details);
			return details.kind === 'dm' && details.id === attachment && details.download
				? send(response, { url: origin + '/private-pdf' })
				: send(response, {}, 403);
		}
		case '/private-pdf':
			return response.writeHead(200, { 'Content-Type': 'application/pdf',
				'Content-Disposition': 'attachment; filename="' + filename + '"' }).end(pdf);
		case '/': {
			const shared = `data-saved-url="${origin}/saved-items" data-attachments-url="${origin}/attachments" data-inbox-url="${origin}/?loop_inbox=1" data-nonce="fixture"`;
			const placement = url.searchParams.has('loop_inbox')
				? `<div class="agend-loop-dm" data-loop-dm="inbox" data-endpoint="${origin}/dms/" ${shared}></div>`
				: `<div class="agend-conversation-saved" data-loop-saved ${shared}></div>`;
			return response.writeHead(200, { 'Content-Type': 'text/html' }).end(`<!doctype html>
				<html lang="en"><meta charset="utf-8"><title>Saved items fixture</title>
				<link rel="stylesheet" href="/conversation.css"><script src="/react.js"></script><script src="/react-dom.js"></script>
				<main>${placement}</main>
				<script>window.wp = { element: { ...React, ...ReactDOM } };</script><script src="/conversation.js"></script></html>`);
		}
		default:
			return response.writeHead(404).end();
	}
});

async function openSavedList(page) {
	await page.goto(origin);
	await page.getByText('Saved for later', { exact: true }).click();
	const saved = page.getByRole('region', { name: 'Saved private messages' });
	await saved.getByRole('link', { name: 'Open message', exact: true }).waitFor();
	return saved;
}

(async () => {
	await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
	origin = 'http://127.0.0.1:' + server.address().port;
	const browser = await chromium.launch({ channel: process.env.CHROME_CHANNEL, headless: true });
	try {
		const page = await browser.newPage({ acceptDownloads: true });
		page.setDefaultTimeout(5000);
		const saved = await openSavedList(page);
		const downloadEvent = page.waitForEvent('download');
		await saved.getByRole('button', { name: filename, exact: true }).click();
		const download = await downloadEvent;
		assert.equal(download.suggestedFilename(), filename);
		assert.deepEqual(await readFile(await download.path()), pdf);
		assert.deepEqual(downloadRequests, [{ kind: 'dm', id: attachment, download: true }]);

		await saved.getByRole('link', { name: 'Open message', exact: true }).click();
		const transcript = page.getByRole('region', { name: 'Private conversation' });
		const older = page.getByRole('region', { name: 'Saved message' });
		await older.getByText(olderMessage.content, { exact: true }).waitFor();
		await transcript.getByText(latestMessage.content, { exact: true }).waitFor();
		assert.ok(cursorRequests.some(({ before, status }) => before === successor.id && status === 200));

		// The list still has the saved file, but its successor is removed before opening it.
		await openSavedList(page);
		removeSuccessor = true;
		await saved.getByRole('link', { name: 'Open message', exact: true }).click();
		await transcript.getByText('This saved message is unavailable.', { exact: true }).waitFor();
		await transcript.getByText(latestMessage.content, { exact: true }).waitFor();
		await transcript.getByRole('textbox', { name: 'Write a private message' }).waitFor();
		assert.ok(cursorRequests.some(({ before, status }) => before === successor.id && status === 404));

		await transcript.getByRole('button', { name: 'Load earlier messages' }).click();
		await transcript.getByText(earliestRetainedHistory.content, { exact: true }).waitFor();
		await transcript.getByText(olderMessage.content, { exact: true }).waitFor();
		await transcript.getByText(latestMessage.content, { exact: true }).waitFor();
		await openSavedList(page);
		sourceLookupUnavailable = true;
		await saved.getByRole('link', { name: 'Open message', exact: true }).click();
		await transcript.getByText('This saved message is unavailable.', { exact: true }).waitFor();
		assert.ok(sourceLookupFailures > 0, 'the browser received the expected 503 for the saved reference');
		await transcript.getByText(latestMessage.content, { exact: true }).waitFor();
		await transcript.getByRole('textbox', { name: 'Write a private message' }).waitFor();

		console.log('Saved PDF, older message link, and transcript recovery after a deleted cursor or unavailable saved lookup passed.');
	} finally {
		await browser.close();
	}
})().catch((error) => { console.error(error); process.exitCode = 1; })
	.finally(() => server.close());
