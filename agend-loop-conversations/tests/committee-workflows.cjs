const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const committee = process.env.COMMITTEE_URL;
const directory = process.env.DIRECTORY_URL;
const recipientName = process.env.RECIPIENT_NAME;
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jV9kAAAAASUVORK5CYII=', 'base64');
const pdf = Buffer.from('%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n');
const unique = 'agenda' + Date.now();
const fileName = unique + '.pdf';

(async () => {
	const browser = await chromium.launch();
	try {
		const author = await browser.newContext({ storageState: process.env.AUTHOR_STATE });
		const recipient = await browser.newContext({ storageState: process.env.READER_STATE, viewport: { width: 390, height: 844 } });
		const page = await author.newPage(), other = await recipient.newPage();
		const errors = [];
		for (const tab of [page, other]) tab.on('pageerror', (error) => errors.push(error.message));
		await Promise.all([page.goto(committee),other.goto(directory)]);
		const region = page.getByRole('region', {name:'Committee conversation'});
		const channel = region.getByRole('button',{name:'← Channel',exact:true});
		const post = region.getByRole('textbox',{name:'Write a message'});
		await post.or(channel).waitFor();
		if (await channel.isVisible()) await channel.click();
		await post.fill(unique);
		await post.press('ControlOrMeta+a');
		await region.getByRole('button',{name:'Bold',exact:true}).click();
		assert.equal(await post.inputValue(), '**' + unique + '**');
		await post.evaluate((el) => el.setSelectionRange(el.value.length, el.value.length));
		await post.press('Enter');
		await post.pressSequentially('Paper');
		await region.getByRole('button',{name:'Bulleted list'}).click();
		await post.evaluate((el) => el.setSelectionRange(el.value.length, el.value.length));
		await post.press('Enter');
		await post.pressSequentially('https://example.org/agenda');
		await post.evaluate((el) => el.setSelectionRange(el.value.length, el.value.length));
		await post.press('Enter');
		await post.pressSequentially('@' + recipientName.split(' ')[0]);
		await region.getByRole('button',{name:recipientName,exact:true}).click();
		await region.locator('input[type=file]').setInputFiles([
			{name:fileName,mimeType:'application/pdf',buffer:pdf},
			{name:unique+'.png',mimeType:'image/png',buffer:png},
		]);
		await region.getByRole('button',{name:'Send',exact:true}).click();
		const saved = region.locator('article').filter({has:page.getByRole('button',{name:'Download '+fileName})});
		await saved.waitFor({timeout:45000});
		assert.equal(await saved.locator('strong').filter({hasText:unique}).innerText(),unique);
		assert.equal(await saved.getByRole('listitem').filter({hasText:'Paper'}).innerText(),'Paper');
		assert.equal(await saved.getByRole('link',{name:'https://example.org/agenda'}).getAttribute('href'),'https://example.org/agenda');
		const postId = await saved.getAttribute('data-message');
		console.log('Author posted a formatted update with an image, PDF and member mention.');
		await other.getByText('Committee notifications',{exact:false}).first().click();
		const notification = other.locator('details a[href*="loop_message='+postId+'"]');
		await notification.waitFor({timeout:45000});
		await notification.click();
		const focused = other.locator('[data-highlighted][data-message="'+postId+'"]');
		await focused.waitFor();
		await focused.getByText('@'+recipientName,{exact:false}).first().waitFor();
		await focused.locator('img').waitFor();
		assert.equal(await focused.locator('img').evaluateAll(async (imgs) => {
			for (const img of imgs) await img.decode();
			return imgs.length;
		}), 1);
		const downloadEvent=other.waitForEvent('download');
		await focused.getByRole('button',{name:'Download '+fileName}).click();
		assert.equal((await downloadEvent).suggestedFilename(),fileName);
		console.log('Recipient opened the exact notification, previewed the image and downloaded the private PDF.');
		const search=other.getByRole('search',{name:'Search this committee'});
		await search.getByRole('searchbox').fill(fileName);
		await search.getByRole('button',{name:'Search',exact:true}).click();
		await other.getByRole('list',{name:'Committee search results'}).getByRole('button',{name:'File '+fileName}).click();
		assert.equal(new URL(other.url()).searchParams.get('loop_message'),postId);
		const reply=other.getByRole('textbox',{name:'Write a reply'});
		await reply.fill('Reviewed '+unique);
		await other.getByRole('button',{name:'Send',exact:true}).click();
		await other.locator('article').getByText('Reviewed '+unique,{exact:true}).waitFor();
		await page.goto(directory);
		await page.getByText('Committee notifications',{exact:false}).first().click();
		const replyLink=page.locator('details a[href*="loop_thread='+postId+'"]').first();
		await replyLink.waitFor();
		await replyLink.click();
		await page.locator('[data-highlighted]').getByText('Reviewed '+unique,{exact:true}).waitFor();
		await page.getByRole('button',{name:'Mute thread',exact:true}).click();
		await page.reload();
		await page.getByRole('button',{name:'Unmute thread',exact:true}).waitFor();
		assert.deepEqual(errors,[]);
		console.log('File search, reply notification, exact reply and saved mute passed.');
	} finally { await browser.close(); }
})().catch((error) => { console.error(error.message); process.exitCode=1; });
