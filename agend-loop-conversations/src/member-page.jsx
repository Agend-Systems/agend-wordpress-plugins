const React = window.wp.element;
const mounted = [];

export function mountLoop(container, view, placements) {
	const root = React.createRoot(container);
	mounted.push({ root, placements });
	root.render(view);
}

// Someone else has signed in on this browser. Unmounting every view discards the
// previous member's messages, drafts and files. A reload is left to the reader,
// because an incorrectly cached page would otherwise reload forever.
document.addEventListener('loop-member-changed', () => {
	mounted.splice(0).forEach(({ root, placements }, index) => {
		const message = (key) => (
			<p key={key} role={index ? undefined : 'alert'}>
				You are signed in as a different member. Reload this page to continue.
			</p>
		);
		root.render(placements ? placements.map((node, key) => React.createPortal(message(key), node, key)) : message());
	});
});
