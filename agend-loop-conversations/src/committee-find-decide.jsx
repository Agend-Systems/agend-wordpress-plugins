import { MessageContent } from './message-content';

const React = window.wp.element;
const { useEffect, useRef, useState } = React;
const resultKind = { post: 'Post', reply: 'Reply', attachment: 'File' };
const date = new Intl.DateTimeFormat(undefined, {
	day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC',
});

export function CommitteeSearch({ search, onOpen }) {
	const [query, setQuery] = useState('');
	const [results, setResults] = useState(null);
	const [status, setStatus] = useState('');
	const request = useRef(null);
	useEffect(() => () => request.current?.abort(), []);

	function clear() {
		request.current?.abort();
		setResults(null);
		setStatus('');
	}

	async function submit(event) {
		event.preventDefault();
		clear();
		const term = query.trim();
		if (term.length < 2) {
			setStatus('Enter at least two characters.');
			return;
		}
		const controller = new AbortController();
		request.current = controller;
		setStatus('Searching…');
		try {
			const found = await search(term, controller.signal);
			if (controller.signal.aborted) return;
			setResults(found);
			if (found.length === 30) setStatus('Showing the first 30 matches.');
			else if (!found.length) setStatus('No matching posts, replies or files.');
			else setStatus(found.length === 1 ? '1 match.' : found.length + ' matches.');
		} catch (error) {
			if (!controller.signal.aborted) setStatus(error.message);
		}
	}

	return (
		<div className="loop-committee-search">
			<form role="search" aria-label="Search this committee" onSubmit={submit}>
				<label>
					<span>Search this committee</span>
					<input
						type="search"
						value={query}
						maxLength={160}
						onChange={(event) => {
							clear();
							setQuery(event.target.value);
						}}
					/>
				</label>
				<button type="submit">Search</button>
			</form>
			{status && <p role="status">{status}</p>}
			{results?.length > 0 && (
				<ul aria-label="Committee search results">
					{results.map((result) => (
						<li key={result.attachment_id || result.id}>
							<button type="button" onClick={() => {
								clear();
								setQuery('');
								onOpen(result);
							}}>
								<small>{resultKind[result.kind]}</small> {result.excerpt}
							</button>
						</li>
					))}
				</ul>
			)}
		</div>
	);
}

export function ThreadDecision({ decision, onOpen, root, editAction }) {
	if (!decision) return null;
	return (
		<section className="loop-thread-decision" aria-label="Thread decision">
			<h3>Decision</h3>
			<MessageContent root={root} content={decision.content} />
			{(decision.owner_name || decision.due_date) && (
				<dl>
					{decision.owner_name && <div><dt>Owner</dt><dd>{decision.owner_name}</dd></div>}
					{decision.due_date && (
						<div><dt>Due</dt><dd><time dateTime={decision.due_date}>
							{date.format(new Date(decision.due_date + 'T00:00:00Z'))}
						</time></dd></div>
					)}
				</dl>
			)}
			{decision.source_available === false
				? <p>The source reply was removed.</p>
				: <button type="button" onClick={() => onOpen(decision)}>Go to decision reply</button>}
			{editAction}
		</section>
	);
}

export function DecisionAction({ row, decision, roster, onSave }) {
	const [open, setOpen] = useState(false);
	const [ownerId, setOwnerId] = useState('');
	const [dueDate, setDueDate] = useState('');
	const [refreshContent, setRefreshContent] = useState(false);
	const [pending, setPending] = useState(false);
	const [error, setError] = useState('');
	const trigger = useRef(null);
	const saving = useRef(false);
	const isDecision = decision?.id === row.id;

	function edit() {
		setOwnerId(isDecision ? decision.owner_id || '' : '');
		setDueDate(isDecision ? decision.due_date || '' : '');
		setError('');
		setRefreshContent(false);
		setOpen(true);
	}

	function close() {
		setOpen(false);
		trigger.current?.focus();
	}

	async function submit(event) {
		event.preventDefault();
		if (saving.current) return;
		saving.current = true;
		setPending(true);
		setError('');
		try {
			await onSave(row.id, ownerId || null, dueDate || null, refreshContent);
			close();
		} catch (error) {
			setError(error.message);
		} finally {
			saving.current = false;
			setPending(false);
		}
	}

	return (
		<div className="loop-decision-action">
			<button type="button" ref={trigger} aria-expanded={open} onClick={() => {
				if (!pending) (open ? close : edit)();
			}}>
				{isDecision ? 'Edit decision' : 'Mark as decision'}
			</button>
			{open && (
				<form aria-label="Record decision" onSubmit={submit}>
					{decision && !isDecision && <p>This will replace the current thread decision.</p>}
					{isDecision && decision.source_available !== false && row.content !== decision.content && (
						<label>
							<input type="checkbox" checked={refreshContent} disabled={pending}
								onChange={(event) => setRefreshContent(event.target.checked)} />
							Adopt the edited reply wording
						</label>
					)}
					<label>
						Owner (optional)
						<select value={ownerId} onChange={(event) => setOwnerId(event.target.value)} disabled={pending}>
							<option value="">Unassigned</option>
							{roster.map(({ id, name }) => <option key={id} value={id}>{name}</option>)}
						</select>
					</label>
					<label>
						Due date (optional)
						<input
							type="date"
							value={dueDate}
							onChange={(event) => setDueDate(event.target.value)}
							min="0001-01-01"
							max="9999-12-31"
							disabled={pending}
						/>
					</label>
					<button type="submit" disabled={pending}>{pending ? 'Saving…' : 'Save decision'}</button>
					<button type="button" disabled={pending} onClick={close}>Cancel</button>
					{error && <p role="alert">{error}</p>}
				</form>
			)}
		</div>
	);
}
