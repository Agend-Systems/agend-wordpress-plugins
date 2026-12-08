// A page includes one extra record to tell whether another page exists.
const pageSize = 50;

export async function committeeHistory(fetchRows, anchor, current, direction) {
	const first = current?.rows[0];
	const last = current?.rows.at(-1);
	if (first && (direction === 'earlier' || direction === 'newer')) {
		const earlier = direction === 'earlier';
		const found = await fetchRows(earlier ? 'before' : 'after', earlier ? first : last, pageSize + 1);
		const added = found.slice(0, pageSize);
		return earlier
			? { ...current, rows: [...added.reverse(), ...current.rows], hasEarlier: found.length > pageSize }
			: { ...current, rows: [...current.rows, ...added], hasNewer: found.length > pageSize };
	}

	if (first && !direction && (current.rows.length >= pageSize || current.hasEarlier || current.hasNewer)) {
		// Reconcile the loaded span, including edits and removals. A burst after a
		// disconnect can add at most one extra page without a reader action.
		const limit = current.rows.length + (current.hasNewer ? 0 : pageSize);
		const rows = [];
		let cursor = first;
		while (rows.length <= limit) {
			const count = Math.min(250, limit + 1 - rows.length);
			const batch = await fetchRows(rows.length ? 'after' : 'from', cursor, count);
			rows.push(...batch);
			if (batch.length < count) break;
			cursor = batch.at(-1);
		}
		if (rows.length) {
			const older = await fetchRows('before', rows[0], 1, true);
			return { rows: rows.slice(0, limit), hasEarlier: older.length > 0, hasNewer: rows.length > limit };
		}
	}

	const latest = await fetchRows('latest', null, pageSize + 1);
	const rows = latest.slice(0, pageSize).reverse();
	if (!current && anchor && latest.length > pageSize && !rows.some((row) => row.id === anchor.id)) {
		const [following, older] = await Promise.all([
			fetchRows('from', anchor, pageSize + 1),
			fetchRows('before', anchor, 1, true),
		]);
		if (following.length) return { rows: following.slice(0, pageSize), hasEarlier: older.length > 0, hasNewer: following.length > pageSize };
	}
	return { rows, hasEarlier: latest.length > pageSize, hasNewer: false };
}
