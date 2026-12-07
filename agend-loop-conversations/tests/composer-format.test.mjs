import assert from 'node:assert/strict';
import test from 'node:test';
import { changeSelection } from '../src/composer-format.mjs';
test('select and unselect bold without losing the caret', () => {
	const bold = changeSelection('My agenda', 3, 9, 'bold');
	assert.deepEqual(bold, {value:'My **agenda**', start:5, end:11});
	assert.deepEqual(changeSelection(bold.value,bold.start,bold.end,'bold'),{value:'My agenda',start:3,end:9});
});
test('a list applies to whole selected lines, leaving the next line intact', () => {
	assert.equal(changeSelection('one\ntwo\nthree', 1, 8, 'list').value, '- one\n- two\nthree');
	assert.deepEqual(changeSelection('',0,0,'list'),{value:'- ',start:2,end:2});
});
test('a named link replaces the selection and leaves the cursor after the URL', () => {
	const next = changeSelection('Open this file',5,9,'link',{label:'agenda',url:'https://example.org'});
	assert.equal(next.value,'Open [agenda](https://example.org) file');
	assert.equal(next.start,next.end);
	assert.equal(next.value.slice(next.end),' file');
});

import { createComposerState } from '../src/composer-state.mjs';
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
