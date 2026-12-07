export const dmUuid = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;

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
