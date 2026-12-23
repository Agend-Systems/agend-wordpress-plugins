import { postWordPress } from './wp-rest.mjs';
import { SaveActions } from './saved-items';
import { LiveAnnouncement } from './live-announcement';
import { createComposerState } from './composer-state.mjs';
import { MessageComposer } from './message-composer';
import { MessageAttachments, resolveLoopAttachment } from './attachments';
import { directMessageClient } from './dm-live';
import { compareMessages, dmUuid, loadInbox, mergeMessages } from './dm-data.mjs';
import { MessageCorrections } from './message-corrections';
import { MessageContent } from './message-content';
import { DmBlockControl, ReportLoopMessage, useDmSafety } from './loop-safety';
import { displayName } from './profile-data.mjs';
import { mountLoop } from './member-page';

const React = window.wp.element;
const { useCallback, useEffect, useLayoutEffect, useRef, useState } = React;
const unavailable = 'This private conversation is unavailable.';
const pageSize = 50;
const denied = (error) => [401, 403, 404].includes(error.status);

function inboxUrl(root, conversation) {
	const url = new URL(root.dataset.inboxUrl);
	if (conversation) url.searchParams.set('loop_dm', conversation);
	return url.href;
}

function selectedConversation() {
	const id = new URL(location.href).searchParams.get('loop_dm');
	return dmUuid.test(id) ? id : null;
}

export function openDirectMessage(message, name, restoreFocus) {
	document.dispatchEvent(new CustomEvent('agend-loop-compose', {
		detail: { message, name, restoreFocus },
	}));
}

