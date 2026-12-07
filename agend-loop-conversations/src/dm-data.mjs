export const dmUuid = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;

export async function loadInbox(requestPage) {
	const conversations = new Map();
	const cursors = new Set();
	let cursor;
	let member;
	for (;;) {
		const page = await requestPage(cursor);
		if (cursor && page.member !== member) {
			throw Object.assign(new Error('The private inbox session changed.'), { status: 403 });
		}
		member = page.member;
		for (const row of page.conversations) {
			// A conversation can move between pages as replies arrive.
			if (!conversations.has(row.id)) conversations.set(row.id, row);
		}
		if (page.conversations.length < 50) break;
		const last = page.conversations.at(-1);
		const key = last.last_message_at + '/' + last.id;
		if (cursors.has(key)) throw new Error('The inbox page did not advance.');
		cursors.add(key);
		cursor = { beforeMessageAt: last.last_message_at, beforeConversationId: last.id };
	}
	return { conversations: [...conversations.values()], member };
}

export function compareMessages(left, right) {
	const timestamp = Date.parse(left.created_at) - Date.parse(right.created_at);
	// Gateway timestamps can have microseconds, which Date would truncate.
	const fraction = (value) => (value.match(/\.(\d+)/)?.[1] ?? '').padEnd(6, '0');
	return timestamp || fraction(left.created_at).localeCompare(fraction(right.created_at)) || left.id.localeCompare(right.id);
}

export function mergeMessages(rows, incoming) {
	const ordered = new Map(rows.map((row) => [row.id, row]));
	for (const row of incoming) ordered.set(row.id, row);
	return [...ordered.values()].sort(compareMessages);
}

export function sendAttempt(previous, content, generate = () => crypto.randomUUID()) {
	return previous?.content === content ? previous : { content, requestId: generate() };
}
