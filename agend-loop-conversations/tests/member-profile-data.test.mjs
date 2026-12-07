import assert from 'node:assert/strict';
import test from 'node:test';

import {
	displayName,
	hideEmailDisplayNames,
	readProfileEnrichment,
	readProfilePhoto,
} from '../src/profile-data.mjs';

const project = 'https://project.supabase.example';
const authorId = '9a024f69-dd20-4240-8936-c3662d067a62';
const channelId = 'fe9d90db-7ead-4028-b3be-7198e27e36a9';
const messageId = '60bfab5b-bf56-438f-9eb0-d00761557b2f';
const photo = `${project}/storage/v1/object/public/account_image/${authorId}`;

function photoQuery(result) {
	const calls = [];
	const db = {
		maybeSingle: async () => {
			if (result instanceof Error) throw result;
			return result;
		},
	};
	for (const method of ['from', 'select', 'eq', 'filter', 'abortSignal']) {
		db[method] = (...args) => {
			calls.push([method, ...args]);
			return db;
		};
	}
	return { db, calls };
}

test('limits photo selection to the named author of a visible channel message and the canonical uploaded photo', async () => {
	const { db, calls } = photoQuery({ data: { author: { avatar_url: photo } } });
	const signal = new AbortController().signal;
	assert.equal(
		await readProfilePhoto(db, project, channelId, authorId, messageId, signal),
		photo
	);
	assert.deepEqual(calls.slice(0, 6), [
		['from', 'messages'],
		['select', 'author:users!messages_author_id_fkey!inner(avatar_url)'],
		['eq', 'id', messageId],
		['eq', 'channel_id', channelId],
		['eq', 'author_id', authorId],
		['eq', 'is_deleted', false],
	]);
	const [method, column, operator, pattern] = calls[6];
	assert.deepEqual(
		[method, column, operator],
		['filter', 'author.avatar_url', 'match']
	);
	const photoUrl = new RegExp(pattern);
	assert.match(photo, photoUrl);
	assert.match(`${photo}?v=qwertyuiop-_1234`, photoUrl);
	assert.doesNotMatch(
		photo.replace('project.supabase', 'projectxsupabase'),
		photoUrl
	);
	assert.doesNotMatch(`${photo}?token=secret`, photoUrl);
	assert.deepEqual(calls[7], ['abortSignal', signal]);
});

test('requests enrichment by concrete message and accepts only badge labels and a safe directory link', async () => {
	const signal = new AbortController().signal;
	const result = await readProfileEnrichment(
		async (body, requestSignal) => {
			assert.deepEqual(body, { message: messageId });
			assert.equal(requestSignal, signal);
			return {
				badges: [' Sample badge ', 'Sample badge', '', 42],
				directoryUrl: 'https://directory.example/organisation/named-directory/listing/member',
			};
		},
		messageId,
		signal
	);
	assert.deepEqual(result, {
		badges: ['Sample badge'],
		directoryUrl: 'https://directory.example/organisation/named-directory/listing/member',
	});
});

test('treats enrichment failures and cancellation as missing details', async () => {
	const empty = { badges: [], directoryUrl: null };
	const request = async () => {
		throw new Error('Offline');
	};
	assert.deepEqual(await readProfileEnrichment(request, messageId), empty);
	for (const directoryUrl of [
		'javascript:alert(1)',
		'http://directory.example/organisation/directory/listing/member',
		'https://reader:password@directory.example/organisation/directory/listing/member',
	]) {
		assert.deepEqual(
			await readProfileEnrichment(async () => ({ directoryUrl }), messageId),
			empty
		);
	}
	const controller = new AbortController();
	assert.deepEqual(
		await readProfileEnrichment(
			async () => {
				controller.abort();
				return { badges: ['Stale badge'] };
			},
			messageId,
			controller.signal
		),
		empty
	);
});

test('rejects returned avatar URLs outside the allowed storage object and cache marker', async () => {
	const versionedPhoto = `${photo}?v=qwertyuiop-_1234`;
	const { db } = photoQuery({ data: { author: { avatar_url: versionedPhoto } } });
	assert.equal(
		await readProfilePhoto(db, project, channelId, authorId, messageId),
		versionedPhoto
	);
	for (const avatar_url of [
		photo.replace('https://', 'http://'),
		photo.replace('https://', 'https://reader:password@'),
		photo.replace('project.supabase.example', 'third-party.example'),
		photo.replace(authorId, channelId),
		photo.replace('/public/', '/sign/'),
		photo + '#fragment',
		photo + '\n',
		versionedPhoto + '&token=secret',
		photo + '?v=short',
		'javascript:alert(0)',
	]) {
		const { db } = photoQuery({ data: { author: { avatar_url } } });
		assert.equal(
			await readProfilePhoto(db, project, channelId, authorId, messageId),
			null
		);
	}
});

test('treats missing, denied, and failed optional photo requests as missing details', async () => {
	for (const response of [
		{ data: null },
		{ data: { author: null } },
		{ data: { author: { avatar_url: photo } }, error: { code: '42501' } },
		new Error('Offline'),
	]) {
		const { db } = photoQuery(response);
		assert.equal(
			await readProfilePhoto(db, project, channelId, authorId, messageId),
			null
		);
	}
	const { db, calls } = photoQuery({ data: null });
	assert.equal(
		await readProfilePhoto(
			db,
			project.replace('https:', 'http:'),
			channelId,
			authorId,
			messageId
		),
		null
	);
	assert.equal(
		await readProfilePhoto(db, project, channelId, 'malformed author', messageId),
		null
	);
	assert.deepEqual(calls, []);
});

test('withholds email-shaped author labels while preserving names and username formatting', () => {
	const calls = [];
	const query = {
		not: (...args) => {
			calls.push(args);
			return query;
		},
	};
	assert.equal(hideEmailDisplayNames(query), query);
	assert.deepEqual(calls, [
		['author.display_name', 'match', '[^[:space:]<>@]+@[^[:space:]<>@]+'],
	]);
	assert.equal(displayName(null), null);
	assert.equal(displayName({ display_name: '  ' }), null);
	assert.equal(
		displayName({ display_name: 'Sample Member <sample@example.org>' }),
		null
	);
	assert.equal(displayName({ display_name: 'emma+committee@example.org' }), null);
	assert.equal(displayName({ display_name: '  Sample Member  ' }), 'Sample Member');
	assert.equal(displayName({ display_name: 'sample_member' }), 'Sample Member');
});
