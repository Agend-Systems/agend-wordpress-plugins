import { ActionIcon } from './action-icon';
import { changeSelection } from './composer-format.mjs';
import { webUrl } from './message-content.mjs';

const React = window.wp.element;
export function ComposerToolbar({ field, value, onChange, onFormat, disabled, children }) {
	const [link, setLink] = React.useState(null);
	const [error, setError] = React.useState('');
	const address = React.useRef(null);
	const selection = React.useRef([0, 0]);
	const pendingSelection = React.useRef(null);
	React.useLayoutEffect(() => {
		const next = pendingSelection.current;
		if (!next || !field.current) return;
		pendingSelection.current = null;
		field.current.focus({ preventScroll: true });
		field.current.setSelectionRange(next.start, next.end);
	}, [field, value]);
	function update(command, options) {
		const input = field.current;
		if (!input || disabled) return;
		const [start, end] = options ? selection.current : [input.selectionStart, input.selectionEnd];
		const next = changeSelection(value, start, end, command, options);
		if (input.maxLength > 0 && next.value.length > input.maxLength) {
			setError('The formatted message exceeds the character limit.');
			return;
		}
		onFormat?.(value, next.edits);
		pendingSelection.current = next;
		onChange(next.value);
		setLink(null);
		setError('');
	}
	function openLink() {
		const input = field.current;
		selection.current = [input.selectionStart, input.selectionEnd];
		const text = value.slice(...selection.current);
		setLink({ label: text, url: webUrl(text) || '' });
		setError('');
	}
	function changeLink(fields) {
		setError('');
		setLink({ ...link, ...fields });
	}
	function insertLink() {
		const url = webUrl(link.url.trim());
		const label = link.label.trim() || url;
		if (!url || /[[\]\r\n]/.test(label)) {
			setError('Enter an http or https address and link text without square brackets.');
			return;
		}
		update('link', { label, url, preserveLabel: !link.labelEdited });
	}
	function closeLink() { setLink(null); setError(''); field.current?.focus(); }
	React.useEffect(() => { if (link !== null) address.current?.focus(); }, [link !== null]);
	return <>
		<div className="loop-compose-tools" role="group" aria-label="Message tools">
			<button type="button" disabled={disabled} aria-label="Bold" title="Bold" onClick={() => update('bold')}><strong>B</strong></button>
			<button type="button" disabled={disabled} aria-label="Bulleted list" title="Bulleted list" onClick={() => update('list')}><ActionIcon name="list" /></button>
			<button type="button" disabled={disabled} aria-expanded={!!link} onClick={link ? closeLink : openLink} aria-label="Link" title="Link"><ActionIcon name="link" /></button>
			{children}
		</div>
		{link && <div className="loop-link-fields" role="group" aria-label="Insert link" onKeyDown={(e) => {
			if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeLink(); }
			if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); insertLink(); }
		}}>
			<label>Web address<input ref={address} type="text" inputMode="url" value={link.url} onChange={(e) => changeLink({ url: e.target.value })} /></label>
			<label>Link text<input value={link.label} onChange={(e) => changeLink({ label: e.target.value, labelEdited: true })} /></label>
			<button type="button" onClick={insertLink}>Insert link</button>
			<button type="button" onClick={closeLink}>Cancel</button>
		</div>}
		{error && <span role="alert">{error}</span>}
	</>;
}
