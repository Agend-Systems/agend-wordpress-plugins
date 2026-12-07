(function (wp) {
	const el = wp.element.createElement;
	wp.blocks.registerBlockType('agend/loop-conversation', {
		title: 'Loop Conversation',
		icon: 'format-chat',
		category: 'widgets',
		attributes: { channel: { type: 'string' } },
		edit({ attributes, setAttributes }) {
			const [channels, setChannels] = wp.element.useState([]);
			const [error, setError] = wp.element.useState('');
			wp.element.useEffect(() => {
				let mounted = true;
				wp.apiFetch({ path: '/agend-loop/v1/channels' }).then(
					(rows) => mounted && setChannels(rows),
					() =>
						mounted &&
						setError(
							'Sign in with a linked committee member account to select a channel.'
						)
				);
				return () => {
					mounted = false;
				};
			}, []);
			return el(
				'div',
				wp.blockEditor.useBlockProps(),
				el(wp.components.SelectControl, {
					label: 'Loop conversation',
					value: attributes.channel || '',
					help: error || 'Members can read, reply and react on this page.',
					options: [
						{ value: '', label: 'Select a private channel' },
						...channels.map((row) => ({ value: row.id, label: row.name })),
					],
					onChange: (channel) => setAttributes({ channel }),
				})
			);
		},
		save: () => null,
	});
})(window.wp);
