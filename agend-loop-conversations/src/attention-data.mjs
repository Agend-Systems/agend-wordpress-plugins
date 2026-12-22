const mentionToken = /@\[([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})\]/gi;
const drafts = new WeakMap();

export function nativeMentionIds(value) {
	return [...new Set([...value.matchAll(mentionToken)].map((match) => match[1].toLowerCase()))];
}

export function mentionQuery(value, caret) {
	const tail = value.slice(0, caret);
	const match = tail.match(/(?:^|[\s(])@([^@\[\]\r\n]{0,60})$/u);
	if (!match) return null;
	return { start: caret - match[1].length - 1, end: caret, text: match[1].trim() };
}

function getDraft(root, key) {
	let entries = drafts.get(root);
	if (!entries) drafts.set(root, entries = new Map());
	if (!entries.has(key)) entries.set(key, { value: '', ranges: [] });
	return entries.get(key);
}

export function syncMentionDraft(root, key, value, selection) {
	const draft = getDraft(root, key);
	if (!draft.ranges.length || (draft.value === value && !selection)) {
		draft.value = value;
		return draft;
	}
	const previous = draft.value;
	let start = 0;
	while (start < (selection?.start ?? previous.length) && start < value.length &&
		previous[start] === value[start]) start++;
	let end = previous.length;
	let nextEnd = value.length;
	while (end > Math.max(start, selection?.end ?? 0) && nextEnd > start &&
		previous[end - 1] === value[nextEnd - 1]) {
		end--;
		nextEnd--;
	}
	const shift = nextEnd - end;
	draft.ranges = draft.ranges.flatMap((range) => {
		if (range.end <= start) return [range];
		if (range.start >= end) return [{ ...range, start: range.start + shift, end: range.end + shift }];
		return [];
	});
	draft.value = value;
	return draft;
}

export function applyMentionFormatting(root, key, value, edits) {
	syncMentionDraft(root, key, value);
	// Offsets refer to the original draft. Applying from the end keeps earlier offsets valid.
	for (const edit of [...edits].reverse()) {
		value = value.slice(0, edit.start) + edit.text + value.slice(edit.end);
		syncMentionDraft(root, key, value, edit);
	}
}

export function placeMention(root, key, value, { start, end }, person) {
	const text = '@' + person.display_name;
	const next = value.slice(0, start) + text + ' ' + value.slice(end);
	const draft = syncMentionDraft(root, key, next, { start, end });
	draft.ranges.push({ id: person.id, start, end: start + text.length });
	return { value: next, caret: start + text.length + 1 };
}

export function encodeMentions(root, value, key = 'channel') {
	const draft = syncMentionDraft(root, key, value);
	const plain = (content) => content.replace(mentionToken, '@ [$1]');
	let index = 0;
	const tokens = [...draft.ranges].sort((a, b) => a.start - b.start);
	const parts = tokens.map(({ id, start, end }) => {
		const preceding = plain(value.slice(index, start));
		index = end;
		return preceding + '@[' + id + ']';
	});
	return parts.join('') + plain(value.slice(index));
}

export function clearMentionDraft(root, key, value) {
	const entries = drafts.get(root);
	if (entries?.get(key)?.value === value) entries.delete(key);
}

export function attentionMessageUrl(base, row) {
	const url = new URL(base);
	if (!['http:', 'https:'].includes(url.protocol)) return null;
	url.searchParams.set('loop_channel', row.channel_id);
	url.searchParams.set('loop_thread', row.thread_id);
	url.searchParams.set('loop_message', row.message_id);
	return url.href;
}
