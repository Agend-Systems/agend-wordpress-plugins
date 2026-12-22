const React = window.wp.element;
const paths = {
	save: 'M6 4h12v17l-6-4-6 4z',
	saved: 'M4 12l5 5L20 6',
	report: 'M5 21V4q4-2 7 0t7 0v10q-4 2-7 0t-7 0',
	react: 'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0M8.5 10h.2m6.6 0h.2M8 14q4 5 8 0',
	list: 'M4 6h.5m4 0H20M4 12h.5m4 0H20M4 18h.5m4 0H20',
	link: 'M10 14l4-4M8 10l-3 3a4.25 4.25 0 0 0 6 6l3-3M10 8l3-3a4.25 4.25 0 0 1 6 6l-3 3',
	attach: 'M21 11L12 20A6 6 0 0 1 3.5 11.5l9-9A4 4 0 0 1 18.2 8.2l-9 9a2 2 0 0 1-2.8-2.8L15 6',
};
export function ActionIcon({ name }) {
	return (
		<svg
			aria-hidden="true"
			focusable="false"
			width="17"
			height="17"
			viewBox="0 0 24 24"
			fill="none"
			stroke="currentColor"
			strokeWidth="1.9"
			strokeLinecap="round"
			strokeLinejoin="round"
		>
			<path d={paths[name]} />
		</svg>
	);
}
