import assert from 'node:assert/strict';
import test from 'node:test';
import { changeSelection } from '../src/composer-format.mjs';
import { createComposerState } from '../src/composer-state.mjs';
import * as mentions from '../src/attention-data.mjs';
import { formatMessage } from '../src/message-content.mjs';
test('select and unselect bold without losing the caret', () => {
	const bold = changeSelection('My agenda', 3, 9, 'bold');
	assert.deepEqual([bold.value, bold.start, bold.end], ['My **agenda**', 5, 11]);
	const plain = changeSelection(bold.value, bold.start, bold.end, 'bold');
	assert.deepEqual([plain.value, plain.start, plain.end], ['My agenda', 3, 9]);
});
test('a list applies to whole selected lines, leaving the next line intact', () => {
	assert.equal(changeSelection('one\ntwo\nthree', 1, 8, 'list').value, '- one\n- two\nthree');
	const empty = changeSelection('', 0, 0, 'list');
	assert.deepEqual([empty.value, empty.start, empty.end], ['- ', 2, 2]);
});
test('a named link replaces the selection and leaves the cursor after the URL', () => {
	const next = changeSelection('Open this file',5,9,'link',{label:'agenda',url:'https://example.org'});
	assert.equal(next.value,'Open [agenda](https://example.org) file');
	assert.equal(next.start,next.end);
	assert.equal(next.value.slice(next.end),' file');
});

test('a remounted view shares the active send and retries the same files exactly once', () => {
	const state = createComposerState();
	state.files.set('one', ['selected-file']);
	const first = state.begin('one', 'payload');
	assert.equal(state.begin('one','payload'), null);
	assert.deepEqual(state.files.get('one'), ['selected-file']);
	state.finish('one', first, false);
	const retry = state.begin('one','payload');
	assert.equal(retry.requestId, first.requestId);
	assert.equal(state.finish('one',first,true),false);
	assert.equal(state.finish('one',retry,true),true);
	assert.equal(state.files.has('one'),false);
});

const alex = { id: 'b0000000-0000-4000-8000-000000000001', display_name: 'Alex Cook' };
const otherAlex = { ...alex, id: 'b0000000-0000-4000-8000-000000000002' };
const token = (person) => '@[' + person.id + ']';

function formatDraft(root, value, start, end, command, link) {
	const result = changeSelection(value, start, end, command, link);
	mentions.applyMentionFormatting(root, 'thread', value, result.edits);
	return result;
}

test('adding and removing bold preserves the selected mention', () => {
	const root = {};
	const { value } = mentions.placeMention(root, 'thread', 'Hi @', { start: 3, end: 4 }, alex);
	const bold = formatDraft(root, value, 3, value.length - 1, 'bold');
	assert.equal(mentions.encodeMentions(root, bold.value, 'thread'), 'Hi **' + token(alex) + '** ');
	const plain = formatDraft(root, bold.value, bold.start, bold.end, 'bold');
	assert.equal(mentions.encodeMentions(root, plain.value, 'thread'), 'Hi ' + token(alex) + ' ');
});

test('adding and removing list markers keeps two identical names bound to their own identities', () => {
	const root = {};
	const first = mentions.placeMention(root, 'thread', '@\n@', { start: 0, end: 1 }, alex);
	const second = mentions.placeMention(root, 'thread', first.value, {
		start: first.value.length - 1, end: first.value.length,
	}, otherAlex);
	const list = formatDraft(root, second.value, 0, second.value.length, 'list');
	assert.equal(mentions.encodeMentions(root, list.value, 'thread'), '- ' + token(alex) + ' \n- ' + token(otherAlex) + ' ');
	const plain = formatDraft(root, list.value, list.start, list.end, 'list');
	assert.equal(mentions.encodeMentions(root, plain.value, 'thread'), token(alex) + ' \n' + token(otherAlex) + ' ');

	mentions.syncMentionDraft(root, 'thread', plain.value, { start: 0, end: alex.display_name.length + 1 });
	assert.equal(mentions.encodeMentions(root, plain.value, 'thread'), '@Alex Cook \n' + token(otherAlex) + ' ');
});

test('a link with an unchanged mention label retains its identity and displays it inside the link', () => {
	const root = {};
	const { value } = mentions.placeMention(root, 'thread', '  @', { start: 2, end: 3 }, alex);
	const info = { label: '@Alex Cook', url: 'https://example.com/agenda' };
	const named = formatDraft(root, value, 0, value.length, 'link', info);
	const encoded = mentions.encodeMentions(root, named.value, 'thread');
	assert.deepEqual(formatMessage(encoded), [
		{ type: 'link', href: info.url, children: [{ type: 'mention', id: alex.id }] },
	]);

	const otherRoot = {};
	mentions.placeMention(otherRoot, 'thread', '  @', { start: 2, end: 3 }, alex);
	const renamed = formatDraft(otherRoot, value, 0, value.length, 'link', { ...info, label: '@Alex' });
	assert.equal(mentions.encodeMentions(otherRoot, renamed.value, 'thread'), '[@Alex](https://example.com/agenda)');

	const retypedRoot = {};
	mentions.placeMention(retypedRoot, 'thread', '  @', { start: 2, end: 3 }, alex);
	const retyped = formatDraft(retypedRoot, value, 0, value.length, 'link', { ...info, preserveLabel: false });
	assert.equal(mentions.encodeMentions(retypedRoot, retyped.value, 'thread'), '[@Alex Cook](https://example.com/agenda)');
});

test('a named link preserves literal parentheses and existing percent escapes in its destination', () => {
	const next = changeSelection('Agenda', 0, 6, 'link', {
		label: 'Agenda',
		url: 'https://example.com/agenda)final?print=(yes)&part=%28draft%29',
	});
	assert.deepEqual(formatMessage(next.value), [{
		type: 'link',
		href: 'https://example.com/agenda%29final?print=%28yes%29&part=%28draft%29',
		children: ['Agenda'],
	}]);
});
