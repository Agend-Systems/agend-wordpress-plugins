import { formatMessage } from './message-content.mjs';
import { useMentionNames } from './attention';
import { nativeMentionIds } from './attention-data.mjs';

const React = window.wp.element;

function renderParts(parts, names) {
	return parts.map((part, index) => {
		if (typeof part === 'string') return part;
		if (part.type === 'mention') {
			return <span key={index} className="loop-mention">@{names[part.id] || 'Member'}</span>;
		}
		if (part.type === 'strong') {
			return <strong key={index}>{renderParts(part.children, names)}</strong>;
		}
		return (
			<a key={index} href={part.href} target="_blank" rel="noopener noreferrer">
				{renderParts(part.children, names)}
			</a>
		);
	});
}

export function MessageContent({ content, root }) {
	const names = useMentionNames(root, nativeMentionIds(content ?? ''));
	const blocks = [];
	let items = [];
	let lines = [];
	function flush() {
		if (items.length) blocks.push(<ul key={blocks.length}>{items.map((item, i) => <li key={i}>{renderParts(formatMessage(item), names)}</li>)}</ul>);
		if (lines.length) blocks.push(<p key={blocks.length}>{renderParts(formatMessage(lines.join('\n')), names)}</p>);
		items = [];
		lines = [];
	}
	for (const line of (content ?? '').split(/\r?\n/)) {
		const heading = /^#{1,6}[ \t]+(\S.*)$/.exec(line);
		if (heading) {
			flush();
			blocks.push(<p key={blocks.length} className="loop-message-heading">{renderParts(formatMessage(heading[1]), names)}</p>);
		} else if (!line.trim()) {
			flush();
		} else if (line.startsWith('- ')) {
			if (lines.length) flush();
			items.push(line.slice(2));
		} else {
			if (items.length) flush();
			lines.push(line);
		}
	}
	flush();
	return blocks;
}
