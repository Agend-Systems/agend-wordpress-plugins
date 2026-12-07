const assert = require('node:assert/strict');
const { chromium } = require('playwright');

// Use an existing thread with replies by a different author. Session paths
// refer to Playwright storage states for a committee member and non-member.
const {
	COMMITTEE_URL,
	WP_SESSION,
	DENIED_WP_SESSION,
	PROFILE_AUTHOR: author,
	PROFILE_REPLY_AUTHOR: replyAuthor,
	PROFILE_ROLE: profileRole,
} = process.env;
const profileButtonName = (name) => 'View profile for ' + name;
const sessionEndpoint = /\/agend-loop\/v1\/channels\/[a-f0-9-]+\/session\/?$/;
const signInLabel = 'Sign in to join this conversation';
const deniedText = 'This conversation is available to committee members.';

class CommitteePage {
	constructor(page) {
		this.page = page;
		this.conversation = page.getByRole('region', {
			name: 'Committee conversation',
		});
	}

	async open() {
		await this.page.goto(COMMITTEE_URL);
	}

	async openChannel() {
		const message = this.conversation.getByRole('textbox', {
			name: 'Write a message',
		});
		const back = this.conversation.getByRole('button', { name: '← Channel' });
		await message.or(back).waitFor();
		if (await back.isVisible()) await back.click();
		await message.waitFor();
	}

	profileButton(scope, name) {
		return scope.getByRole('button', {
			name: profileButtonName(name),
			exact: true,
		});
	}

	profile(name) {
		return this.page.getByRole('dialog', { name, exact: true });
	}

	async checkProfile(trigger, name, activationKey, expectedRole) {
		const profile = this.profile(name);
		await trigger.focus();
		await trigger.press(activationKey);
		await profile.waitFor();
		await profile.getByText(name, { exact: true }).waitFor();
		if (expectedRole)
			await profile.getByText(expectedRole, { exact: true }).waitFor();
		assert.doesNotMatch(
			await profile.innerText(),
			/\b[^\s@]+@[^\s@]+\b/,
			'Private contact details should stay out of the profile'
		);
		const bounds = await profile.boundingBox();
		const viewport = this.page.viewportSize();
		assert.ok(
			bounds &&
				bounds.x >= 0 &&
				bounds.y >= 0 &&
				bounds.x + bounds.width <= viewport.width &&
				bounds.y + bounds.height <= viewport.height,
			'The entire profile should fit within the phone viewport'
		);
		const close = profile.getByRole('button', { name: 'Close profile' });
		await close.waitFor();
		assert.ok(
			await close.evaluate((element) => element === document.activeElement),
			'Focus should move into the profile'
		);
		await close.press('Escape');
		await profile.waitFor({ state: 'hidden' });
		assert.ok(
			await trigger.evaluate((element) => element === document.activeElement),
			'Escape should return focus to the author'
		);
	}

	async verifyMemberJourney() {
		await this.page.clock.install();
		await this.open();
		await this.openChannel();
		assert.notEqual(replyAuthor, author, 'Use a reply from a different author.');
		const repliesButton = this.page.getByRole('button', {
			name: /^\d+ repl(?:y|ies)$/i,
		});
		const post = this.conversation
			.getByRole('article', { name: author, exact: true })
			.filter({ has: this.profileButton(this.page, author) })
			.filter({ has: repliesButton })
			.first();
		await this.checkProfile(
			this.profileButton(post, author),
			author,
			'Enter',
			profileRole
		);

		await post.getByRole('button', { name: /^\d+ repl(?:y|ies)$/i }).click();
		const reply = this.conversation.getByRole('textbox', {
			name: 'Write a reply',
		});
		const draft = 'Unsent member profile regression draft';
		await reply.fill(draft);
		await this.checkProfile(
			this.profileButton(this.conversation, author).first(),
			author,
			'Enter'
		);
		const replyRow = this.conversation
			.getByRole('article', { name: replyAuthor, exact: true })
			.filter({ has: this.profileButton(this.page, replyAuthor) })
			.first();
		const replyTrigger = this.profileButton(replyRow, replyAuthor);
		await this.checkProfile(replyTrigger, replyAuthor, 'Space');
		assert.equal(await reply.inputValue(), draft);
		console.log('Passed channel, thread starter and distinct reply profiles, keyboard focus and draft retention.');

		await replyTrigger.press('Enter');
		const openProfile = this.profile(replyAuthor);
		await openProfile.waitFor();
		await this.page.route(sessionEndpoint, (route) =>
			route.fulfill({
				status: 403,
				json: { code: 'community_access', message: deniedText },
			})
		);
		const denial = this.page.waitForResponse((response) =>
			sessionEndpoint.test(new URL(response.url()).pathname)
		);
		// Expire the browser's token and let its scheduled access check renew it.
		await this.page.clock.fastForward('01:00:01');
		assert.equal((await denial).status(), 403);
		await this.page.getByText(deniedText, { exact: true }).waitFor();
		await openProfile.waitFor({ state: 'detached' });
		assert.equal(await this.conversation.count(), 0);
		console.log('Passed open-profile cleanup after an injected session revalidation 403.');
	}

	async verifyNoAccess(storageState) {
		await this.open();
		if (storageState) {
			await this.page.getByText(deniedText, { exact: true }).waitFor();
		} else {
			await this.page.getByRole('link', { name: signInLabel }).waitFor();
		}
		assert.equal(await this.conversation.count(), 0);
		assert.equal(
			await this.page.getByRole('button', { name: /^View profile for / }).count(),
			0
		);
		assert.equal(await this.profile(author).count(), 0);
		assert.equal(await this.profile(replyAuthor).count(), 0);
	}
}

async function verifyMemberProfile() {
	if (!COMMITTEE_URL || !WP_SESSION || !author || !replyAuthor) {
		throw new Error(
			'Set COMMITTEE_URL, WP_SESSION, PROFILE_AUTHOR and PROFILE_REPLY_AUTHOR.'
		);
	}
	const browser = await chromium.launch({
		channel: process.env.CHROME_CHANNEL || 'chrome',
	});
	try {
		const member = await browser.newPage({
			storageState: WP_SESSION,
			viewport: { width: 390, height: 844 },
		});
		await new CommitteePage(member).verifyMemberJourney();

		const guest = await browser.newPage();
		await new CommitteePage(guest).verifyNoAccess();
		console.log('Passed signed-out isolation.');

		if (DENIED_WP_SESSION) {
			const denied = await browser.newPage({ storageState: DENIED_WP_SESSION });
			await new CommitteePage(denied).verifyNoAccess(DENIED_WP_SESSION);
			console.log('Passed signed-in non-member isolation.');
		}
	} finally {
		await browser.close();
	}
}

verifyMemberProfile().catch((error) => {
	console.error(error);
	process.exitCode = 1;
});
