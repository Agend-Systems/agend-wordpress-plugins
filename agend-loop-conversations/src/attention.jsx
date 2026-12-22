import { committeeAttention } from './attention-client';
import {
	attentionMessageUrl,
	mentionQuery,
	placeMention,
	syncMentionDraft,
} from './attention-data.mjs';

export { clearMentionDraft, encodeMentions } from './attention-data.mjs';

const React = window.wp.element;
const { useEffect, useId, useLayoutEffect, useRef, useState } = React;

export function MentionPicker({ root, composer, value, onChange, disabled = false, draftKey = 'channel' }) {
	const [request, setRequest] = useState(null);
	const [loaded, setLoaded] = useState(null);
	const [failed, setFailed] = useState(false);
	const position = useRef(null);
	const chooser = useId();

	useLayoutEffect(() => {
		syncMentionDraft(root, draftKey, value);
	}, [root, draftKey, value]);

	useEffect(() => {
		const field = composer.current;
		if (!field) return;
		let before;
		const remember = () => {
			before = { start: field.selectionStart, end: field.selectionEnd };
		};
		const checkCaret = () => {
			const candidate = field.selectionStart === field.selectionEnd
				? mentionQuery(field.value, field.selectionStart)
				: null;
			const { ranges } = syncMentionDraft(root, draftKey, field.value);
			setRequest(candidate && !ranges.some(({ start, end }) => candidate.start < end && candidate.end > start)
				? candidate : null);
		};
		const onInput = () => {
			syncMentionDraft(root, draftKey, field.value, before);
			before = undefined;
			checkCaret();
		};
		const onKey = (event) => {
			if (event.key !== 'Escape') return;
			setRequest(null);
		};
		field.addEventListener('beforeinput', remember);
		field.addEventListener('input', onInput);
		field.addEventListener('click', checkCaret);
		field.addEventListener('keydown', onKey);
		return () => {
			field.removeEventListener('beforeinput', remember);
			field.removeEventListener('input', onInput);
			field.removeEventListener('click', checkCaret);
			field.removeEventListener('keydown', onKey);
			setRequest(null);
		};
	}, [root, composer, draftKey]);

	useLayoutEffect(() => {
		if (position.current === null || !composer.current) return;
		const caret = position.current;
		position.current = null;
		composer.current.focus();
		composer.current.setSelectionRange(caret, caret);
	}, [value, composer]);

	const search = disabled ? undefined : request?.text;
	useEffect(() => {
		if (search === undefined) return;
		const abort = new AbortController();
		setFailed(false);
		const timer = setTimeout(async () => {
			try {
				const people = await committeeAttention(root).people({ p_query: search }, abort.signal);
				if (!abort.signal.aborted) setLoaded({ search, people });
			} catch {
				if (!abort.signal.aborted) setFailed(true);
			}
		}, 160);
		return () => {
			abort.abort();
			clearTimeout(timer);
		};
	}, [root, search]);

	const results = loaded?.search === search ? loaded?.people ?? null : null;

	function choose(person) {
		const field = composer.current;
		if (!field || !request || disabled) return;
		const size = field.value.length - (request.end - request.start) + person.display_name.length + 2;
		if (size > field.maxLength && field.maxLength > 0) return;
		const next = placeMention(root, draftKey, field.value, request, person);
		position.current = next.caret;
		setRequest(null);
		onChange(next.value);
	}

	return (
		<div className="loop-mention-picker">
			<button
				type="button"
				className="back"
				disabled={disabled}
				aria-expanded={!disabled && request !== null}
				aria-label="Mention member" title="Mention member"
				aria-controls={request ? chooser : undefined}
				onClick={() => {
					if (request) {
						setRequest(null);
						composer.current?.focus();
						return;
					}
					const field = composer.current;
					if (!field) return;
					const index = field.selectionStart;
					const end = field.selectionEnd;
					const needsSpace = Boolean(index && !/\s/.test(field.value[index - 1]));
					const prefix = needsSpace ? ' @' : '@';
					const next = field.value.slice(0, index) + prefix + field.value.slice(end);
					if (next.length > field.maxLength && field.maxLength > 0) return;
					syncMentionDraft(root, draftKey, next, { start: index, end });
					position.current = index + prefix.length;
					onChange(next);
					setRequest({ start: index + prefix.length - 1, end: index + prefix.length, text: '' });
				}}
			>
				@
			</button>
			{request && !disabled && (
				<div id={chooser} className="loop-mention-options" aria-label="Committee members"
					onKeyDown={(event) => {
						if (event.key === 'Escape') {
							setRequest(null);
							composer.current?.focus();
						}
					}}>
					{failed ? <p role="status">Committee members could not be loaded.</p> :
						results === null ? <p role="status">Finding committee members…</p> :
						results.length === 0 ? <p role="status">No matching committee members.</p> :
						<ul>{results.map((person, index) => {
							const matching = results.filter((candidate) => candidate.display_name === person.display_name);
							const label = matching.length > 1
								? person.display_name + ' (' + (matching.indexOf(person) + 1) + ' of ' + matching.length + ')'
								: person.display_name;
							return <li key={person.id}><button type="button" className="back"
								data-loop-mention-result={index}
								onMouseDown={(event) => event.preventDefault()}
								onClick={() => choose(person)}>{label}</button></li>;
						})}</ul>}
				</div>
			)}
		</div>
	);
}

