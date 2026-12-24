// Every mounted view of a thread or DM shares the same draft and in-flight write.
export function createComposerState() {
	const requests = new Map();
	const files = new Map();
	const listeners = new Set();
	let revision = 0;
	function changed() {
		revision++;
		listeners.forEach((listener) => listener());
	}
	return {
		files,
		changed,
		subscribe(listener) { listeners.add(listener); return () => listeners.delete(listener); },
		snapshot: () => revision,
		busy: (key) => requests.get(key)?.busy === true,
		begin(key, fingerprint) {
			const previous = requests.get(key);
			if (previous?.busy) return null;
			const requestId = previous?.fingerprint === fingerprint ? previous.requestId : crypto.randomUUID();
			const attempt = { busy: true, fingerprint, requestId };
			requests.set(key, attempt);
			changed();
			return attempt;
		},
		current: (key, attempt) => requests.get(key) === attempt,
		finish(key, attempt, saved) {
			if (requests.get(key) !== attempt) return false;
			if (saved) {
				requests.delete(key);
				files.delete(key);
			} else {
				requests.set(key, { ...attempt, busy: false });
			}
			changed();
			return true;
		},
		clear() { requests.clear(); files.clear(); changed(); },
	};
}