function DirectMessages({ roots }) {
	const root = roots[0];
	const [inbox, setInbox] = useState(null);
	const [status, setStatus] = useState('loading');
	const [revision, setRevision] = useState(0);
	const [selected, setSelected] = useState(selectedConversation);
	const [compose, setCompose] = useState(null);
	const [opened, setOpened] = useState(null);
	const [member, setMember] = useState(null);
	const dialog = useRef(null);
	const client = useRef(null);
	const update = useRef(null);
	const returnFocus = useRef(null);
	const listFocus = useRef(null);
	const focusConversation = useRef(null);
	const [drafts, setDrafts] = useState({});
	const [attempts] = useState(createComposerState);
	const draft = (key) => drafts[key] ?? '';
	const changeDraft = (key, value, expected) => setDrafts((current) => expected !== undefined && (current[key] || '') !== expected ? current : { ...current, [key]: value });

	useEffect(() => {
		let active = true;
		let running = false;
		let queued = false;
		let timer;
		function schedule() {
			if (!active) return;
			clearTimeout(timer);
			timer = setTimeout(refresh, 80);
		}
		const api = directMessageClient(root, schedule);
		client.current = api;
		async function refresh() {
			if (!active || document.hidden) return;
			if (running) {
				queued = true;
				return;
			}
			running = true;
			try {
				const data = await loadInbox((cursor) => api.request('inbox', cursor));
				if (!active) return;
				setInbox(data.conversations);
				setStatus('ready');
				// Live is optional. Fetch the participant identity with the authorised
				// inbox even when the websocket cannot connect.
				setMember(data.member);
				api.listen().then((viewer) => {
					if (active && viewer) setMember(viewer);
				}).catch(() => {});
			} catch (error) {
				if (!active) return;
				setStatus(denied(error) ? 'denied' : 'failed');
				if (denied(error)) {
					setInbox(null);
					setMember(null);
					setOpened(null);
					setCompose(null);
					setDrafts({});
					attempts.clear();
					api.stopListening();
				}
			} finally {
				if (active) setRevision((value) => value + 1);
				running = false;
				if (queued) {
					queued = false;
					schedule();
				}
			}
		}
		update.current = schedule;
		function show(event) {
			returnFocus.current = event.detail.restoreFocus;
			setOpened(null);
			setCompose(event.detail);
		}
		function restoreLocation() {
			setSelected(selectedConversation());
		}
		document.addEventListener('agend-loop-compose', show);
		document.addEventListener('visibilitychange', schedule);
		window.addEventListener('online', schedule);
		window.addEventListener('popstate', restoreLocation);
		// Change notices keep a live inbox current. Poll it only as a fallback.
		let ticks = 0;
		const interval = setInterval(() => {
			if (!api.isLive() || ++ticks % 3 === 0) schedule();
		}, 20000);
		refresh();
		return () => {
			active = false;
			clearTimeout(timer);
			clearInterval(interval);
			api.close();
			document.removeEventListener('agend-loop-compose', show);
			document.removeEventListener('visibilitychange', schedule);
			window.removeEventListener('online', schedule);
			window.removeEventListener('popstate', restoreLocation);
		};
	}, [root]);

	useLayoutEffect(() => {
		if (compose && !dialog.current.open) {
			dialog.current.showModal();
			dialog.current.querySelector('textarea')?.focus({ preventScroll: true });
		}
		if (!compose && returnFocus.current) {
			const focus = returnFocus.current;
			returnFocus.current = null;
			focus();
		}
	}, [compose]);

	function close() {
		setCompose(null);
		setOpened(null);
	}

	function select(conversation, focus = true) {
		if (!conversation) listFocus.current = selected;
		focusConversation.current = focus ? conversation : null;
		window.history.pushState(window.history.state, '', inboxUrl(root, conversation));
		setSelected(conversation);
	}

	useLayoutEffect(() => {
		if (!selected && listFocus.current) {
			const id = listFocus.current;
			listFocus.current = null;
			document.getElementById('loop-dm-link-' + id)?.focus({ preventScroll: true });
		}
	}, [selected]);

	const request = useCallback((...args) => client.current.request(...args), []);
	const correct = useCallback((...args) => client.current.correct(...args), []);
	const refresh = useCallback(() => update.current(), []);
	const count = (inbox ?? []).reduce((total, row) => total + Number(row.unread_count || 0), 0);
	const busy = status === 'loading';
	const selectedRow = inbox?.find((row) => row.id === selected);
	const name = (row) => displayName(row) ?? 'Member';

	return <>
		{roots.map((placement, index) => React.createPortal(placement.dataset.loopDm === 'inbox' ? (
			busy ? <p role="status">Opening your inbox…</p> : status === 'denied' ? <p role="status">{unavailable}</p> : selected ? (
				<Transcript root={root} key={selected} conversation={selected} name={name(selectedRow)}
					inboxItem={selectedRow} revision={revision} request={request} correct={correct} refresh={refresh} member={member}
					autoFocus={focusConversation.current === selected} draft={draft(selected)} changeDraft={(...args) => changeDraft(selected, ...args)}
					attempts={attempts} onBack={() => select(null)} />
			) : (
				<section aria-label="Private inbox">
					{status === 'failed' && <p role="status">Your inbox could not refresh. <button type="button" onClick={refresh}>Try again</button></p>}
					{inbox && (inbox.length ? <ul className="loop-dm-inbox">
						{inbox.map((row) => (
							<li key={row.id}>
								<a id={'loop-dm-link-' + row.id} href={inboxUrl(root, row.id)} onClick={(event) => {
									if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
									event.preventDefault();
									select(row.id);
								}}>
									<strong>{name(row)}</strong>
									{row.unread_count > 0 && <span className="loop-dm-count" aria-label={`${row.unread_count} unread`}>{row.unread_count}</span>}
									{row.last_message != null && <span className="loop-dm-preview">{row.last_message || 'Attachment'}</span>}
								</a>
							</li>
						))}
					</ul> : <p>No private conversations yet.</p>)}
				</section>
			)
		) : (inbox && <a className="loop-dm-link" href={inboxUrl(root)}>
			Private messages {count > 0 && <span className="loop-dm-count" aria-label={`${count} unread`}>{count}</span>}
		</a>), placement, index))}
		{compose && React.createPortal(
			<dialog ref={dialog} className="agend-loop-dm loop-dm-dialog" aria-label={`Private message to ${compose.name}`} onClose={(event) => {
				// React also reports the Report and Block dialogs opened inside this one.
				if (event.target === event.currentTarget) close();
			}}>
				<button type="button" className="loop-dm-close" aria-label="Close private messages" onClick={() => dialog.current.close()}>×</button>
				{opened ? <>
					<Transcript root={root} key={opened.conversation_id} conversation={opened.conversation_id} name={compose.name}
						revision={revision} request={request} correct={correct} refresh={refresh} member={member} initialMessage={opened.message} autoFocus
						attempts={attempts} draft={draft(opened.conversation_id)} changeDraft={(...args) => changeDraft(opened.conversation_id, ...args)} />
					<a className="loop-dm-link" href={inboxUrl(root, opened.conversation_id)}>Open in private inbox</a>
				</> : <section>
					<h2>Private message to {compose.name}</h2>
					<Composer root={root} targetKind="dm-start" key={compose.message} draftKey={compose.message} attempts={attempts} autoFocus draft={draft(compose.message)} changeDraft={(...args) => changeDraft(compose.message, ...args)}
						send={(body) => request('start', { message: compose.message, ...body })}
						onSaved={(result) => {
							if (dialog.current?.open) setOpened(result);
							refresh();
						}} />
				</section>}
			</dialog>, document.body)}
	</>;
}