const namesByRoot = new WeakMap();

function mentionNameLookup(root) {
	if (namesByRoot.has(root)) return namesByRoot.get(root);
	const names = new Map();
	const pending = new Map();
	let queued = false;
	async function flush() {
		queued = false;
		const batch = [...pending.entries()].slice(0, 100);
		for (const [id] of batch) pending.delete(id);
		if (pending.size) queueMicrotask(flush);
		try {
			const people = await committeeAttention(root).people({ p_ids: batch.map(([id]) => id) });
			const found = new Map(people.map((person) => [person.id, person.display_name]));
			for (const [id, callbacks] of batch) {
				const name = found.get(id) ?? 'Member';
				names.set(id, name);
				callbacks.forEach((callback) => callback(name));
			}
		} catch {
			for (const [, callbacks] of batch) callbacks.forEach((callback) => callback('Member'));
		}
	}
	function resolve(id) {
		if (names.has(id)) return Promise.resolve(names.get(id));
		return new Promise((done) => {
			if (!pending.has(id)) pending.set(id, []);
			pending.get(id).push(done);
			if (!queued) {
				queued = true;
				queueMicrotask(flush);
			}
		});
	}
	namesByRoot.set(root, resolve);
	return resolve;
}

export function useMentionNames(root, ids) {
	const [names, setNames] = useState({});
	const identity = ids.join(',');
	useEffect(() => {
		if (!root?.dataset.channel || !identity) return;
		let active = true;
		const getName = mentionNameLookup(root);
		Promise.all(identity.split(',').map(async (id) => [id, await getName(id)]))
			.then((entries) => {
				if (active) setNames(Object.fromEntries(entries));
			});
		return () => { active = false; };
	}, [root, identity]);
	return names;
}

export function ThreadMute(props) {
	return <ThreadPreference {...props} preference="mute" activeLabel="Unmute thread" inactiveLabel="Mute thread"
		errorLabel="Thread notification settings" />;
}

export function ThreadFollow(props) {
	return <ThreadPreference {...props} preference="follow" activeLabel="Unfollow thread" inactiveLabel="Follow thread"
		errorLabel="Thread follow settings" />;
}

function ThreadPreference({ root, threadId, preference, activeLabel, inactiveLabel, errorLabel }) {
	const [state, setState] = useState(null);
	const [error, setError] = useState('');
	const [saving, setSaving] = useState(false);
	const current = useRef(null);
	useEffect(() => {
		let live = true;
		current.current = threadId;
		setState(null);
		setError('');
		setSaving(false);
		committeeAttention(root)[preference](threadId)
			.then((enabled) => { if (live) setState({ threadId, enabled }); })
			.catch(() => { if (live) setError(errorLabel + ' are unavailable.'); });
		return () => {
			live = false;
			current.current = null;
		};
	}, [root, threadId, preference, errorLabel]);

	async function save() {
		if (saving || state?.threadId !== threadId) return;
		setSaving(true);
		setError('');
		try {
			const enabled = await committeeAttention(root)[preference](threadId, !state.enabled);
			if (current.current === threadId) setState({ threadId, enabled });
		} catch {
			if (current.current === threadId) setError(errorLabel + ' could not be saved.');
		} finally {
			if (current.current === threadId) setSaving(false);
		}
	}

	return (
		<div className="loop-thread-preference">
			{state?.threadId === threadId && <button type="button" className="back" onClick={save} disabled={saving}>
				{state.enabled ? activeLabel : inactiveLabel}
			</button>}
			{error && <p role="status">{error}</p>}
		</div>
	);
}

