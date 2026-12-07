export function changeSelection(value, start, end, command, link) {
	let from = start;
	let to = end;
	let text = value.slice(start, end);
	let inset = 0;
	let length;
	if (command === 'list') {
		from = start === 0 ? 0 : value.lastIndexOf('\n', start - 1) + 1;
		const lineEnd = value.indexOf('\n', end > start && value[end - 1] === '\n' ? end - 1 : end);
		to = lineEnd === -1 ? value.length : lineEnd;
		const lines = value.slice(from, to).split('\n');
		const remove = lines.every((line) => line.startsWith('- '));
		text = lines.map((line) => remove ? line.slice(2) : '- ' + line).join('\n');
		if (start === end) inset = Math.max(0, start - from + (remove ? -2 : 2));
		length = start === end ? 0 : text.length;
	} else if (command === 'bold') {
		if (start >= 2 && value.slice(start - 2, start) === '**' && value.slice(end, end + 2) === '**') {
			from -= 2;
			to += 2;
		} else {
			inset = 2;
			length = text.length;
			text = '**' + text + '**';
		}
	} else {
		text = '[' + link.label + '](' + link.url + ')';
		inset = text.length;
		length = 0;
	}
	return { value: value.slice(0, from) + text + value.slice(to), start: from + inset, end: from + inset + (length ?? text.length) };
}
