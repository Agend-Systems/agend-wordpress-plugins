import { AttachmentDrafts, AttachmentPicker, uploadLoopAttachment, useAttachments } from './attachments';
import { ComposerToolbar } from './composer-toolbar';
import { MentionPicker, encodeMentions, clearMentionDraft } from './attention';
import { readDraft, writeDraft } from './local-drafts.mjs';
import { applyMentionFormatting, syncMentionDraft } from './attention-data.mjs';
const React = window.wp.element;

export function MessageComposer({ root, targetKind, targetId, draftKey, field, value, mentions, onChange, attempts, send, onSaved, label, autoFocus, privateMessage }) {
	const upload = React.useCallback((file, key) => uploadLoopAttachment(root, { kind: targetKind, id: targetId }, file, key), [root, targetKind, targetId]);
	React.useSyncExternalStore(attempts.subscribe, attempts.snapshot);
	const busy = attempts.busy(draftKey);
	const files = useAttachments(upload, draftKey, busy, attempts);
	const [error, setError] = React.useState('');
	const mounted = React.useRef(false);
	React.useLayoutEffect(() => {
		mounted.current = true;
		if (autoFocus) field.current?.focus({ preventScroll: true });
		return () => { mounted.current = false; };
	}, [autoFocus, field]);
	const storageKey = [targetKind, targetId, draftKey].join(':');
	const latest = React.useRef();
	latest.current = { value, onChange };
	const edited = React.useRef(false);
	React.useEffect(() => {
		let active = true;
		async function restore() {
			const saved = await readDraft(root, storageKey);
			if (!active) return;
			if (edited.current || latest.current.value) {
				persist(latest.current.value);
				return;
			}
			if (!saved?.value) return;
			if (mentions) syncMentionDraft(root, draftKey, saved.value).ranges = saved.ranges || [];
			latest.current.onChange(saved.value);
		}
		root.addEventListener('loop-draft-ready', restore);
		restore();
		return () => { active = false; root.removeEventListener('loop-draft-ready', restore); };
	}, [root, storageKey]);
	function persist(text) {
		const ranges = mentions ? [...syncMentionDraft(root, draftKey, text).ranges] : [];
		writeDraft(root, storageKey, { value: text, ranges });
	}
	function change(text) {
		edited.current = true;
		persist(text);
		onChange(text);
	}
	async function submit(event) {
		event.preventDefault();
		const content = value.trim();
		if (!content && !files.count) return;
		const text = mentions ? encodeMentions(root, value, draftKey).trim() : content;
		const fingerprint = JSON.stringify([text, files.files.map((item) => item.key)]);
		const attempt = attempts.begin(draftKey, fingerprint);
		if (!attempt) return;
		setError('');
		try {
			const attachments = await files.prepare();
			if (!attempts.current(draftKey, attempt)) return;
			const saved = await send({ content: text, requestId: attempt.requestId, attachments });
			if (!attempts.finish(draftKey, attempt, true)) return;
			if (mentions) clearMentionDraft(root, draftKey, value);
			writeDraft(root, storageKey, { value: '' }, value);
			onChange('', value);
			if (mounted.current) onSaved(saved);
		} catch (err) {
			attempts.finish(draftKey, attempt, false);
			if (mounted.current && !err.shown) setError(err.message || 'Message could not be sent. Try again.');
		}
	}
	return <form className={'loop-compose' + (privateMessage ? ' loop-dm-compose' : '')} onSubmit={submit} {...files.dragProps}>
		<ComposerToolbar field={field} value={value} onChange={change} disabled={busy}
			onFormat={mentions ? (draft, edits) => applyMentionFormatting(root, draftKey, draft, edits) : undefined}>
			<AttachmentPicker draft={files} disabled={busy} />
			{mentions && <MentionPicker draftKey={draftKey} root={root} composer={field} value={value} onChange={change} disabled={busy} />}
		</ComposerToolbar>
		<AttachmentDrafts draft={files} disabled={busy} />
		<textarea aria-label={label} placeholder={label + '…'} ref={field} maxLength={10000} rows={privateMessage ? 3 : 2} readOnly={busy}
			value={value} onChange={(e) => change(e.target.value)} onPaste={files.paste} />
		{error && <p role="alert">{error}</p>}
		<button type="submit" disabled={busy || (!value.trim() && !files.count)}>{busy ? 'Sending…' : privateMessage ? 'Send message' : 'Send'}</button>
	</form>;
}
