const React = window.wp.element;

// Keep the live region separate from history so prepending older rows stays quiet.
export function LiveAnnouncement({ rows, view, ready, quiet, member, privateName, replies }) {
	const previous = React.useRef();
	const [announcement, setAnnouncement] = React.useState(null);
	React.useEffect(() => {
		if (!ready) {
			previous.current = null;
			setAnnouncement(null);
			return;
		}
		const before = previous.current;
		previous.current = { view, seen: new Set(rows.map((row) => row.id)) };
		if (!before || before.view !== view) {
			setAnnouncement(null);
			return;
		}
		if (quiet || document.hidden || !rows.length) return;
		// Rows above the oldest known one are history, not new messages.
		const known = rows.findIndex((row) => before.seen.has(row.id));
		if (before.seen.size && known < 0) return;
		const incoming = rows
			.slice(known + 1)
			.filter((row) => !before.seen.has(row.id) && (row.author_id || row.sender_id) !== member);
		if (!incoming.length) return;
		const row = incoming.at(-1);
		const name = privateName || row.author?.display_name || 'a member';
		const kind = privateName ? 'private message' : replies ? 'reply' : 'post';
		const text = (row.content || 'Attachment')
			.replace(/@\[[0-9a-f-]{36}\]/gi, '@member')
			.slice(0, 240);
		setAnnouncement({
			id: row.id,
			text:
				incoming.length === 1
					? `New ${kind} from ${name}. ${text}`
					: `${incoming.length} new messages.`,
		});
	}, [rows, view, ready, quiet, member, privateName, replies]);
	return (
		<span className="loop-sr-announcement" role="status" aria-live="polite" aria-atomic="true">
			{announcement && <span key={announcement.id}>{announcement.text}</span>}
		</span>
	);
}
