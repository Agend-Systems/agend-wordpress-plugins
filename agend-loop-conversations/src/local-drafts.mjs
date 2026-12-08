const sessions = new WeakMap();
const pending = new Map();
const bytes = (base64) => Uint8Array.from(atob(base64), (letter) => letter.charCodeAt(0));
const base64 = (buffer) => btoa(String.fromCharCode(...new Uint8Array(buffer)));

export function enableLocalDrafts(root, credentials) {
	if (
		!credentials ||
		!globalThis.crypto?.subtle ||
		sessions.get(root)?.slot === credentials.slot
	)
		return;
	try {
		const prefix = 'agend-loop-draft:' + credentials.site + ':';
		const scope = prefix + credentials.slot + ':';
		for (const name of Object.keys(localStorage)) {
			if (name.startsWith(prefix) && !name.startsWith(scope)) localStorage.removeItem(name);
		}
		const key = crypto.subtle.importKey('raw', bytes(credentials.key), 'AES-GCM', false, [
			'encrypt',
			'decrypt',
		]);
		sessions.set(root, { slot: credentials.slot, scope, key });
		root.dispatchEvent(new Event('loop-draft-ready'));
	} catch {
		/* The current tab still holds its draft when browser storage is unavailable. */
	}
}

async function decode(session, name, saved) {
	const [iv, ciphertext] = JSON.parse(saved);
	const data = await crypto.subtle.decrypt(
		{ name: 'AES-GCM', iv: bytes(iv), additionalData: new TextEncoder().encode(name) },
		await session.key,
		bytes(ciphertext)
	);
	return JSON.parse(new TextDecoder().decode(data));
}

export async function readDraft(root, target) {
	const session = sessions.get(root);
	if (!session) return;
	try {
		const name = session.scope + target;
		await pending.get(name);
		const saved = localStorage.getItem(name);
		if (saved) return await decode(session, name, saved);
	} catch {
		return undefined;
	}
}

export function writeDraft(root, target, payload, expected) {
	const session = sessions.get(root);
	if (!session) return;
	const name = session.scope + target;
	const write = async () => {
		if (expected !== undefined) {
			const record = localStorage.getItem(name);
			if (
				!record ||
				(await decode(session, name, record)).value !== expected ||
				localStorage.getItem(name) !== record
			)
				return;
		}
		if (!payload.value) {
			localStorage.removeItem(name);
			return;
		}
		const iv = crypto.getRandomValues(new Uint8Array(12));
		const data = new TextEncoder().encode(JSON.stringify(payload));
		const encrypted = await crypto.subtle.encrypt(
			{ name: 'AES-GCM', iv, additionalData: new TextEncoder().encode(name) },
			await session.key,
			data
		);
		localStorage.setItem(name, JSON.stringify([base64(iv), base64(encrypted)]));
	};
	const operation = Promise.resolve(pending.get(name))
		.then(() => (navigator.locks ? navigator.locks.request(name, write) : write()))
		.catch(() => {});
	pending.set(name, operation);
	operation.finally(() => {
		if (pending.get(name) === operation) pending.delete(name);
	});
}
