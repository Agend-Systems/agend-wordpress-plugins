const React = window.wp.element;
const quickReactions = ['👍', '❤️', '🎉'];
const time = new Intl.DateTimeFormat(undefined, {
	day: 'numeric',
	month: 'short',
	hour: 'numeric',
	minute: '2-digit',
});

export function displayName(author) {
	const name = author?.display_name?.trim();
	if (!name) return 'Member';
	if (!/^[\p{L}]+(?:[._][\p{L}]+)+$/u.test(name)) return name;
	return name
		.split(/[._]/)
		.map((part) => part[0].toLocaleUpperCase() + part.slice(1))
		.join(' ');
}

export function Message({
	row,
	grouped,
	thread,
	member,
	locked,
	pending,
	react,
	select,
}) {
	const [picker, setPicker] = React.useState(false);
	const name = displayName(row.author);
	const trigger = React.useRef(null);
	function toggle(emoji, enabled) {
		react(row, emoji, enabled);
		setPicker(false);
		trigger.current?.focus({ preventScroll: true });
	}
	const emojis = [
		...new Set([...row.reactions.map((r) => r.emoji), ...quickReactions]),
	];
	return (
		<article
			data-message={row.id}
			className={grouped ? 'loop-continuation' : ''}
			aria-label={name}
		>
			<div className="byline">
				{!grouped && (
					<>
						<span className="initial" aria-hidden="true">
							{name
								.split(/\s+/)
								.slice(0, 2)
								.map((p) => p[0])
								.join('')
								.toLocaleUpperCase()}
						</span>
						<strong>{name}</strong>
					</>
				)}
				<time dateTime={row.created_at}>
					{time.format(new Date(row.created_at))}
				</time>
			</div>
			<p>{row.content}</p>
			<div className="loop-actions">
				{emojis.map((emoji) => {
					const matches = row.reactions.filter((r) => r.emoji === emoji),
						mine = matches.some((r) => r.user_id === member);
					const selected = pending[row.id + emoji] ?? mine,
						count = matches.length + Number(selected) - Number(mine);
					return (
						count > 0 && (
							<button
								key={emoji}
								type="button"
								aria-label={emoji + ' reaction'}
								aria-pressed={selected}
								disabled={locked || pending[row.id + emoji] !== undefined}
								onClick={() => react(row, emoji, !selected)}
							>
								{emoji} {count}
							</button>
						)
					);
				})}
				{!locked && (
					<button
						ref={trigger}
						type="button"
						aria-label="Add reaction"
						aria-expanded={picker}
						onClick={() => setPicker(!picker)}
					>
						☺︎ +
					</button>
				)}
				{picker && !locked && (
					<span
						role="group"
						aria-label="Choose a reaction"
						onKeyDown={(e) => {
							if (e.key === 'Escape') {
								setPicker(false);
								trigger.current?.focus();
							}
						}}
					>
						{quickReactions.map((emoji) => {
							const mine =
								pending[row.id + emoji] ??
								row.reactions.some(
									(r) => r.emoji === emoji && r.user_id === member
								);
							return (
								<button
									type="button"
									key={emoji}
									disabled={pending[row.id + emoji] !== undefined}
									aria-label={'Choose ' + emoji}
									aria-pressed={mine}
									onClick={() => toggle(emoji, !mine)}
								>
									{emoji}
								</button>
							);
						})}
					</span>
				)}
				{!thread && (
					<button type="button" onClick={() => select(row)}>
						{row.reply_count
							? row.reply_count +
								(row.reply_count === 1 ? ' reply' : ' replies')
							: 'Reply'}
					</button>
				)}
			</div>
		</article>
	);
}
