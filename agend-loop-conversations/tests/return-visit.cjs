const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const config = Object.fromEntries(
	[
		'DIRECTORY_URL',
		'LOOP_URL',
		'WP_SESSION',
		'LOOP_SESSION',
		'THREAD_TEXT',
	].map((name) => {
		const value = process.env[name];
		if (!value) throw new Error('Missing test fixture setting ' + name);
		return [name, value];
	})
);

async function verifyReturnVisit() {
	const browser = await chromium.launch({
		channel: process.env.CHROME_CHANNEL || 'chrome',
	});
	try {
		const reader = await browser.newContext({
			storageState: config.WP_SESSION,
			viewport: { width: 390, height: 844 },
		});
		const author = await browser.newContext({
			storageState: config.LOOP_SESSION,
		});
		const wp = await reader.newPage(),
			loop = await author.newPage();
		await Promise.all([
			wp.goto(config.DIRECTORY_URL),
			loop.goto(config.LOOP_URL),
		]);
		const card = wp
			.locator('[data-loop-directory] a')
			.filter({ hasText: process.env.COMMITTEE_NAME || 'Education Committee' });
		await card.waitFor();
		assert.doesNotMatch(
			await card.innerText(),
			/\d+ unread/,
			'Open the target channel as the reader in Loop before starting this test.'
		);
		const message = loop
			.locator('[data-test=loop-message]')
			.filter({ hasText: config.THREAD_TEXT });
		await message.hover();
		await message.locator('[data-test=reply-in-thread-button]').click();
		const composer = loop
			.locator('[data-test=thread-panel] [data-test=message-composer-textarea]')
			.last();
		const reply = 'Return visit check ' + Date.now();
		await composer.fill(reply);
		await composer.press('Enter');
		await wp
			.locator('[data-loop-directory] a')
			.filter({ hasText: '1 unread' })
			.waitFor();
		assert.equal(
			await wp
				.locator('[data-loop-menu] [data-loop-count]')
				.first()
				.textContent(),
			'1 unread'
		);
		await card.click();
		const widget = wp.locator('.agend-conversation');
		await widget.getByText(reply, { exact: true }).waitFor();
		await widget
			.getByText('New since your last visit', { exact: true })
			.waitFor();
		await widget.getByText(reply, { exact: true }).scrollIntoViewIfNeeded();
		await wp.waitForFunction(
			() => document.querySelector('[data-loop-menu] [data-loop-count]')?.hidden
		);
		assert.ok(
			await widget
				.getByLabel('Write a reply')
				.evaluate((el) => el === document.activeElement)
		);
		const row = widget.locator('article').filter({ hasText: reply });
		assert.equal(
			await row.getByRole('button', { name: '👍 reaction' }).count(),
			0
		);
		await row.getByRole('button', { name: 'Add reaction' }).click();
		await row.getByRole('button', { name: 'Choose 👍' }).click();
		await row.getByRole('button', { name: '👍 reaction' }).click();
		await row
			.getByRole('button', { name: '👍 reaction' })
			.waitFor({ state: 'hidden' });
		await reader.grantPermissions(['clipboard-read', 'clipboard-write'], {
			origin: new URL(config.DIRECTORY_URL).origin,
		});
		await widget.getByRole('button', { name: 'Copy thread link' }).click();
		const url = await wp.evaluate(() => navigator.clipboard.readText());
		assert.equal(new URL(url).origin, new URL(config.DIRECTORY_URL).origin);
		const guest = await browser.newPage();
		await guest.goto(url);
		await guest.getByText('Sign in to join this conversation').click();
		const destination = await guest
			.locator('input[name=redirect_to]')
			.inputValue();
		assert.equal(
			new URL(destination).searchParams.get('loop_thread'),
			new URL(url).searchParams.get('loop_thread')
		);
		console.log(
			'Passed unread navigation, shared receipt, compact reactions and sign-in return URL.'
		);
	} finally {
		await browser.close();
	}
}

verifyReturnVisit().catch((error) => {
	console.error(error);
	process.exitCode = 1;
});
