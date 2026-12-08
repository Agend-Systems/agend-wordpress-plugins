const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const config = Object.fromEntries([
	'COMMITTEE_URL',
	'WP_CHAIR_SESSION',
	'WP_MEMBER_SESSION',
	'COMMITTEE_THREAD_ID',
	'COMMITTEE_REPLY_ID',
	'COMMITTEE_POST_TEXT',
	'COMMITTEE_REPLY_TEXT',
	'COMMITTEE_LATEST_REPLY',
	'COMMITTEE_DECISION_OWNER',
].map((name) => {
	const value = process.env[name];
	if (!value) throw new Error('Missing test fixture setting ' + name);
	return [name, value];
}));

async function search(page, query, resultName) {
	const panel = page.getByRole('search', { name: 'Search this committee' });
	await panel.getByRole('searchbox').fill(query);
	await panel.getByRole('button', { name: 'Search', exact: true }).click();
	await page.getByRole('list', { name: 'Committee search results' })
		.getByRole('button', { name: resultName, exact: true }).click();
}

function discussion(page) {
	return page.getByRole('region', { name: 'Committee conversation' });
}

function summary(page) {
	return discussion(page).getByRole('region', { name: 'Thread decision' });
}

function reply(page) {
	return discussion(page).getByRole('article').filter({ hasText: config.COMMITTEE_REPLY_TEXT });
}

function assertTarget(page, messageId) {
	const { searchParams } = new URL(page.url());
	assert.equal(searchParams.get('loop_thread'), config.COMMITTEE_THREAD_ID);
	assert.equal(searchParams.get('loop_message'), messageId);
}

async function run() {
	const browser = await chromium.launch({ channel: process.env.CHROME_CHANNEL || 'chrome' });
	try {
		const locale = 'en-AU';
		const chair = await browser.newContext({ storageState: config.WP_CHAIR_SESSION, locale });
		const member = await browser.newContext({ storageState: config.WP_MEMBER_SESSION, locale });
		const chairPage = await chair.newPage();
		const memberPage = await member.newPage();

		await Promise.all([chairPage.goto(config.COMMITTEE_URL), memberPage.goto(config.COMMITTEE_URL)]);
		for (const page of [chairPage, memberPage]) {
			await discussion(page).getByText('Live', { exact: true }).waitFor();
			await search(page, config.COMMITTEE_POST_TEXT, 'Post ' + config.COMMITTEE_POST_TEXT);
			await discussion(page).getByRole('heading', { name: 'Thread', exact: true }).waitFor();
			await discussion(page).getByText(config.COMMITTEE_LATEST_REPLY, { exact: true }).waitFor();
			assertTarget(page, config.COMMITTEE_THREAD_ID);
			assert.equal(await reply(page).count(), 0, 'The fixture reply must sit outside the first page.');
			await search(page, config.COMMITTEE_REPLY_TEXT, 'Reply ' + config.COMMITTEE_REPLY_TEXT);
			await reply(page).waitFor();
			await page.locator(':focus').filter({ hasText: config.COMMITTEE_REPLY_TEXT }).waitFor();
			assertTarget(page, config.COMMITTEE_REPLY_ID);
		}

		console.log('Both members found and focused the exact reply beyond the latest 50.');
		assert.equal(await reply(memberPage).getByRole('button', { name: 'Mark as decision' }).count(), 0);
		assert.equal(await summary(memberPage).count(), 0);
		await reply(chairPage).getByRole('button', { name: 'Mark as decision' }).click();
		const form = reply(chairPage).getByRole('form', { name: 'Record decision' });
		await form.getByLabel('Owner (optional)').selectOption({ label: config.COMMITTEE_DECISION_OWNER });
		const dueDate = new Date(Date.now() + 14 * 24 * 60 * 60 * 1000).toISOString().slice(0, 10);
		await form.getByLabel('Due date (optional)').fill(dueDate);
		await form.getByRole('button', { name: 'Save decision', exact: true }).click();

		for (const page of [chairPage, memberPage]) {
			await summary(page).getByText(config.COMMITTEE_REPLY_TEXT, { exact: true }).waitFor();
			await summary(page).getByText(config.COMMITTEE_DECISION_OWNER, { exact: true }).waitFor();
			const dueValue = new Intl.DateTimeFormat(locale, {
				day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC',
			}).format(new Date(dueDate + 'T00:00:00Z'));
			await summary(page).getByText(dueValue, { exact: true }).waitFor();
		}

		console.log('Both open sessions saw the saved decision and follow-up date.');
		await memberPage.reload();
		await summary(memberPage).getByText(config.COMMITTEE_REPLY_TEXT, { exact: true }).waitFor();
		await summary(memberPage).getByRole('button', { name: 'Go to decision reply' }).click();
		await memberPage.locator(':focus').filter({ hasText: config.COMMITTEE_REPLY_TEXT }).waitFor();
		assertTarget(memberPage, config.COMMITTEE_REPLY_ID);
		assert.equal(await reply(memberPage).getByRole('button', { name: /decision/i }).count(), 0);
		console.log('Passed committee post and older reply search, exact message focus, chair save, live member summary and reload.');
	} finally {
		await browser.close();
	}
}

run().catch((error) => {
	console.error(error);
	process.exitCode = 1;
});
