const React = window.wp.element;
const { useLayoutEffect, useRef, useState } = React;

export function MessageCorrections({ row, onCorrect, removePrompt, canEdit = true }) {
	const [mode, setMode] = useState(null);
	const [text, setText] = useState('');
	const [pending, setPending] = useState(false);
	const [error, setError] = useState('');
	const expected = useRef('');
	const saving = useRef(false);
	const edit = useRef(null);
	const remove = useRef(null);
	const control = useRef(null);
	const restore = useRef(null);

	useLayoutEffect(() => {
		if (mode === 'edit' && !canEdit) {
			setMode(null);
			remove.current?.focus({ preventScroll: true });
			return;
		}
		if (mode) control.current?.focus({ preventScroll: true });
	}, [mode, canEdit]);

	// A disabled button cannot take focus, so wait until saving has finished.
	useLayoutEffect(() => {
		if (mode || pending || !restore.current) return;
		restore.current.current?.focus({ preventScroll: true });
		restore.current = null;
	}, [mode, pending]);

	function open(next) {
		expected.current = row.content;
		setText(row.content);
		setError('');
		setMode(next);
	}

	function close() {
		restore.current = mode === 'remove' ? remove : edit;
		setMode(null);
	}

	async function save(event) {
		event.preventDefault();
		if (saving.current) return;
		const content = text.trim();
		const removeMessage = mode === 'remove';
		if (!removeMessage && !content && !row.attachments?.length) {
			setError('Enter a message.');
			return;
		}
		saving.current = true;
		setPending(true);
		setError('');
		try {
			await onCorrect(row, removeMessage ? { remove: true } : { content, expected: expected.current });
			close();
		} catch (error) {
			setError(error.message);
		} finally {
			saving.current = false;
			setPending(false);
		}
	}

	return (
		<div className="loop-message-corrections" onKeyDown={(event) => {
			if (event.key !== 'Escape' || !mode || saving.current) return;
			event.preventDefault();
			event.stopPropagation();
			close();
		}}>
			<div className="loop-message-correction-buttons">
				{canEdit && (
					<button type="button" ref={edit} disabled={pending} aria-expanded={mode === 'edit'}
						onClick={() => mode === 'edit' ? close() : open('edit')}>Edit message</button>
				)}
				<button type="button" ref={remove} disabled={pending} aria-expanded={mode === 'remove'}
					onClick={() => mode === 'remove' ? close() : open('remove')}>Remove message</button>
			</div>
			{mode && (
				<form aria-label={mode === 'edit' ? 'Edit message' : 'Remove message'} onSubmit={save}>
					{mode === 'edit' ? (
						<textarea aria-label="Edit message" rows={3} ref={control}
							value={text} maxLength={10000} disabled={pending}
							onChange={(event) => setText(event.target.value)} />
					) : <p>{removePrompt || 'Remove this message from the conversation?'}</p>}
					<div className="loop-message-correction-buttons">
						<button type="submit" disabled={pending}>
							{pending ? 'Saving…' : mode === 'edit' ? 'Save changes' : 'Confirm removal'}
						</button>
						<button type="button" disabled={pending} onClick={close}
							ref={mode === 'remove' ? control : null}>Cancel</button>
					</div>
					{error && <p role="alert">{error}</p>}
				</form>
			)}
		</div>
	);
}
