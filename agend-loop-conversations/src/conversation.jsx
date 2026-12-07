import { connect } from './live';
const React = window.wp.element;
const { useState, useRef, useEffect, useLayoutEffect } = React;
const likes = ['👍', '❤️', '🎉'];
const time = new Intl.DateTimeFormat(undefined, {
	day: 'numeric',
	month: 'short',
	hour: 'numeric',
	minute: '2-digit',
});

function Conversation({ root }) {
	const [data, setData] = useState(null),
		[status, setStatus] = useState('Connecting…');
	const [attempt, retry] = useState(0);
	const [notice, setNotice] = useState(''),
		[refused, setRefused] = useState(false);
	const [thread, setThread] = useState(null),
		[drafts, setDrafts] = useState({});
	const [busy, setBusy] = useState(false),
		[newItems, setNewItems] = useState(false);
	const [pending, setPending] = useState({});
	const api = useRef(),
		refresh = useRef(),
		threadRef = useRef(null),
		list = useRef(),
		composer = useRef(null),
		pinned = useRef(true);
	const positions = useRef(new Map()),
		previous = useRef({ key: null, last: null }),
		writing = useRef(false),
		changing = useRef(new Set());
	const key = thread?.id || 'channel',
		draft = drafts[key] || '';
	useEffect(() => {
		let active = true,
			ready = false,
			fetching = false,
			again = false,
			timer;
		const refuse = () => {
			if (!active) return;
			ready = false;
			setRefused(true);
			setData(null);
			setThread(null);
			setDrafts({});
			client.close();
		};
		const update = async () => {
			if (!active || !ready) return;
			if (fetching) {
				again = true;
				return;
			}
			fetching = true;
			const parent = threadRef.current;
			try {
				const result = await client.snapshot(parent);
				if (active && ready && parent === threadRef.current) {
					if (parent && !result.parent) {
						threadRef.current = null;
						setThread(null);
						setData(null);
						setNewItems(false);
						setDrafts((old) => {
							const next = { ...old };
							delete next[parent];
							return next;
						});
						again = true;
						return;
					}
					if (parent) setThread(result.parent);
					setData({ ...result, key: parent || 'channel' });
					setNotice('');
				}
			} catch (err) {
				if (active) {
					if (err.status === 403) refuse();
					else setNotice(err.message);
				}
			} finally {
				fetching = false;
				if (again) {
					again = false;
					schedule();
				}
			}
		};
		const schedule = () => {
			if (active) {
				clearTimeout(timer);
				timer = setTimeout(update, 60);
			}
		};
		const client = connect(
			root,
			schedule,
			(s) => active && setStatus(s),
			refuse
		);
		api.current = client;
		refresh.current = update;
		client
			.open()
			.then(() => {
				if (active) {
					ready = true;
					update();
				}
			})
			.catch((e) => {
				if (active && e.status !== 403) setNotice(e.message);
			});
		const wake = () => {
			if (!document.hidden) schedule();
		};
		window.addEventListener('online', wake);
		document.addEventListener('visibilitychange', wake);
		// Recheck access even during a quiet channel when a revocation broadcast is missed.
		const check = setInterval(wake, 60000);
		return () => {
			active = false;
			clearTimeout(timer);
			clearInterval(check);
			client.close();
			window.removeEventListener('online', wake);
			document.removeEventListener('visibilitychange', wake);
		};
	}, [root, attempt]);
	const loaded = Boolean(data);
	useLayoutEffect(() => {
		const field = composer.current;
		if (!loaded || !field) return;
		if (
			document.activeElement !== document.body &&
			!root.contains(document.activeElement)
		)
			return;
		field.focus({ preventScroll: true });
		field.setSelectionRange(field.value.length, field.value.length);
	}, [key, loaded, root]);
	useLayoutEffect(() => {
		if (!list.current || !data || data.key !== key) return;
		const last = data.rows.at(-1)?.id,
			prev = previous.current;
		if (prev.key !== key) {
			list.current.scrollTop =
				positions.current.get(key) ?? list.current.scrollHeight;
			pinned.current =
				list.current.scrollHeight -
					list.current.scrollTop -
					list.current.clientHeight <
				60;
		} else if (pinned.current)
			list.current.scrollTop = list.current.scrollHeight;
		else if (prev.last !== last) setNewItems(true);
		previous.current = { key, last };
	}, [data, key]);
	function select(row) {
		if (list.current) positions.current.set(key, list.current.scrollTop);
		threadRef.current = row?.id || null;
		setThread(row);
		setNewItems(false);
		pinned.current = true;
		refresh.current();
	}
	async function send(e) {
		e.preventDefault();
		if (writing.current || !draft.trim()) return;
		writing.current = true;
		setBusy(true);
		try {
			await api.current.post(draft.trim(), threadRef.current);
			setDrafts((old) => (old[key] === draft ? { ...old, [key]: '' } : old));
			await refresh.current();
		} catch (e) {
			setNotice(e.message);
		} finally {
			writing.current = false;
			setBusy(false);
		}
	}
	async function react(row, emoji, enabled) {
		const id = row.id + emoji;
		if (changing.current.has(id)) return;
		changing.current.add(id);
		setPending((old) => ({ ...old, [id]: enabled }));
		try {
			await api.current.react(row, emoji, enabled);
			await refresh.current();
		} catch (e) {
			setNotice(e.message);
		} finally {
			changing.current.delete(id);
			setPending((old) => {
				const next = { ...old };
				delete next[id];
				return next;
			});
		}
	}
	if (refused)
		return (
			<p role="status">This conversation is available to committee members.</p>
		);
	const rows = data?.key === key ? data.rows : [];
	return (
		<section aria-label="Committee conversation">
			<header>
				<div>
					{thread && (
						<button type="button" className="back" onClick={() => select(null)}>
							← Channel
						</button>
					)}
					<h2>
						{thread ? 'Thread' : data?.channel.name || 'Committee conversation'}
					</h2>
				</div>
				<small>{status}</small>
			</header>
			{thread && <blockquote>{thread.content}</blockquote>}
			<div
				className="messages"
				ref={list}
				onScroll={() => {
					const n = list.current;
					pinned.current = n.scrollHeight - n.scrollTop - n.clientHeight < 60;
					if (pinned.current) setNewItems(false);
				}}
			>
				{rows.map((row) => (
					<article key={row.id} data-message={row.id}>
						<div className="byline">
							<span className="initial" aria-hidden="true">
								{(row.author?.display_name || 'M')
									.split(/[ ._-]+/)
									.slice(0, 2)
									.map((part) => part[0])
									.join('')
									.toUpperCase()}
							</span>
							<strong>{row.author?.display_name || 'Member'}</strong>
							<time dateTime={row.created_at}>
								{time.format(new Date(row.created_at))}
							</time>
						</div>
						<p>{row.content}</p>
						<div className="loop-actions">
							{likes.map((emoji) => {
								const matches = row.reactions.filter((r) => r.emoji === emoji),
									mine = matches.some((r) => r.user_id === data.member);
								const selected = pending[row.id + emoji] ?? mine,
									count = matches.length + Number(selected) - Number(mine);
								return (
									<button
										key={emoji}
										type="button"
										aria-label={emoji + ' reaction'}
										aria-pressed={selected}
										disabled={data.channel.is_locked}
										onClick={() => react(row, emoji, !selected)}
									>
										{emoji}
										{count > 0 && ' ' + count}
									</button>
								);
							})}
							{!thread && (
								<button type="button" onClick={() => select(row)}>
									{row.reply_count
										? row.reply_count +
											' ' +
											(row.reply_count === 1 ? 'reply' : 'replies')
										: 'Reply'}
								</button>
							)}
						</div>
					</article>
				))}
				{data?.key === key && !rows.length && (
					<p>{thread ? 'Write the first reply.' : 'Start the conversation.'}</p>
				)}
			</div>
			{newItems && (
				<button
					className="jump"
					onClick={() => {
						list.current.scrollTop = list.current.scrollHeight;
						setNewItems(false);
					}}
				>
					New messages ↓
				</button>
			)}
			{notice && (
				<p role="alert">
					{notice}{' '}
					{!data && (
						<button
							type="button"
							onClick={() => {
								setNotice('');
								retry(attempt + 1);
							}}
						>
							Try again
						</button>
					)}
				</p>
			)}
			{data &&
				(!data.channel.is_locked && thread?.thread_status !== 'resolved' ? (
					<form onSubmit={send}>
						<textarea
							ref={composer}
							aria-label={thread ? 'Write a reply' : 'Write a message'}
							placeholder={thread ? 'Write a reply…' : 'Write a message…'}
							maxLength={10000}
							rows={2}
							value={draft}
							onChange={(e) => {
								const value = e.target.value;
								setDrafts((old) => ({ ...old, [key]: value }));
							}}
						/>
						<button type="submit" disabled={busy || !draft.trim()}>
							{busy ? 'Sending…' : 'Send'}
						</button>
					</form>
				) : (
					<p>This conversation is read-only.</p>
				))}
		</section>
	);
}
document
	.querySelectorAll('.agend-conversation[data-channel]')
	.forEach((root) =>
		React.createRoot(root).render(<Conversation root={root} />)
	);
