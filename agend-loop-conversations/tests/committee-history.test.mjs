import assert from 'node:assert/strict';
import test from 'node:test';
import { committeeHistory } from '../src/committee-history.mjs';

function fixture(count) {
	const rows = Array.from({ length: count }, (_, i) => ({ id: i + 1 }));
	const fetch = async (mode, cursor, limit) => {
		const before = mode === 'before' || mode === 'latest';
		const matched = rows.filter(({ id }) => !cursor || (before ? id < cursor.id : mode === 'from' ? id >= cursor.id : id > cursor.id));
		return (before ? matched.reverse() : matched).slice(0, limit);
	};
	return { rows, fetch };
}

test('only offers earlier history when a 51st item exists', async () => {
	for (const count of [0, 1, 49, 50, 51, 100]) {
		const page = await committeeHistory(fixture(count).fetch);
		assert.equal(page.rows.length, Math.min(count, 50));
		assert.equal(page.hasEarlier, count > 50);
		assert.equal(page.hasNewer, false);
	}
});

test('reaches every item from an old link in both directions and can jump directly to latest', async () => {
	const { fetch, rows } = fixture(205);
	let page = await committeeHistory(fetch, rows[10]);
	assert.deepEqual(page.rows, rows.slice(10, 60));
	assert.ok(page.hasEarlier && page.hasNewer);
	const latest = await committeeHistory(fetch, rows[10], page, 'latest');
	assert.deepEqual(latest.rows, rows.slice(-50));
	page = await committeeHistory(fetch, null, page, 'earlier');
	assert.equal(page.hasEarlier, false);
	while (page.hasNewer) page = await committeeHistory(fetch, null, page, 'newer');
	assert.deepEqual(page.rows, rows);
});

test('refreshes expanded history across query limits, includes edits and deletions, and limits a live burst', async () => {
	const { fetch, rows } = fixture(1070);
	let page = await committeeHistory(fetch);
	while (page.hasEarlier) page = await committeeHistory(fetch, null, page, 'earlier');
	rows.splice(100, 1);
	rows[400] = { ...rows[400], content: 'edited' };
	rows.push(...Array.from({ length: 150 }, (_, i) => ({ id: 1071 + i })));
	page = await committeeHistory(fetch, null, page);
	assert.ok(page.hasNewer);
	assert.deepEqual(page.rows, rows.slice(0, 1120));
	page = await committeeHistory(fetch, null, page);
	assert.deepEqual(page.rows, rows.slice(0, 1120));
});

test('refreshing an older deep link keeps the reader in its window when another reply arrives', async () => {
	const { fetch, rows } = fixture(120);
	const page = await committeeHistory(fetch, rows[3]);
	rows.push({ id: 121 });
	assert.deepEqual(await committeeHistory(fetch, null, page), page);
});
