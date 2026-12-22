import { committeeAttention } from './attention-client';
import { attentionMessageUrl } from './attention-data.mjs';
import { MessageContent } from './message-content';

const React = window.wp.element;
const { useEffect, useRef, useState } = React;
const pageSize = 30;
const visitDate = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
const dueDate = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeZone: 'UTC' });

function CatchupSection({ title, items, placements, showDueDate = false }) {
	if (!items.length) return null;
	return (
		<section aria-label={title}>
			<h3>{title}</h3>
			<ul>
				{items.map((item) => {
					const href = attentionMessageUrl(placements[item.channel_id], item);
					return (
						<li key={item.kind + ':' + item.id}>
							<a href={href}>{item.kind === 'reply' ? 'Open reply in ' : 'Open decision in '}{item.channel_name}</a>
							{showDueDate && item.due_date && (
								<small> · Due <time dateTime={item.due_date}>{dueDate.format(new Date(item.due_date))}</time></small>
							)}
							{item.excerpt && <div className="loop-catchup-excerpt"><MessageContent content={item.excerpt} /></div>}
						</li>
					);
				})}
			</ul>
		</section>
	);
}

export function CommitteeCatchup({ root }) {
	const [snapshot, setSnapshot] = useState(null);
	const [error, setError] = useState('');
	const [busy, setBusy] = useState(false);
	const requestPage = useRef(null);
	const [placements] = useState(() => {
		try {
			return JSON.parse(root.dataset.placements || '{}');
		} catch {
			return {};
		}
	});

	useEffect(() => {
		const abort = new AbortController();
		let windowUntil = null;
		let pages = 1;
		let pending = false;
		let refreshAgain = false;

		async function load(cursor) {
			if (abort.signal.aborted) return;
			if (pending) {
				if (!cursor) refreshAgain = true;
				return;
			}
			pending = true;
			if (cursor) setBusy(true);
			try {
				const collected = [];
				let page, next = cursor, remaining = cursor ? 1 : pages;
				do {
					page = await committeeAttention(root).catchup(Object.keys(placements), windowUntil, next, abort.signal);
					if (abort.signal.aborted) return;
					windowUntil = page.until;
					const batch = page.items.slice(0, pageSize);
					collected.push(...batch);
					next = batch.at(-1);
					remaining--;
				} while (remaining > 0 && page.items.length > pageSize);
				if (cursor) pages++;
				setSnapshot((previous) => ({
					since: page.since,
					until: page.until,
					items: cursor ? [...(previous?.items ?? []), ...collected] : collected,
					more: page.items.length > pageSize,
				}));
				setError('');
			} catch (problem) {
				if (abort.signal.aborted) return;
				if (problem.status === 400) windowUntil = null;
				pages = 1;
				setSnapshot(null);
				setError('Committee catch-up could not be loaded.');
			} finally {
				pending = false;
				if (!abort.signal.aborted) setBusy(false);
				if (refreshAgain) {
					refreshAgain = false;
					load();
				}
			}
		}

		const refresh = () => {
			if (!document.hidden) load();
		};
		const restore = (event) => {
			if (!event.persisted) return;
			windowUntil = null;
			pages = 1;
			refresh();
		};
		requestPage.current = load;
		load();
		const timer = setInterval(refresh, 60000);
		window.addEventListener('online', refresh);
		window.addEventListener('pageshow', restore);
		document.addEventListener('visibilitychange', refresh);
		return () => {
			abort.abort();
			clearInterval(timer);
			window.removeEventListener('online', refresh);
			window.removeEventListener('pageshow', restore);
			document.removeEventListener('visibilitychange', refresh);
		};
	}, [root, placements]);

	const items = (snapshot?.items ?? []).filter((item) => Object.hasOwn(placements, item.channel_id));
	return (
		<section className="loop-catchup" aria-label="Since your last visit">
			<h2>Since your last visit</h2>
			{error ? <p role="status">{error} <button type="button" onClick={() => requestPage.current()}>Try again</button></p> :
				snapshot === null ? <p role="status">Loading committee updates…</p> : <>
					<p className="loop-catchup-dates">
						Updates since <time dateTime={snapshot.since}>{visitDate.format(new Date(snapshot.since))}</time>
						{' through '}<time dateTime={snapshot.until}>{visitDate.format(new Date(snapshot.until))}</time>.
					</p>
					{items.length === 0 && <p>No new decisions, actions or replies in followed threads.</p>}
					<CatchupSection title="Actions assigned to me" items={items.filter((item) => item.assigned_to_me)} placements={placements} showDueDate />
					<CatchupSection title="Decisions" items={items.filter((item) => item.kind === 'decision')} placements={placements} />
					<CatchupSection title="Replies in followed threads" items={items.filter((item) => item.kind === 'reply')} placements={placements} />
					{snapshot.more && <button type="button" disabled={busy} onClick={() => requestPage.current(items.at(-1))}>
						{busy ? 'Loading…' : 'More committee updates'}
					</button>}
				</>}
		</section>
	);
}
