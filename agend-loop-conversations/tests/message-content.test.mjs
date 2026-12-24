import assert from 'node:assert/strict';
import test from 'node:test';

import { formatMessage } from '../src/message-content.mjs';

test('preserves newlines and emoji while formatting Markdown bold and links', () => {
	assert.deepEqual(
		formatMessage('Hi 👋\n**Agenda** and __notes__\n[Read more](https://example.org/agenda)'),
		[
			'Hi 👋\n',
			{ type: 'strong', children: ['Agenda'] },
			' and ',
			{ type: 'strong', children: ['notes'] },
			'\n',
			{ type: 'link', href: 'https://example.org/agenda', children: ['Read more'] },
		]
	);
});

test('links plain URLs and leaves surrounding punctuation in the message', () => {
	assert.deepEqual(
		formatMessage('See (https://example.org/wiki/Plan_(2026)), or http://example.net/?a=1&b=2.'),
		[
			'See (',
			{
				type: 'link',
				href: 'https://example.org/wiki/Plan_(2026)',
				children: ['https://example.org/wiki/Plan_(2026)'],
			},
			'), or ',
			{
				type: 'link',
				href: 'http://example.net/?a=1&b=2',
				children: ['http://example.net/?a=1&b=2'],
			},
			'.',
		]
	);
});

test('can bold a link or bold words in a link label', () => {
	assert.deepEqual(formatMessage('**[Agenda](https://example.org)**'), [
		{
			type: 'strong',
			children: [{ type: 'link', href: 'https://example.org', children: ['Agenda'] }],
		},
	]);
	assert.deepEqual(formatMessage('[**Agenda**](https://example.org/wiki/Plan_(2026))'), [
		{
			type: 'link',
			href: 'https://example.org/wiki/Plan_(2026)',
			children: [{ type: 'strong', children: ['Agenda'] }],
		},
	]);
});

test('keeps HTML, disallowed targets and malformed web URLs as text', () => {
	const message = '<img src=x onerror=alert(1)> [click](javascript:alert(1)) [click](//example.org) [click](data:text/html,hi) https://.';
	assert.deepEqual(formatMessage(message), [message]);
});

test('does not nest links inside a URL label or link URLs inside raw HTML tags', () => {
	const html = '<a href="https://example.com/">Click</a>';
	assert.deepEqual(formatMessage(html), [html]);
	assert.deepEqual(formatMessage('[https://example.com](https://example.org)'), [
		{ type: 'link', href: 'https://example.org', children: ['https://example.com'] },
	]);
});
