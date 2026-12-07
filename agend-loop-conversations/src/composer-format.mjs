export function changeSelection(value, start, end, command, link) {
	const edits = [];
	const replace = (start, end, text) => edits.push({ start, end, text });
	let selectionStart = start;
	let selectionEnd = end;

	if (command === 'list') {
		const first = start === 0 ? 0 : value.lastIndexOf('\n', start - 1) + 1;
		const lineEnd = value.indexOf('\n', end > start && value[end - 1] === '\n' ? end - 1 : end);
		const last = lineEnd === -1 ? value.length : lineEnd;
		const lines = value.slice(first, last).split('\n');
		const remove = lines.every((line) => line.startsWith('- '));
		let offset = first;
		for (const line of lines) {
			if (remove) replace(offset, offset + 2, '');
			else replace(offset, offset, '- ');
			offset += line.length + 1;
		}
		const shift = remove ? -2 : 2;
		selectionStart = start === end ? Math.max(first, start + shift) : first;
		selectionEnd = start === end ? selectionStart : last + shift * lines.length;
	} else if (command === 'bold') {
		if (start >= 2 && value.slice(start - 2, start) === '**' && value.slice(end, end + 2) === '**') {
			replace(start - 2, start, '');
			replace(end, end + 2, '');
			selectionStart -= 2;
			selectionEnd -= 2;
		} else {
			if (start === end) replace(start, end, '****');
			else {
				replace(start, start, '**');
				replace(end, end, '**');
			}
			selectionStart += 2;
			selectionEnd += 2;
		}
	} else {
		const url = link.url.replace(/[()]/g, (delimiter) => delimiter === '(' ? '%28' : '%29');
		const suffix = '](' + url + ')';
		const selected = value.slice(start, end);
		if (link.preserveLabel !== false && link.label && selected.trim() === link.label) {
			const labelStart = start + selected.length - selected.trimStart().length;
			const labelEnd = end - (selected.length - selected.trimEnd().length);
			replace(start, labelStart, '[');
			replace(labelEnd, end, suffix);
		} else {
			replace(start, end, '[' + link.label + suffix);
		}
		selectionStart = start + 1 + link.label.length + suffix.length;
		selectionEnd = selectionStart;
	}

	let nextValue = value;
	for (const edit of [...edits].reverse()) {
		nextValue = nextValue.slice(0, edit.start) + edit.text + nextValue.slice(edit.end);
	}
	return { value: nextValue, start: selectionStart, end: selectionEnd, edits };
}
