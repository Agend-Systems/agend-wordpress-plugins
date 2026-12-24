import { ActionIcon } from './action-icon';
import { postWordPress } from './wp-rest.mjs';

const React = window.wp.element;
const { useEffect, useRef, useState } = React;
const imageTypes = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
const acceptedTypes = [...imageTypes, 'application/pdf'];
const maximumSize = 3 * 1024 * 1024;
const maximumFiles = 5;
const uuid = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;

function endpoint(root, operation) {
	const url = new URL(root.dataset.attachmentsUrl);
	if (url.searchParams.has('rest_route')) {
		url.searchParams.set('rest_route', url.searchParams.get('rest_route').replace(/\/$/, '') + '/' + operation);
	} else {
		url.pathname = url.pathname.replace(/\/$/, '') + '/' + operation;
	}
	return url;
}

function readFile(file) {
	return new Promise((resolve, reject) => {
		const reader = new FileReader();
		reader.addEventListener('load', () => resolve(reader.result.split(',')[1]));
		reader.addEventListener('error', () => reject(new Error('This file could not be read.')));
		reader.readAsDataURL(file);
	});
}

export async function uploadLoopAttachment(root, target, file, uploadId = crypto.randomUUID()) {
	const result = await postWordPress(root, endpoint(root, 'upload'), {
		...target,
		filename: file.name,
		mime_type: file.type,
		bytes: await readFile(file),
		upload_id: uploadId,
	});
	if (!uuid.test(result.id)) throw new Error('The attachment could not be saved.');
	return result.id;
}

export async function resolveLoopAttachment(root, attachment, kind, download = false) {
	const result = await postWordPress(root, endpoint(root, 'resolve'), {
		id: attachment.id,
		kind,
		download,
	});
	const url = new URL(result.url);
	if (url.protocol !== 'https:' && !(url.protocol === 'http:' && ['localhost', '127.0.0.1'].includes(url.hostname))) {
		throw new Error('This attachment is unavailable.');
	}
	return url.href;
}

export function useAttachments(upload, scope, disabled, store) {
	const drafts = store.files;
	const [uploading, setUploading] = useState(false);
	const [notice, setNotice] = useState('');
	const preparing = useRef(null);
	const files = drafts.get(scope) || [];

	function replace(items) {
		if (items.length) drafts.set(scope, items);
		else drafts.delete(scope);
		store.changed();
	}

	function add(incoming) {
		if (disabled || preparing.current) return;
		const items = [...(drafts.get(scope) || [])];
		let error = '';
		for (const file of incoming) {
			if (!acceptedTypes.includes(file.type) || file.size === 0 || file.size > maximumSize || file.name.length > 180) {
				error = 'Choose an image or PDF up to 3 MB with a filename of up to 180 characters.';
				continue;
			}
			if (items.length >= maximumFiles) {
				error = 'You can attach up to five files per message.';
				break;
			}
			items.push({ file, key: crypto.randomUUID(), ref: null });
		}
		setNotice(error);
		replace(items);
	}

	function prepare() {
		if (preparing.current) return preparing.current;
		const items = drafts.get(scope) || [];
		if (!items.length) return Promise.resolve([]);
		setUploading(true);
		setNotice('');
		preparing.current = (async () => {
			try {
				for (const item of items) {
					if (item.ref) continue;
					try {
						item.ref = await upload(item.file, item.key);
					} catch (error) {
						setNotice(error.status === 400
							? `${item.file.name} was not accepted. Its contents must match its file type. Remove it to send your message.`
							: `${item.file.name} could not be uploaded. Your files are still here. Try sending again.`);
						throw Object.assign(error, { shown: true });
					}
				}
				return items.map((item) => item.ref);
			} finally {
				preparing.current = null;
				setUploading(false);
			}
		})();
		return preparing.current;
	}

	return {
		files,
		count: files.length,
		uploading,
		notice,
		prepare,
		add,
		remove(key) {
			replace(files.filter((item) => item.key !== key));
			setNotice('');
		},
		clear() {
			replace([]);
			setNotice('');
		},
		paste(event) {
			const incoming = Array.from(event.clipboardData?.files || []);
			if (!incoming.length || disabled || preparing.current) return;
			if (!event.clipboardData.getData('text/plain')) event.preventDefault();
			add(incoming);
		},
		dragProps: {
			onDragOver(event) {
				if (Array.from(event.dataTransfer.types).includes('Files')) event.preventDefault();
			},
			onDrop(event) {
				const incoming = Array.from(event.dataTransfer.files);
				if (!incoming.length) return;
				event.preventDefault();
				add(incoming);
			},
		},
	};
}

export function AttachmentPicker({ draft, disabled }) {
	return <div className="loop-attachment-picker">
		<label className="loop-attachment-input" title="Attach files">
			<span><ActionIcon name="attach" /></span>
			<input type="file" aria-label="Attach files" multiple accept={acceptedTypes.join(',')} disabled={disabled || draft.uploading || draft.count >= maximumFiles}
				onChange={(event) => {
					draft.add(event.target.files);
					event.target.value = '';
				}} />
		</label>
	</div>;
}

export function AttachmentDrafts({ draft, disabled }) {
	return <>
		{draft.count > 0 && <ul className="loop-attachment-drafts" aria-label="Selected files">
			{draft.files.map(({ file, key }) => <li key={key}>
				<ActionIcon name="attach" />
				<span dir="auto">{file.name}</span>
				<button type="button" disabled={disabled || draft.uploading} aria-label={`Remove ${file.name}`} onClick={() => draft.remove(key)}>Remove</button>
			</li>)}
		</ul>}
		{draft.notice && <p className="loop-attachment-notice" role="status">{draft.notice}</p>}
	</>;
}

function MessageAttachment({ attachment, resolve }) {
	const [preview, setPreview] = useState(null);
	const [error, setError] = useState('');
	const [downloading, setDownloading] = useState(false);
	const latestResolve = useRef(resolve);
	latestResolve.current = resolve;

	useEffect(() => {
		if (!imageTypes.includes(attachment.mime_type)) return;
		let current = true;
		latestResolve.current(attachment, false).then((url) => {
			if (current) setPreview(url);
		}).catch(() => {});
		return () => { current = false; };
	}, [attachment.id, attachment.mime_type]);

	async function download() {
		if (downloading) return;
		setDownloading(true);
		setError('');
		try {
			const url = await latestResolve.current(attachment, true);
			const link = document.createElement('a');
			link.href = url;
			link.referrerPolicy = 'no-referrer';
			link.click();
		} catch {
			setError('This attachment could not be opened. Please try again.');
		} finally {
			setDownloading(false);
		}
	}

	return <li>
		{preview && <img src={preview} alt={attachment.file_name} loading="lazy" referrerPolicy="no-referrer" onError={() => setPreview(null)} />}
		<button type="button" onClick={download} disabled={downloading} aria-label={`Download ${attachment.file_name}`}>
			{downloading ? 'Opening…' : attachment.file_name}
		</button>
		{error && <p role="status">{error}</p>}
	</li>;
}

export function MessageAttachments({ attachments, resolve }) {
	const supported = Array.isArray(attachments)
		? attachments.filter((file) => uuid.test(file?.id) && typeof file.file_name === 'string')
		: [];
	if (!supported.length || !resolve) return null;
	return <ul className="loop-message-attachments" aria-label="Attachments">
		{supported.map((attachment) => <MessageAttachment key={attachment.id} attachment={attachment} resolve={resolve} />)}
	</ul>;
}
