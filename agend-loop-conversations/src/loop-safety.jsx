import { ActionIcon } from './action-icon';
import { displayName } from './profile-data.mjs';
import { postWordPress } from './wp-rest.mjs';

const React = window.wp.element;
const { useEffect, useId, useRef, useState } = React;

const reasonLabels = {
	spam: 'Spam',
	harassment: 'Harassment',
	off_topic: 'Off topic',
	other: 'Other',
};

export function requestLoopSafety(root, body, signal) {
	return postWordPress(root, root.dataset.safetyUrl, body, signal);
}

function SafetyDialog({ title, submitLabel, submit, onClose, changedTextMessage, children }) {
	const dialog = useRef(null);
	const pending = useRef(false);
	const [busy, setBusy] = useState(false);
	const [error, setError] = useState('');
	const heading = useId();

	useEffect(() => {
		dialog.current.showModal();
	}, []);

	async function confirm(event) {
		event.preventDefault();
		if (pending.current) return;
		pending.current = true;
		setBusy(true);
		setError('');
		try {
			await submit();
			dialog.current?.close();
		} catch (failure) {
			setError(failure.status === 400 && changedTextMessage
				? changedTextMessage
				: 'Loop could not complete your request. Please try again.');
		} finally {
			pending.current = false;
			setBusy(false);
		}
	}

	return <dialog ref={dialog} className="loop-safety-dialog loop-dm-dialog" aria-labelledby={heading} onClose={onClose} onCancel={(event) => {
		if (pending.current) event.preventDefault();
	}}>
		<form onSubmit={confirm}>
			<h2 id={heading}>{title}</h2>
			{children}
			{error && <p role="alert">{error}</p>}
			<div className="loop-safety-actions">
				<button type="button" autoFocus disabled={busy} onClick={() => dialog.current.close()}>Cancel</button>
				<button type="submit" disabled={busy}>{submitLabel}</button>
			</div>
		</form>
	</dialog>;
}

function ReportDialog({ root, kind, location, message, submit, onClose }) {
	const [reason, setReason] = useState('spam');
	const [details, setDetails] = useState('');
	const attempt = useRef(null);

	async function report() {
		if (attempt.current?.reason !== reason || attempt.current?.details !== details) {
			attempt.current = { reason, details, requestId: crypto.randomUUID() };
		}
		const response = await requestLoopSafety(root, {
			operation: 'report',
			kind,
			location_id: location,
			message_id: message.id,
			expected_content: message.content,
			reason,
			details,
			request_id: attempt.current.requestId,
		});
		if (!response.report_id) throw new Error('Missing report confirmation');
		submit();
	}

	return <SafetyDialog title="Report message" submitLabel="Send report" submit={report} onClose={onClose}
		changedTextMessage="Refresh the conversation and confirm the message text again.">
		<p>Organisation moderators receive the sender, message date, text below, and your reason and details.</p>
		{kind === 'dm'
			? <p>Your name will be included. Your other private messages and attachments stay private.</p>
			: <p>Your name will be included. Attachments stay in the conversation.</p>}
		<p>{message.author} · <time dateTime={message.sentAt}>{new Date(message.sentAt).toLocaleString()}</time></p>
		{message.content ? <blockquote>{message.content}</blockquote> : <p>This message has no text.</p>}
		<label>Reason
			<select value={reason} onChange={(event) => setReason(event.target.value)}>
				{Object.entries(reasonLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
			</select>
		</label>
		<label>Details (optional)
			<textarea maxLength={2000} value={details} onChange={(event) => setDetails(event.target.value)} />
		</label>
	</SafetyDialog>;
}

export function ReportLoopMessage({ root, kind, location, row, author }) {
	const trigger = useRef(null);
	const [message, setMessage] = useState(null);
	const [sent, setSent] = useState(false);
	if (!root.dataset.safetyUrl || typeof row.content !== 'string') return null;

	return <>
		<button type="button" ref={trigger} aria-label="Report message" className="loop-safety-trigger loop-quiet-action" onClick={() => {
			setSent(false);
			setMessage({
				id: row.id, content: row.content, sentAt: row.created_at,
				author: author ?? displayName(row.author) ?? 'Member',
			});
		}}><ActionIcon name="report" />Report</button>
		{sent && <span role="status">Report sent for moderation.</span>}
		{message && <ReportDialog root={root} kind={kind} location={location} message={message} submit={() => setSent(true)} onClose={() => {
			setMessage(null);
			trigger.current?.focus({ preventScroll: true });
		}} />}
	</>;
}

export function useDmSafety(root, conversation, revision) {
	const [status, setStatus] = useState(null);
	const request = useRef(null);

	useEffect(() => {
		if (!root.dataset.safetyUrl) return;
		const controller = new AbortController();
		request.current = controller;
		requestLoopSafety(root, { operation: 'status', conversation_id: conversation }, controller.signal).then((value) => {
			if (!controller.signal.aborted) setStatus(value);
		}).catch(() => {});
		return () => controller.abort();
	}, [root, conversation, revision]);

	async function setBlocked(blocked) {
		request.current?.abort();
		const value = await requestLoopSafety(root, { operation: 'block', conversation_id: conversation, blocked });
		if (typeof value.blocked_by_you !== 'boolean' || typeof value.can_send !== 'boolean') {
			throw new Error('Missing block confirmation');
		}
		request.current?.abort();
		setStatus(value);
	}

	return { status, setBlocked };
}

export function DmBlockControl({ name, blocked, setBlocked }) {
	const [open, setOpen] = useState(false);
	const trigger = useRef(null);
	const label = blocked ? 'Unblock member' : 'Block member';

	return <>
		<button type="button" ref={trigger} className="loop-safety-trigger" onClick={() => setOpen(true)}>{label}</button>
		{open && <SafetyDialog title={blocked ? `Unblock ${name}?` : `Block ${name}?`} submitLabel={label} submit={() => setBlocked(!blocked)} onClose={() => {
			setOpen(false);
			trigger.current?.focus({ preventScroll: true });
		}}>
			<p>{blocked
				? 'This removes your block. Existing messages stay in your history.'
				: 'Neither of you can send new direct messages to the other. Existing messages stay in your history.'}</p>
		</SafetyDialog>}
	</>;
}
