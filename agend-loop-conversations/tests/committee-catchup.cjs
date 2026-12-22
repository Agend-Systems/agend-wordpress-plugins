const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const directory = process.env.DIRECTORY_URL;
const storageState = process.env.WP_MEMBER_STATE;
const followedReply = process.env.WP_FOLLOWED_REPLY_ID || 'eda15908-0000-4000-8000-000000000004';
const decisionReply = process.env.WP_DECISION_REPLY_ID || 'eda15907-0000-4000-8000-000000000002';

function catchup(page) {
	return page.getByRole('region', { name: 'Since your last visit' });
}

function followButton(page, follows) {
	return page.getByRole('button', { name: follows ? 'Unfollow thread' : 'Follow thread', exact: true });
}

function messageLink(section, sectionName, messageId) {
	return section.getByRole('region', { name: sectionName }).locator('a[href*="loop_message=' + messageId + '"]');
}

async function visitRange(section) {
	return section.locator('.loop-catchup-dates time').evaluateAll((times) => times.map((time) => time.dateTime));
}

(async () => {
	assert.ok(directory && storageState, 'Set DIRECTORY_URL and WP_MEMBER_STATE to the local WDAA fixture.');
	const browser = await chromium.launch({ channel: process.env.CHROME_CHANNEL, headless: true });
	try {
		const first = await browser.newContext({ storageState });
		const second = await browser.newContext({ storageState, viewport: { width: 390, height: 840 } });
		for (const context of [first, second]) {
			// Keep unrelated cart and inbox previews out of the shared local gateway quota.
			await context.route(/\/wp-json\/(?:agend-apps\/v1\/cart(?:[/?]|$)|agend-loop\/v1\/dms\/)/,
				(route) => route.abort());
		}
		const desktop = await first.newPage();
		const mobile = await second.newPage();
		const errors = [];
		for (const page of [desktop, mobile]) page.on('pageerror', (error) => errors.push(error.message));

		await desktop.goto(directory);
		const action = messageLink(catchup(desktop), 'Actions assigned to me', decisionReply);
		await action.waitFor();
		await messageLink(catchup(desktop), 'Decisions', decisionReply).waitFor();
		const range = await visitRange(catchup(desktop));
		assert.equal(range.length, 2);
		await mobile.goto(directory);
		const followed = messageLink(catchup(mobile), 'Replies in followed threads', followedReply);
		await followed.waitFor();
		assert.deepEqual(await visitRange(catchup(mobile)), range, 'a fresh browser context shares the server visit window');
		const initialUrl = await action.getAttribute('href');

		await followed.click();
		await mobile.locator('[data-highlighted][data-message="' + followedReply + '"]').waitFor();
		await mobile.getByRole('button', { name: 'Unmute thread', exact: true }).waitFor();
		await followButton(mobile, true).waitFor();
		await action.click();
		await desktop.locator('[data-highlighted][data-message="' + decisionReply + '"]').waitFor();

		const unfollowed = followButton(desktop, false);
		const following = followButton(desktop, true);
		await unfollowed.or(following).waitFor();
		const wasFollowing = await following.isVisible();
		try {
			await followButton(desktop, wasFollowing).click();
			await followButton(desktop, !wasFollowing).waitFor();
			await mobile.goto(initialUrl);
			await followButton(mobile, !wasFollowing).waitFor();
		} finally {
			const changed = followButton(desktop, !wasFollowing);
			if (await changed.isVisible()) {
				await changed.click();
				await followButton(desktop, wasFollowing).waitFor();
			}
		}
		await desktop.goto(directory);
		await messageLink(catchup(desktop), 'Actions assigned to me', decisionReply).waitFor();
		assert.deepEqual(await visitRange(catchup(desktop)), range, 'opening exact messages leaves the visit window intact');
		assert.deepEqual(errors, []);
		console.log('WordPress catch-up, exact reply and decision targets, and shared visit and follow state passed.');
	} finally {
		await browser.close();
	}
})().catch((error) => { console.error(error); process.exitCode = 1; });