function Composer({ root, targetKind = 'dm', autoFocus, draft, draftKey, attempts, changeDraft, send, onSaved }) {
	const field = useRef(null);
	return <MessageComposer privateMessage root={root} targetKind={targetKind} targetId={draftKey} draftKey={draftKey}
		field={field} label="Write a private message" value={draft} onChange={changeDraft}
		attempts={attempts} autoFocus={autoFocus} send={send} onSaved={onSaved} />;
}

function Transcript({ root, conversation, name, inboxItem, revision, request, correct, refresh, member, initialMessage, autoFocus, draft, changeDraft, attempts, onBack }) {
	const resolveFile = useCallback((attachment, download) => resolveLoopAttachment(root, attachment, 'dm', download), [root]);
	const scroll = useRef(null);
	const cached = useRef(initialMessage ? [initialMessage] : []);
	const pinned = useRef(true);
	const positioned = useRef(false);
	const prepended = useRef(null);
	const marked = useRef(null);
	const marking = useRef(null);
	const deniedAccess = useRef(false);
	const scrollMark = useRef(null);
	const [rows, setRows] = useState(cached.current);
	const [state, setState] = useState('loading');
	const viewportAnchor = useRef(null);
	const [canPage, setCanPage] = useState(false);
	const [paging, setPaging] = useState(false);
	const [unseen, setUnseen] = useState(false);
	const [notice, setNotice] = useState('');
	const [firstUnread, setFirstUnread] = useState(null);
	const link = new URLSearchParams(location.search);
	const sourceId = link.get('loop_dm') === conversation && dmUuid.test(link.get('loop_dm_message')) ? link.get('loop_dm_message') : null;
	const savedFile = dmUuid.test(link.get('loop_saved_file')) ? link.get('loop_saved_file') : undefined;
	const [linkedRow,setLinkedRow] = useState(undefined);
	const sourceNode = useRef(null);
	const focusedSource = useRef(false);
	const { status: safety, setBlocked } = useDmSafety(root, conversation, revision);

	const store = useCallback((incoming) => {
		cached.current = mergeMessages(cached.current, incoming);
		setRows(cached.current);
	}, []);

	useEffect(() => {
		if (paging) return;
		const life = new AbortController();
		async function load() {
			try {
				const previousStart = cached.current[0];
				const previousEnd = cached.current.at(-1);
				let page = await request('transcript', { conversation }, life.signal);
				const newest = page.at(-1);
				const pages = [page];
				// Refetch every loaded page through the previous oldest row. Replacing
				// the authorised window also removes messages deleted in Loop.
				while (previousStart && page.length === pageSize && compareMessages(previousStart, page[0]) < 0) {
					const before = page[0].id;
					page = await request('transcript', { conversation, before }, life.signal);
					if (page[0]?.id === before) break;
					pages.push(page);
				}
				if (life.signal.aborted) return;
				const incoming = mergeMessages([], pages.reverse().flat());
				if (sourceId) {
					let row = incoming.find((item) => item.id === sourceId);
					if (!row) {
						try {
							const saved = await postWordPress(root, root.dataset.savedUrl, {
								kind: 'dm', operation: 'open', message_id: sourceId, attachment_id: savedFile,
							}, life.signal);
							if (saved[0]?.container_id === conversation) {
								const sourcePage = await request('transcript', {
									conversation, before: saved[0].next_id || undefined,
								}, life.signal);
								row = sourcePage.find((item) => item.id === sourceId);
							}
						} catch {
							// The bookmark resolves independently from the authorised transcript.
							if (life.signal.aborted) return;
						}
					}
					if (life.signal.aborted) return;
					setLinkedRow(row || null);
				}

				const area = scroll.current;
				if (area && !pinned.current) {
					const keys = new Set(incoming.map((row) => row.id));
					const bounds = area.getBoundingClientRect();
					const firstVisible = [...area.querySelectorAll('[data-dm-id]')].find((node) => {
						const box = node.getBoundingClientRect();
						return keys.has(node.dataset.dmId) && box.bottom > bounds.top && box.top < bounds.bottom;
					});
					if (firstVisible) viewportAnchor.current = { id: firstVisible.dataset.dmId, top: firstVisible.getBoundingClientRect().top };
					if (previousEnd && newest && compareMessages(previousEnd, newest) < 0) setUnseen(true);
				}
				deniedAccess.current = false;
				setState('ready');
				setNotice('');
				setCanPage(page.length === pageSize);
				setFirstUnread(incoming.find((row) => row.first_unread)?.id ?? null);
				cached.current = incoming;
				setRows(incoming);
			} catch (error) {
				if (life.signal.aborted) return;
				if (denied(error)) {
					deniedAccess.current = true;
					cached.current = [];
					setRows([]);
					setState('denied');
					return;
				}
				setNotice('Private messages could not refresh.');
			}
		}
		load();
		return () => life.abort();
	}, [conversation, revision, request, paging, root, sourceId, savedFile]);

	const jumpToEnd = () => {
		scroll.current.scrollTop = scroll.current.scrollHeight;
		pinned.current = true;
		setUnseen(false);
	};
	useLayoutEffect(() => {
		const area = scroll.current;
		if (!area || !rows.length) return;
		if (prepended.current) {
			const { top, height } = prepended.current;
			area.scrollTop = top + area.scrollHeight - height;
			prepended.current = null;
		} else if (viewportAnchor.current) {
			const { id, top } = viewportAnchor.current;
			const node = area.querySelector(`[data-dm-id="${id}"]`);
			if (node) area.scrollTop += node.getBoundingClientRect().top - top;
			viewportAnchor.current = null;
		} else if (!positioned.current) {
			const first = firstUnread && area.querySelector(`[data-dm-id="${firstUnread}"]`);
			if (first) {
				area.scrollTop += first.getBoundingClientRect().top - area.getBoundingClientRect().top;
				pinned.current = area.scrollHeight - area.scrollTop - area.clientHeight < 36;
			} else if (inboxItem?.unread_count < pageSize || !inboxItem) jumpToEnd();
			positioned.current = true;
		} else if (pinned.current) jumpToEnd();
	}, [rows, firstUnread, inboxItem]);

	useEffect(() => {
		const area = scroll.current;
		if (state !== 'ready' || !area || !member) return;
		let active = true;
		const observer = new IntersectionObserver(check, { root: area, threshold: 1 });
		function check() {
			if (!active || document.hidden || marking.current || deniedAccess.current) return;
			const viewport = area.getBoundingClientRect();
			const bottom = Math.min(viewport.bottom, document.documentElement.clientHeight);
			const top = Math.max(viewport.top, 0);
			const markedIndex = rows.findIndex((row) => row.id === marked.current);
			const unreadIndex = rows.findIndex((row) => row.id === firstUnread);
			if (unreadIndex < 0 || !area.getClientRects().length) return;
			const view = rows.slice(Math.max(unreadIndex, markedIndex + 1));
			let target;
			for (const row of view) {
				if (row.sender_id === member) continue;
				const marker = area.querySelector(`[data-dm-id="${row.id}"] .loop-dm-seen`);
				const box = marker?.getBoundingClientRect();
				if (!box || box.top < top || box.bottom > bottom) break;
				target = row.id;
			}
			if (!target) return;
			marking.current = target;
			request('read', { conversation, message: target }).then(() => {
				marked.current = target;
				refresh();
			}).catch((error) => {
				if (denied(error)) refresh();
			}).finally(() => {
				marking.current = null;
			});
		}
		area.querySelectorAll('.loop-dm-seen').forEach((marker) => observer.observe(marker));
		scrollMark.current = check;
		document.addEventListener('visibilitychange', check);
		window.addEventListener('scroll', check, { passive: true });
		check();
		return () => {
			active = false;
			scrollMark.current = null;
			observer.disconnect();
			document.removeEventListener('visibilitychange', check);
			window.removeEventListener('scroll', check);
		};
	}, [conversation, rows, firstUnread, member, request, refresh, state]);

	async function loadOlder() {
		if (paging || !rows.length || deniedAccess.current) return;
		setPaging(true);
		try {
			const page = await request('transcript', { conversation, before: rows[0].id });
			if (deniedAccess.current || !scroll.current) return;
			if (page.length) {
				prepended.current = { top: scroll.current.scrollTop, height: scroll.current.scrollHeight };
				const first = page.find((row) => row.first_unread)?.id;
				if (first) setFirstUnread(first);
				store(page);
			}
			setCanPage(page.length === pageSize);
		} catch (error) {
			if (denied(error)) refresh();
			else setNotice('Older messages could not be loaded.');
		} finally {
			setPaging(false);
		}
	}

	useLayoutEffect(() => {
		if (!focusedSource.current && sourceNode.current) {
			focusedSource.current = true;
			sourceNode.current.focus({preventScroll:true});
			sourceNode.current.scrollIntoView({block:'nearest'});
		}
	},[rows,linkedRow]);
	const renderRow = (row) => <article key={row.id} data-dm-id={row.id} tabIndex={-1} ref={row.id === sourceId ? sourceNode : undefined} data-highlighted={row.id === sourceId || undefined} className={row.sender_id === member ? 'loop-dm-own' : ''}>
					{row.id === firstUnread && <p className="loop-dm-new">Unread messages</p>}
					<div className="loop-dm-meta">
						<strong>{row.sender_id === member ? 'You' : name}</strong>
						<time dateTime={row.created_at}>{new Date(row.created_at).toLocaleString()}</time>
						{row.is_edited && <small>Edited</small>}
					</div>
					<div className="loop-dm-content"><MessageContent root={root} content={row.content} /><MessageAttachments attachments={row.attachments || []} resolve={resolveFile} /></div>
					{state === 'ready' && row.can_correct && row.sender_id === member && (
						<MessageCorrections row={row} canEdit={safety?.can_send !== false} onCorrect={async (message, change) => {
							try {
								await correct(conversation, message, change);
							} finally {
								refresh();
							}
						}} />
					)}
					{member && row.sender_id !== member && <ReportLoopMessage root={root} kind="dm" location={conversation} row={row} author={name} />}
					<SaveActions root={root} kind="dm" row={row} />
					<span className="loop-dm-seen" aria-hidden="true" />
				</article>;
	return <section aria-label="Private conversation" className="loop-dm-transcript">
		{onBack && <button type="button" className="loop-dm-back" onClick={onBack}>← Private inbox</button>}
		<h2>{name}</h2>
		{state === 'ready' && safety && (
			<DmBlockControl name={name} blocked={safety.blocked_by_you} setBlocked={setBlocked} />
		)}
		{state === 'denied' ? <p role="status">{unavailable}</p> : <>
			{state === 'loading' && !rows.length && !notice && <p role="status">Opening conversation…</p>}
			{notice && <p role="status">{notice} <button type="button" onClick={refresh}>Try again</button></p>}
			{canPage && <button type="button" className="loop-dm-back" onClick={loadOlder} disabled={paging}>
				{paging ? 'Loading…' : 'Load earlier messages'}
			</button>}
			<LiveAnnouncement rows={rows} view={conversation} ready={state === 'ready'} quiet={paging} member={member} privateName={name} />
			{sourceId && linkedRow === null && <p role="status">This saved message is unavailable.</p>}
			{linkedRow && !rows.some((row)=>row.id===sourceId) && <section aria-label="Saved message"><h3>Saved message</h3>{renderRow(linkedRow)}</section>}
			<div className="loop-dm-history" ref={scroll} aria-label="Message history" tabIndex={0} onScroll={() => {
				const area = scroll.current;
				pinned.current = area.scrollHeight - area.scrollTop - area.clientHeight < 36;
				if (pinned.current) setUnseen(false);
				scrollMark.current?.();
			}}>
				{rows.map(renderRow)}
			</div>
			{unseen && <button type="button" className="loop-dm-back" onClick={jumpToEnd}>New messages ↓</button>}
			{state === 'ready' && safety?.can_send === false && <p role="status">New messages are unavailable in this conversation.</p>}
			{state === 'ready' && safety?.can_send !== false && <Composer root={root} draftKey={conversation} attempts={attempts} autoFocus={autoFocus} draft={draft} changeDraft={changeDraft}
				send={async (body) => {
					try {
						return await request('send', { conversation, ...body });
					} catch (error) {
						if (denied(error)) refresh();
						throw error;
					}
				}}
				onSaved={(result) => { store([result.message]); refresh(); }} />}
		</>}
	</section>;
}

export function startDirectMessages() {
	const roots = [...document.querySelectorAll('[data-loop-dm][data-endpoint]')];
	if (!roots.length) return;
	const container = document.createElement('div');
	document.body.append(container);
	mountLoop(container, <DirectMessages roots={roots} />, roots.filter((root) => root.dataset.loopDm === 'inbox'));
}
