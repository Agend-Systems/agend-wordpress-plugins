// Match only the inline formatting supported by the conversation surface.
const inline = /@\[(?<mention>[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})\]|(?<html><(?:!--|\/?[a-z][\w-]*(?=[\s/>]))[^<>\r\n]*>)|(?<marker>\*\*|__)(?<bold>[^\r\n]+?)\k<marker>|!?\[(?<label>(?:@\[[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\]|[^\[\]\r\n])+)\]\((?<destination>(?:[^\s<>()]|\([^\s<>()]*\))+)\)|(?<bare>https?:\/\/[^\s<>"'”’]+)/gi;

export function webUrl(value) {
	if (!/^https?:\/\//i.test(value) || /[\\\u0000-\u0020<>"']/.test(value)) return null;
	try {
		const url = new URL(value);
		return url.username || url.password ? null : value;
	} catch {
		return null;
	}
}

function plainUrl(candidate) {
	const closingBrackets = { ')': '(', ']': '[', '}': '{' };
	let url = candidate.replace(/[.,!?;:]+$/, '');
	while (closingBrackets[url.at(-1)]) {
		const closing = url.at(-1);
		const opening = closingBrackets[closing];
		if (url.split(closing).length <= url.split(opening).length) break;
		url = url.slice(0, -1);
	}
	return url;
}

export function formatMessage(content, allowLinks = true) {
	const parts = [];
	let position = 0;

	for (const match of content.matchAll(inline)) {
		const { html, bold, label, destination, bare, mention } = match.groups;
		if (html) continue;

		let part;
		let length = match[0].length;
		if (mention) {
			part = { type: 'mention', id: mention.toLowerCase() };
		} else if (bold) {
			part = { type: 'strong', children: formatMessage(bold, allowLinks) };
		} else if (allowLinks && label && !match[0].startsWith('!')) {
			const href = webUrl(destination);
			if (href) part = { type: 'link', href, children: formatMessage(label, false) };
		} else if (allowLinks && bare) {
			const preceding = content[match.index - 1];
			if (preceding && !/[\s([{<"'“‘]/.test(preceding)) continue;
			const text = plainUrl(bare);
			const href = webUrl(text);
			if (href) {
				part = { type: 'link', href, children: [text] };
				length = text.length;
			}
		}

		if (!part) continue;
		if (position < match.index) parts.push(content.slice(position, match.index));
		parts.push(part);
		position = match.index + length;
	}

	if (position < content.length) parts.push(content.slice(position));
	return parts;
}
