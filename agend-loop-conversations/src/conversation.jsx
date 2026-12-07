import { connect } from './live';
import { startDirectMessages } from './direct-messages';
import { Message } from './message';
import { MessageContent } from './message-content';
import { MessageAuthor } from './member-profile';
import { startDirectories, conversationUrl } from './committees';
const React = window.wp.element;
const { useState, useRef, useEffect, useLayoutEffect, useCallback } = React;
function Conversation({ root }) {
	const [data, setData] = useState(null),
		[status, setStatus] = useState('Connecting…');
	const [attempt, retry] = useState(0);
	const [notice, setNotice] = useState(''),
		[refused, setRefused] = useState(false);
	const query = new URLSearchParams(window.location.search);
	const requested =
		query.get('loop_channel') === root.dataset.channel
			? query.get('loop_thread')
			: null;
	const initialThread =
		requested &&
		/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(requested)
			? requested
			: null;
	const targetedChannel = query.get('loop_channel');
	const firstOpen = useRef(true),
		anchor = useRef(null),
		reading = useRef(null);
	const [linkStatus, setLinkStatus] = useState('');
	const [thread, setThread] = useState(
			initialThread ? { id: initialThread } : null
		),
		[drafts, setDrafts] = useState({});
	const [busy, setBusy] = useState(false),
		[newItems, setNewItems] = useState(false);
	const [pending, setPending] = useState({});
	const api = useRef(),
		refresh = useRef(),
		threadRef = useRef(initialThread),
		list = useRef(),
		composer = useRef(null),
		pinned = useRef(true);
	const positions = useRef(new Map()),
		previous = useRef({ key: null, last: null }),
		writing = useRef(false),
		changing = useRef(new Set());
	const key = thread?.id || 'channel',
		draft = drafts[key] || '';
	const loadProfile = useCallback(
		(authorId, messageId, signal) => api.current.profile(authorId, messageId, signal),
		[]
	);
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
			let parent = threadRef.current;
			try {
				const summary = await client.overview();
				if (!active || !ready || parent !== threadRef.current) return;
				if (firstOpen.current) {
					firstOpen.current = false;
					if (
						summary.first &&
						(!parent ||
							parent === summary.first.parent_id ||
							parent === summary.first.id)
					) {
						anchor.current = summary.first;
						if (!parent && summary.first.parent_id) {
							parent = summary.first.parent_id;
							threadRef.current = parent;
							setThread({ id: parent });
						}
					}
				}
				const result = await client.snapshot(parent, anchor.current, summary);
				if (active && ready && parent === threadRef.current) {
					if (parent && !result.parent) {
						threadRef.current = null;
						anchor.current = null;
						setLinkStatus(
							'This thread is unavailable. Showing the committee instead.'
						);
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
					setData({
						...result,
						first: summary.first,
						key: parent || 'channel',
					});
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
		if (
			!loaded ||
			!field ||
			(targetedChannel && targetedChannel !== root.dataset.channel)
		)
			return;
		if (
			document.activeElement !== document.body &&
			!root.contains(document.activeElement)
		)
			return;
		field.focus({ preventScroll: true });
		field.setSelectionRange(field.value.length, field.value.length);
	}, [key, loaded, root, targetedChannel]);
	useLayoutEffect(() => {
		if (!list.current || !data || data.key !== key) return;
		const last = data.rows.at(-1)?.id,
			prev = previous.current;
		const marker = list.current.querySelector('[data-unread-marker]');
		if (
			prev.key !== key ||
			(marker && previous.current.marker !== marker.dataset.unreadMarker)
		) {
			if (marker) {
				list.current.scrollTop +=
					marker.getBoundingClientRect().top -
					list.current.getBoundingClientRect().top;
			} else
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
		previous.current = { key, last, marker: marker?.dataset.unreadMarker };
	}, [data, key]);
	const readId = data?.first?.id;
	const viewKey = data?.key;
	const readTargetPresent = Boolean(
		readId &&
		(thread?.id === readId || data?.rows.some((row) => row.id === readId))
	);
	useEffect(() => {
		if (!readTargetPresent || viewKey !== key || !list.current) return;
		const item = data.first;
		const target = root.querySelector('[data-message="' + item.id + '"]');
		if (!target) return;
		let visible = false,
			stopped = false;
		const mark = async () => {
			if (!visible || stopped || document.hidden || reading.current) return;
			reading.current = item.id;
			try {
				await api.current.read(item);
				document.dispatchEvent(new Event('loop-read'));
				refresh.current();
			} catch {
				if (!stopped) setNotice('Your read position could not be saved.');
			} finally {
				reading.current = null;
			}
		};
		const observer = new IntersectionObserver(([entry]) => {
			visible = entry.isIntersecting;
			mark();
		});
		observer.observe(target);
		document.addEventListener('visibilitychange', mark);
		return () => {
			stopped = true;
			observer.disconnect();
			document.removeEventListener('visibilitychange', mark);
		};
	}, [readId, readTargetPresent, key, viewKey, root, attempt]);
	function select(row, nextAnchor = null) {
		anchor.current = nextAnchor;
		setLinkStatus('');
		if (list.current) positions.current.set(key, list.current.scrollTop);
		threadRef.current = row?.id || null;
		const url = new URL(window.location.href);
		if (
			!url.searchParams.has('loop_channel') ||
			url.searchParams.get('loop_channel') === root.dataset.channel
		) {
			url.searchParams.set('loop_channel', root.dataset.channel);
			if (row) url.searchParams.set('loop_thread', row.id);
			else url.searchParams.delete('loop_thread');
			window.history.replaceState(window.history.state, '', url);
		}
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
			{thread?.content && (
				<>
					<div className="byline loop-thread-byline">
						<MessageAuthor key={thread.id} row={thread} loadProfile={loadProfile} snapshot={data} />
					</div>
					<blockquote data-message={thread.id}>
						<MessageContent content={thread.content} />
					</blockquote>
					<button
						type="button"
						className="back copy-link"
						onClick={async () => {
							const url = conversationUrl(
								root.dataset.permalink,
								root.dataset.channel,
								thread.id
							);
							try {
								await navigator.clipboard.writeText(url);
								setLinkStatus('Thread link copied.');
							} catch {
								setLinkStatus(url);
							}
						}}
					>
						Copy thread link
					</button>
				</>
			)}
			{linkStatus && (
				<p role="status" className="link-status">
					{linkStatus.startsWith('http') ? (
						<a href={linkStatus}>{linkStatus}</a>
					) : (
						linkStatus
					)}
				</p>
			)}
			{data?.first &&
				data.key === key &&
				!rows.some((r) => r.id === data.first.id) &&
				thread?.id !== data.first.id && (
					<button
						className="jump"
						onClick={() =>
							select(
								data.first.parent_id ? { id: data.first.parent_id } : null,
								data.first
							)
						}
					>
						Go to next unread {data.first.parent_id ? 'reply' : 'post'}
					</button>
				)}
			<div
				className="messages"
				ref={list}
				onScroll={() => {
					const n = list.current;
					pinned.current = n.scrollHeight - n.scrollTop - n.clientHeight < 60;
					if (pinned.current) setNewItems(false);
				}}
			>
				{rows.map((row, index) => {
					const marker = anchor.current?.id === row.id;
					const prior = rows[index - 1];
					const grouped =
						!!thread &&
						!marker &&
						prior?.author_id &&
						prior.author_id === row.author_id &&
						new Date(row.created_at) - new Date(prior.created_at) <
							5 * 60 * 1000;
					return (
						<React.Fragment key={row.id}>
							{marker && (
								<div className="loop-unread-marker" data-unread-marker={row.id}>
									New since your last visit
								</div>
							)}
							<Message
								row={row}
								grouped={grouped}
								thread={thread}
								member={data.member}
								locked={data.channel.is_locked}
								pending={pending}
								react={react}
								select={select}
								loadProfile={loadProfile}
								snapshot={data}
							/>
						</React.Fragment>
					);
				})}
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

startDirectories();
startDirectMessages();