export function useMessageAttention(root, messageId, isRendered) {
	useEffect(() => {
		if (!messageId || !isRendered) return;
		const target = root.querySelector('[data-message="' + messageId + '"]');
		if (!target) return;
		let visible = false, complete = false, pending = false, active = true;
		const mark = async () => {
			if (!active || !visible || document.hidden || pending || complete) return;
			pending = true;
			try {
				await committeeAttention(root).read(messageId);
				complete = true;
				document.dispatchEvent(new Event('loop-attention-read'));
			} catch {
				// A returned notification remains unread when this write fails.
			} finally {
				pending = false;
			}
		};
		const observer = new IntersectionObserver(([entry]) => {
			visible = entry.isIntersecting;
			mark();
		});
		observer.observe(target);
		document.addEventListener('visibilitychange', mark);
		window.addEventListener('online', mark);
		return () => {
			active = false;
			observer.disconnect();
			document.removeEventListener('visibilitychange', mark);
			window.removeEventListener('online', mark);
		};
	}, [root, messageId, isRendered]);
}

export function AttentionInbox({ root }) {
	const [items, setItems] = useState(null);
	const [unread, setUnread] = useState(0);
	const panel = useRef();
	const [more, setMore] = useState(false);
	const [busy, setBusy] = useState(false);
	const [error, setError] = useState('');
	const refresh = useRef();
	const placements = useRef(null);
	if (!placements.current) {
		try {
			placements.current = JSON.parse(root.dataset.placements || '{}');
		} catch {
			placements.current = {};
		}
	}
	const channel = root.dataset.channel || null;

	useEffect(() => {
		let active = true, pending = false, refreshAgain = false, pages = 1;
		const abort = new AbortController();
		const load = async (cursor) => {
			if (!active) return;
			if (pending) {
				if (!cursor) refreshAgain = true;
				return;
			}
			pending = true;
			if (cursor) setBusy(true);
			try {
				const collected = [];
				let next = cursor, page, pageCount = 0;
				do {
					page = await committeeAttention(root).list(channel, next, abort.signal);
					if (!active) return;
					const batch = page.items.slice(0, 30);
					collected.push(...batch);
					next = batch.at(-1);
					pageCount++;
				} while (!cursor && pageCount < pages && page.items.length > 30);
				if (cursor) pages++;
				setItems((current) => cursor ? [...(current || []), ...collected] : collected);
				setUnread(page.unread);
				setMore(page.items.length > 30);
				setError('');
			} catch {
				if (active) {
					setItems(null);
					setUnread(0);
					setMore(false);
					setError('Committee notifications could not be loaded.');
				}
			} finally {
				pending = false;
				if (active) setBusy(false);
				if (refreshAgain) {
					refreshAgain = false;
					load();
				}
			}
		};
		const wake = () => {
			if (!document.hidden) load();
		};
		refresh.current = load;
		load();
		const interval = setInterval(wake, 30000);
		document.addEventListener('visibilitychange', wake);
		document.addEventListener('loop-attention-read', wake);
		document.addEventListener('loop-attention-change', wake);
		window.addEventListener('online', wake);
		return () => {
			active = false;
			abort.abort();
			clearInterval(interval);
			document.removeEventListener('visibilitychange', wake);
			document.removeEventListener('loop-attention-read', wake);
			document.removeEventListener('loop-attention-change', wake);
			window.removeEventListener('online', wake);
		};
	}, [root, channel]);

	return (
		<details ref={panel} className="loop-attention-inbox" onToggle={() => { if (panel.current?.open) refresh.current?.(); }}>
			<summary>Committee notifications{unread > 0 && ' · ' + unread + ' unread'}</summary>
			{error ? <p role="status">{error} <button type="button" onClick={() => refresh.current()}>Try again</button></p> :
				items === null ? <p role="status">Loading committee notifications…</p> :
				items.length === 0 ? <p>You have no committee notifications.</p> :
				<ul>{items.map((item) => {
					const base = placements.current[item.channel_id] || (channel === item.channel_id && root.dataset.permalink);
					const href = base ? attentionMessageUrl(base, item) : null;
					const title = item.actor_name + (item.kind === 'mention' ? ' mentioned you in ' : ' replied to a thread in ') + item.channel_name;
					return <li key={item.id} className={item.read ? undefined : 'loop-attention-unread'}>
						{href ? <a href={href}>{title}</a> : <span>{title} · Conversation page unavailable</span>}
						{!item.read && <small> Unread</small>}
					</li>;
				})}</ul>}
			{more && <button type="button" disabled={busy} onClick={() => refresh.current(items.at(-1))}>
				{busy ? 'Loading…' : 'Older notifications'}
			</button>}
		</details>
	);
}
