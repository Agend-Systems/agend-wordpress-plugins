import { SaveActions, startSavedItems } from './saved-items';
import { LiveAnnouncement } from './live-announcement';
import { mountLoop } from './member-page';
import { createComposerState } from './composer-state.mjs';
import { AttentionInbox, ThreadFollow, ThreadMute, useMessageAttention } from './attention';
import { CommitteeCatchup } from './committee-catchup.jsx';
import { CommitteeSearch, ThreadDecision, DecisionAction } from './committee-find-decide.jsx';
import { MessageComposer } from './message-composer';
import { MessageAttachments, resolveLoopAttachment } from './attachments';
import { connect } from './live';
import { startDirectMessages } from './direct-messages';
import { Message } from './message';
import { ReportLoopMessage } from './loop-safety';
import { MessageCorrections } from './message-corrections';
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
	const requestedMessage = initialThread && query.get('loop_message');
	const target = useRef(requestedMessage && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(requestedMessage) ? requestedMessage : null);
	const [highlight, setHighlight] = useState(null);
	const positionedTarget = useRef(null);
	const firstOpen = useRef(true),
		anchor = useRef(null),
		reading = useRef(null);
	const [linkStatus, setLinkStatus] = useState('');
	const [thread, setThread] = useState(
			initialThread ? { id: initialThread } : null
		),
		[drafts, setDrafts] = useState({});
	const [newItems, setNewItems] = useState(false);
	const [paging, setPaging] = useState(null);
	const historyView = useRef({ page: null, direction: null });
	const channelPage = useRef(null);
	const pagePosition = useRef(null);
	const [pending, setPending] = useState({});
	const api = useRef(),
		refresh = useRef(),
		threadRef = useRef(initialThread),
		list = useRef(),
		composer = useRef(null);
	const positions = useRef(new Map()),
		previous = useRef({ key: null, last: null }),

		changing = useRef(new Set());
	const [attempts] = useState(createComposerState);
	const key = thread?.id || 'channel',
		draft = drafts[key] || '';
	const resolveFile = useCallback((attachment, download) => resolveLoopAttachment(root, attachment, 'committee', download), [root]);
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
			historyView.current = {};
			channelPage.current = null;
			attempts.clear();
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
			const view = historyView.current;
			const direction = view.direction;
			try {
				const summary = await client.overview();
				if (!active || !ready || parent !== threadRef.current) return;
				if (firstOpen.current) {
					firstOpen.current = false;
					if (target.current) {
						const requestedId = target.current;
						const focus = await client.messageAnchor(requestedId);
						if (!active || parent !== threadRef.current || target.current !== requestedId) return;
						if (focus && (focus.parent_id || focus.id) === parent) {
							anchor.current = focus;
							setHighlight(focus.id);
						} else {
							setLinkStatus('This message is unavailable.');
						}
					} else if (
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
				const result = await client.snapshot(parent, anchor.current, summary, view.page, direction);
				if (historyView.current !== view || direction !== view.direction) return;
				const decision = parent && result.parent && summary.channel.channel_type === 'committee' ? await client.threadDecision(parent) : null;
				if (active && ready && parent === threadRef.current && view === historyView.current && view.direction === direction) {
					if (parent && !result.parent) {
						threadRef.current = null;
						historyView.current = { page: null, direction: null };
						setPaging(null);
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
					if (direction) {
						const oldRows = view.page?.rows || [];
						const visible = Array.from(list.current?.querySelectorAll('article[data-message]') || [])
							.find((item) => item.getBoundingClientRect().bottom > 0);
						pagePosition.current = {
							direction, oldLast: oldRows.at(-1)?.id,
							id: visible?.dataset.message, top: visible?.getBoundingClientRect().top,
							focusedButton: document.activeElement?.dataset.historyAction === direction,
						};
						if (direction === 'latest') {
							target.current = null;
							anchor.current = null;
							setHighlight(null);
							const url = new URL(window.location.href);
							if (url.searchParams.get('loop_channel') === root.dataset.channel) {
								url.searchParams.delete('loop_message');
								window.history.replaceState(window.history.state, '', url);
							}
						}
						view.direction = null;
						setPaging(null);
					}
					view.page = result.history;
					if (parent) setThread(result.parent);
					setData({
						...result,
						view, pagingHistory: Boolean(direction),
						decision,
						first: summary.first,
						key: parent || 'channel',
					});
					setNotice('');
				}
			} catch (err) {
				if (active) {
					if (err.status === 403) refuse();
					else if (view === historyView.current && direction === view.direction) {
						view.direction = null;
						setPaging(null);
						setNotice(err.message);
					}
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
		// Recheck access even during a quiet channel. Losing membership sends no live update.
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
		const markerId = marker?.dataset.unreadMarker;
		const changedView = prev.key !== key;
		const move = pagePosition.current;
		pagePosition.current = null;
		if (move) {
			const row = (id) => list.current.querySelector('[data-message="' + id + '"]');
			if (move.direction === 'earlier') {
				const reading = row(move.id);
				if (reading) {
					window.scrollBy(0, reading.getBoundingClientRect().top - move.top);
					if (move.focusedButton) reading.focus({ preventScroll: true });
				}
			} else {
				const destination = move.direction === 'latest' ? list.current.lastElementChild : row(move.oldLast)?.nextElementSibling;
				destination?.scrollIntoView({ block: move.direction === 'latest' ? 'end' : 'nearest' });
				if (move.focusedButton) destination?.focus({ preventScroll: true });
			}
		} else if (!target.current && marker && (changedView || prev.marker !== markerId)) {
			const ownsNavigation = targetedChannel ? targetedChannel === root.dataset.channel :
				document.querySelectorAll('.agend-conversation[data-channel]').length === 1;
			if (prev.key || ownsNavigation) marker.scrollIntoView({ block: 'nearest' });
		} else if (changedView && prev.key && !target.current) {
			const offset = positions.current.get(key);
			if (offset !== undefined) window.scrollBy(0, root.getBoundingClientRect().top - offset);
			else root.querySelector('header')?.scrollIntoView({ block: 'nearest' });
		} else if (!data.history?.hasNewer && !changedView && prev.last !== last && last && prev.last) {
			const oldTail = list.current.querySelector('[data-message="' + prev.last + '"]');
			const oldBottom = oldTail?.getBoundingClientRect().bottom;
			const tail = list.current.lastElementChild;
			if (oldTail && tail.getBoundingClientRect().bottom > window.innerHeight) {
				if (oldBottom > 0 && oldBottom <= window.innerHeight + 24) tail.scrollIntoView({ block: 'end' });
				else setNewItems(true);
			}
		}
		previous.current = { key, last, marker: markerId };
	}, [data, key, root, targetedChannel]);
	useEffect(() => {
		const tail = list.current?.lastElementChild;
		if (!newItems || !tail) return;
		const observer = new IntersectionObserver(([entry]) => {
			if (entry.isIntersecting) setNewItems(false);
		});
		observer.observe(tail);
		return () => observer.disconnect();
	}, [newItems, data]);
	useLayoutEffect(() => {
		if (!highlight || positionedTarget.current === highlight || data?.key !== key) return;
		const element = root.querySelector('[data-message="' + highlight + '"]');
		if (!element) return;
		positionedTarget.current = highlight;
		element.focus({ preventScroll: true });
		element.scrollIntoView({ block: 'nearest' });
	}, [data, key, highlight, root]);
	useMessageAttention(root, highlight, Boolean(highlight && data?.key === key && (data.parent?.id === highlight || data.rows.some((row) => row.id === highlight))));
	const search = useCallback((query, signal) => api.current.search(query, signal), []);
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
	function openMessage(message) {
		select({ id: message.parent_id || message.id }, message, true);
	}
	function loadPage(direction) {
		const view = historyView.current;
		if (!view.page || view.direction) return;
		view.direction = direction;
		setNewItems(false);
		setPaging(direction);
		refresh.current();
	}
	function select(row, nextAnchor = null, exact = false) {
		if (key === 'channel') channelPage.current = historyView.current.page;
		historyView.current = { page: !row && !nextAnchor ? channelPage.current : null, direction: null };
		pagePosition.current = null;
		setPaging(null);
		target.current = exact ? nextAnchor.id : null;
		positionedTarget.current = null;
		firstOpen.current = false;
		setHighlight(target.current);
		anchor.current = nextAnchor;
		setLinkStatus('');
		positions.current.set(key, root.getBoundingClientRect().top);
		threadRef.current = row?.id || null;
		const url = new URL(window.location.href);
		if (
			!url.searchParams.has('loop_channel') ||
			url.searchParams.get('loop_channel') === root.dataset.channel
		) {
			url.searchParams.set('loop_channel', root.dataset.channel);
			if (target.current) url.searchParams.set('loop_message', target.current);
			else url.searchParams.delete('loop_message');
			if (row) url.searchParams.set('loop_thread', row.id);
			else url.searchParams.delete('loop_thread');
			window.history.replaceState(window.history.state, '', url);
		}
		setThread(row);
		setNewItems(false);
		refresh.current();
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
	const loading = data?.key !== key && !notice;
	const history = data?.key === key ? data.history : null;
	const rows = history?.rows || [];
	const itemName = thread ? 'replies' : 'posts';
	const mayCorrect = (row) => data.channel.channel_type === 'committee' && !data.channel.is_locked
		&& row.author_id === data.member && !row.system_event;
	const mayEdit = (row) => data.canEditOlderMessages || Date.now() - Date.parse(row.created_at) <= 15 * 60 * 1000;
	async function correct(row, change) {
		try {
			await api.current.correct(row, change);
		} finally {
			await refresh.current();
		}
	}
	async function saveDecision(replyId, ownerId, dueDate, refreshContent) {
		await api.current.saveDecision(thread.id, replyId, ownerId, dueDate, refreshContent);
		await refresh.current();
	}

	function historyButton(direction, label) {
		return <button type="button" className={direction === 'latest' ? 'jump loop-new-messages' : 'back'} data-history-action={direction}
			aria-disabled={Boolean(paging)} onClick={() => loadPage(direction)}>
			{paging === direction ? 'Loading…' : label}
		</button>;
	}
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
			{data?.channel.channel_type === 'committee' && <AttentionInbox root={root} />}
			{data?.channel.channel_type === 'committee' && <CommitteeSearch search={search} onOpen={openMessage} />}
			{thread && data?.key === thread.id && (
				<>
					<div className="byline loop-thread-byline">
						<MessageAuthor key={thread.id} row={thread} loadProfile={loadProfile} snapshot={data} />
						{thread.is_edited && <small>Edited</small>}
					</div>
					<blockquote tabIndex={-1} data-highlighted={highlight === thread.id || undefined} data-message={thread.id}>
						<MessageContent root={root} content={thread.content} />
						<MessageAttachments attachments={thread.attachments || []} resolve={resolveFile} />
					</blockquote>
					{mayCorrect(thread) && <MessageCorrections key={thread.id} row={thread} onCorrect={correct} canEdit={mayEdit(thread)}
						removePrompt="Remove this post? The thread will no longer be visible in the committee." />}
					<div className="loop-thread-tools">
						{data.channel.channel_type === 'committee' && <SaveActions root={root} kind="committee" row={thread} />}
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
						{data.channel.channel_type === 'committee' && (
							<div key={thread.id} className="loop-thread-preferences">
								<ThreadFollow root={root} threadId={thread.id} />
								<ThreadMute root={root} threadId={thread.id} />
							</div>
						)}
					</div>
					{data.decision?.decision && <ThreadDecision root={root} decision={data.decision.decision} onOpen={openMessage}
						editAction={data.decision.can_manage && data.decision.decision.source_available === false
							? <DecisionAction row={data.decision.decision} decision={data.decision.decision} roster={data.decision.roster} onSave={saveDecision} />
							: null} />}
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
			{history?.hasEarlier && <div className="loop-history-controls">
				{historyButton('earlier', 'Load earlier ' + itemName)}
			</div>}
			<LiveAnnouncement rows={rows} view={data?.view} ready={Boolean(history)} quiet={data?.pagingHistory || history?.hasNewer} member={data?.member} replies={Boolean(thread)} />
			<div className="messages" ref={list} aria-busy={loading || Boolean(paging)}>
				{loading && <p role="status">{thread ? 'Loading replies…' : 'Loading conversation…'}</p>}
				{rows.map((row, index) => {
					const marker = !target.current && anchor.current?.id === row.id;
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
								resolveFile={resolveFile}
								root={root}
								highlight={row.id === highlight}
								decisionAction={data.decision?.can_manage && thread && !data.channel.is_locked ? <DecisionAction row={row} decision={data.decision.decision} roster={data.decision.roster} onSave={saveDecision} /> : null}
								onCorrect={mayCorrect(row) ? correct : null}
								canEdit={mayEdit(row)}
								removePrompt={!thread ? "Remove this post? The thread will no longer be visible in the committee."
									: data.decision?.decision?.id === row.id ? "Remove this reply? The recorded decision will remain." : undefined}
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
			{history?.hasNewer && <div className="loop-history-controls">
				{historyButton('newer', 'Load newer ' + itemName)}
			</div>}
			{history?.hasNewer && historyButton('latest', 'Jump to latest')}
			{newItems && !history?.hasNewer && (
				<button
					className="jump loop-new-messages"
					onClick={() => {
						list.current.lastElementChild?.scrollIntoView({ block: 'end' });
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
					<MessageComposer key={key} root={root} targetKind="committee" targetId={root.dataset.channel} draftKey={key}
						mentions={data.channel.channel_type === 'committee'} field={composer} value={draft} attempts={attempts}
						onChange={(value, expected) => setDrafts((old) => expected !== undefined && (old[key] || '') !== expected ? old : { ...old, [key]: value })}
						label={thread ? 'Write a reply' : 'Write a message'}
						send={({ content, attachments, requestId }) => api.current.post(content, thread?.id || null, attachments, requestId)}
						onSaved={() => refresh.current()} />
				) : (
					<p>This conversation is read-only.</p>
				))}
		</section>
	);
}
document
	.querySelectorAll('.agend-conversation[data-channel]')
	.forEach((root) =>
		mountLoop(root, <Conversation root={root} />)
	);

document.querySelectorAll('[data-loop-attention]').forEach((root) => {
	mountLoop(root, <>
		<AttentionInbox root={root} />
		{root.dataset.catchup === '1' && <CommitteeCatchup root={root} />}
	</>);
});
startDirectories();
startSavedItems();
startDirectMessages();
