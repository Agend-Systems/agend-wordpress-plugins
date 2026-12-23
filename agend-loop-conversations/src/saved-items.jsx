import { ActionIcon } from './action-icon';
import { postWordPress } from './wp-rest.mjs';
import { mountLoop } from './member-page';
import { resolveLoopAttachment } from './attachments';
import { attentionMessageUrl } from './attention-data.mjs';

const React = window.wp.element;
const { useEffect, useState } = React;
const request = (root, body, signal) =>
	postWordPress(root, root.dataset.savedUrl, body, signal);

function SaveButton({ root, kind, message, file }) {
	const [state, setState] = useState('idle');
	const [error, setError] = useState(false);
	const noun = file ? file.file_name : 'message';
	async function save() {
		setState('busy');
		setError(false);
		try {
			await request(root, {
				operation: 'save',
				kind,
				message_id: message,
				attachment_id: file?.id,
			});
			setState('saved');
			document.dispatchEvent(new Event('loop-saved-change'));
		} catch {
			setState('idle');
			setError(true);
		}
	}
	return (
		<>
			<button
				type="button"
				className="loop-quiet-action"
				disabled={state === 'busy'}
				onClick={save}
				aria-label={state === 'saved' ? noun + ' saved for later' : 'Save ' + noun + ' for later'}
			>
				{!file && <ActionIcon name={state === 'saved' ? 'saved' : 'save'} />}
				{state === 'saved'
					? 'Saved'
					: state === 'busy'
						? 'Saving…'
						: file
							? 'Save ' + noun
							: 'Save'}
			</button>
			<span role="status" className="loop-sr-announcement">
				{state === 'saved' ? noun + ' saved for later.' : ''}
			</span>
			{error && <span role="status">Couldn’t save this item. Try again.</span>}
		</>
	);
}

export function SaveActions({ root, kind, row }) {
	if (!root.dataset.savedUrl) return null;
	return (
		<>
			<SaveButton root={root} kind={kind} message={row.id} />
			{row.attachments?.length > 0 && (
				<details className="loop-save-actions">
					<summary>Save files</summary>
					{row.attachments.map((file) => (
						<SaveButton key={file.id} root={root} kind={kind} message={row.id} file={file} />
					))}
				</details>
			)}
		</>
	);
}

function SavedGroup({ root, kind, placements }) {
	const [items, setItems] = useState(null);
	const [more, setMore] = useState(false);
	const [error, setError] = useState('');
	const [revision, setRevision] = useState(0);
	const [busy, setBusy] = useState(false);
	const generation = React.useRef(0);
	const shown = React.useRef(50);
	async function load(before, signal) {
		const ticket = ++generation.current;
		setBusy(true);
		try {
			let found = await request(root, { kind, operation: 'list', before }, signal);
			const next = found.slice(0, 50);
			while (!before && next.length < shown.current && found.length > 50) {
				found = await request(
					root,
					{ kind, operation: 'list', before: next.at(-1).id },
					signal
				);
				next.push(...found.slice(0, 50));
			}
			if (ticket !== generation.current || signal?.aborted) return;
			setItems((old) => [...(before ? old : []), ...next]);
			shown.current = before ? shown.current + next.length : Math.max(50, next.length);
			setMore(found.length > 50);
			setError('');
		} catch (e) {
			if (ticket !== generation.current || signal?.aborted) return;
			setItems([]);
			setMore(false);
			setError([401, 403].includes(e.status) ? '' : 'Saved items could not be loaded.');
		} finally {
			if (ticket === generation.current && !signal?.aborted) setBusy(false);
		}
	}
	useEffect(() => {
		const life = new AbortController();
		const refresh = () => setRevision((value) => value + 1);
		const onVisible = () => {
			if (!document.hidden) refresh();
		};
		load(undefined, life.signal);
		document.addEventListener('loop-saved-change', refresh);
		document.addEventListener('visibilitychange', onVisible);
		// Recheck access while the private list remains open.
		const timer = setInterval(onVisible, 60000);
		return () => {
			life.abort();
			generation.current++;
			clearInterval(timer);
			document.removeEventListener('loop-saved-change', refresh);
			document.removeEventListener('visibilitychange', onVisible);
		};
	}, [root, kind, revision]);
	async function remove(item) {
		try {
			await request(root, {
				kind,
				operation: 'remove',
				message_id: item.message_id,
				attachment_id: item.attachment_id || undefined,
			});
			setRevision((v) => v + 1);
		} catch {
			setError('Couldn’t remove this saved item.');
		}
	}
	async function download(item) {
		try {
			const a = document.createElement('a');
			a.href = await resolveLoopAttachment(root, { id: item.attachment_id }, kind, true);
			a.referrerPolicy = 'no-referrer';
			a.click();
		} catch {
			setError('This file is unavailable.');
		}
	}
	function messageUrl(item) {
		if (kind === 'committee') {
			const base = placements[item.container_id];
			return (
				base &&
				attentionMessageUrl(base, {
					channel_id: item.container_id,
					thread_id: item.thread_id,
					message_id: item.message_id,
				})
			);
		}
		const url = new URL(root.dataset.inboxUrl);
		url.searchParams.set('loop_dm', item.container_id);
		url.searchParams.set('loop_dm_message', item.message_id);
		if (item.attachment_id) url.searchParams.set('loop_saved_file', item.attachment_id);
		return url.href;
	}
	return (
		<section aria-label={kind === 'dm' ? 'Saved private messages' : 'Saved committee items'}>
			<h3>{kind === 'dm' ? 'Private messages' : 'Committee conversations'}</h3>
			{items === null ? (
				<p role="status">Loading…</p>
			) : !items.length && !error ? (
				<p>No saved items.</p>
			) : null}
			<ul>
				{items?.map((item) => {
					const href = messageUrl(item);
					return (
						<li key={item.id}>
							{item.attachment_id ? (
								<button type="button" onClick={() => download(item)}>
									{item.label}
								</button>
							) : href ? (
								<a href={href}>{item.label}</a>
							) : (
								<span>{item.label}</span>
							)}
							{item.attachment_id && href && <a href={href}>Open message</a>}
							<button
								type="button"
								onClick={() => remove(item)}
								aria-label={'Remove ' + item.label + ' from saved items'}
							>
								Remove
							</button>
						</li>
					);
				})}
			</ul>
			{more && (
				<button type="button" disabled={busy} onClick={() => load(items.at(-1).id)}>
					More saved items
				</button>
			)}
			{error && (
				<p role="status">
					{error}{' '}
					<button type="button" onClick={() => setRevision((v) => v + 1)}>
						Try again
					</button>
				</p>
			)}
		</section>
	);
}

function SavedList({ root }) {
	const [open, setOpen] = useState(false);
	const placements = JSON.parse(root.dataset.placements || '{}');
	return (
		<details onToggle={(e) => setOpen(e.currentTarget.open)}>
			<summary>Saved for later</summary>
			{open &&
				['committee', 'dm'].map((kind) => (
					<SavedGroup key={kind} kind={kind} root={root} placements={placements} />
				))}
		</details>
	);
}
export function startSavedItems() {
	document
		.querySelectorAll('[data-loop-saved]')
		.forEach((root) => mountLoop(root, <SavedList root={root} />));
}
