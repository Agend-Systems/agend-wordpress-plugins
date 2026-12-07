import { formatMessage } from './message-content.mjs';

const React = window.wp.element;

function renderParts(parts) {
	return parts.map((part, index) => {
		if (typeof part === 'string') return part;
		if (part.type === 'strong') {
			return <strong key={index}>{renderParts(part.children)}</strong>;
		}
		return (
			<a key={index} href={part.href} target="_blank" rel="noopener noreferrer">
				{renderParts(part.children)}
			</a>
		);
	});
}

export function MessageContent({ content }) {
	return renderParts(formatMessage(content));
}
