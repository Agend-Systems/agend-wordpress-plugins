import { ActionIcon } from './action-icon';
import { SaveActions } from './saved-items';
import { MessageAttachments } from './attachments';
import { ReportLoopMessage } from './loop-safety';
import { MessageAuthor } from './member-profile';
import { MessageCorrections } from './message-corrections';
import { MessageContent } from './message-content';
import { displayName } from './profile-data.mjs';

const React = window.wp.element;
const quickReactions = ['👍', '❤️', '🎉'];
const time = new Intl.DateTimeFormat(undefined, {
	day: 'numeric',
	month: 'short',
	hour: 'numeric',
	minute: '2-digit',
});

export function Message({
	row,
	root,
	decisionAction,
	onCorrect,
	canEdit,
	removePrompt,
	resolveFile,
	highlight,
	grouped,
	thread,
	member,
	locked,
	pending,
	react,
	select,
	loadProfile,
	snapshot,
}) {
	const [picker, setPicker] = React.useState(false);
	const name = displayName(row.author) || 'Member';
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
			tabIndex={-1}
			data-highlighted={highlight || undefined}
			data-message={row.id}
			className={grouped ? 'loop-continuation' : ''}
			aria-label={name}
		>
			<div className="byline">
				{!grouped && (
					<MessageAuthor row={row} loadProfile={loadProfile} snapshot={snapshot} />
				)}
				<time dateTime={row.created_at}>
					{time.format(new Date(row.created_at))}
				</time>
				{row.is_edited && <small>Edited</small>}
			</div>
			<MessageContent root={root} content={row.content} />
			<MessageAttachments attachments={row.attachments || []} resolve={resolveFile} />
			<div className="loop-actions">
				{decisionAction}
				{snapshot?.channel?.channel_type === 'committee' && <SaveActions root={root} kind="committee" row={row} />}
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
						className="loop-quiet-action" aria-label="Add reaction"
						aria-expanded={picker}
						onClick={() => setPicker(!picker)}
					>
						<ActionIcon name="react" />React
					</button>
				)}
				{snapshot?.channel?.channel_type === 'committee' && row.author_id !== member && (
					<ReportLoopMessage root={root} kind="committee" location={root.dataset.channel} row={row} />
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
			{onCorrect && <MessageCorrections row={row} onCorrect={onCorrect} canEdit={canEdit} removePrompt={removePrompt} />}
		</article>
	);
}
