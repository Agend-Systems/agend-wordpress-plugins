import { openDirectMessage } from './direct-messages';
import { displayName } from './profile-data.mjs';

const React = window.wp.element;
const channelRoles = new Map([
	['owner', 'Channel owner'],
	['admin', 'Channel administrator'],
	['moderator', 'Channel moderator'],
	['member', 'Committee member'],
]);

function Avatar({ name, url }) {
	const [failedUrl, setFailedUrl] = React.useState(null);
	const initials = name
		.split(/\s+/)
		.slice(0, 2)
		.map((part) => Array.from(part)[0])
		.join('')
		.toLocaleUpperCase();
	return (
		<span className="loop-author-avatar" aria-hidden="true">
			{url && url !== failedUrl ? (
				<img
					alt=""
					src={url}
					referrerPolicy="no-referrer"
					onError={() => setFailedUrl(url)}
				/>
			) : (
				initials
			)}
		</span>
	);
}

export function MessageAuthor({ row, loadProfile, snapshot }) {
	const name = displayName(row.author);
	if (!name || !row.author_id)
		return (
			<span className="loop-author-label">
				<Avatar name={name || 'Member'} />
				<strong>{name || 'Member'}</strong>
			</span>
		);
	return (
		<MemberProfile
			key={row.author_id}
			name={name}
			authorId={row.author_id}
			messageId={row.id}
			loadProfile={loadProfile}
			snapshot={snapshot}
		/>
	);
}

function MemberProfile({ name, authorId, messageId, loadProfile, snapshot }) {
	const [open, setOpen] = React.useState(false);
	const [role, setRole] = React.useState(null);
	const [avatarUrl, setAvatarUrl] = React.useState(null);
	const [profileResult, setProfileResult] = React.useState(null);
	const trigger = React.useRef(null);
	const card = React.useRef(null);
	const closeButton = React.useRef(null);
	const directoryLink = React.useRef(null);
	const messageButton = React.useRef(null);
	const id = React.useId();
	const enrichment = profileResult?.messageId === messageId ? profileResult.value : null;

	function close(restoreFocus = false) {
		if (restoreFocus) trigger.current?.focus({ preventScroll: true });
		setOpen(false);
	}

	React.useLayoutEffect(() => {
		if (!open) return;
		const button = trigger.current;
		const panel = card.current;
		const scrollArea = button.closest('.messages');
		const viewport = window.visualViewport;
		function place() {
			const anchor = button.getBoundingClientRect();
			const clip = scrollArea?.getBoundingClientRect();
			const left = viewport?.offsetLeft ?? 0;
			const top = viewport?.offsetTop ?? 0;
			const width = viewport?.width ?? document.documentElement.clientWidth;
			const height = viewport?.height ?? window.innerHeight;
			const edge = 8;
			if (
				anchor.bottom <= Math.max(top, clip?.top ?? top) ||
				anchor.top >= Math.min(top + height, clip?.bottom ?? top + height)
			) {
				setOpen(false);
				return;
			}
			panel.style.maxWidth = `${Math.max(0, width - 2 * edge)}px`;
			panel.style.maxHeight = `${Math.max(0, height - 2 * edge)}px`;
			const box = panel.getBoundingClientRect();
			const below = anchor.bottom + edge;
			const above = anchor.top - box.height - edge;
			const firstChoice = below + box.height <= top + height - edge ? below : above;
			const x = Math.max(
				left + edge,
				Math.min(anchor.left, left + width - box.width - edge)
			);
			const y = Math.max(
				top + edge,
				Math.min(firstChoice, top + height - box.height - edge)
			);
			panel.style.left = `${x}px`;
			panel.style.top = `${y}px`;
			panel.style.visibility = 'visible';
		}
		function dismissOutside(event) {
			if (!button.contains(event.target) && !panel.contains(event.target))
				setOpen(false);
		}
		place();
		closeButton.current.focus({ preventScroll: true });
		const observer = new ResizeObserver(place);
		observer.observe(panel);
		document.addEventListener('pointerdown', dismissOutside, true);
		document.addEventListener('focusin', dismissOutside);
		window.addEventListener('scroll', place, true);
		window.addEventListener('resize', place);
		viewport?.addEventListener('resize', place);
		viewport?.addEventListener('scroll', place);
		return () => {
			observer.disconnect();
			document.removeEventListener('pointerdown', dismissOutside, true);
			document.removeEventListener('focusin', dismissOutside);
			window.removeEventListener('scroll', place, true);
			window.removeEventListener('resize', place);
			viewport?.removeEventListener('resize', place);
			viewport?.removeEventListener('scroll', place);
		};
	}, [open]);

	React.useLayoutEffect(() => {
		function showEnrichment(value) {
			if ((!value?.directoryUrl && document.activeElement === directoryLink.current) ||
				(!value?.canMessage && document.activeElement === messageButton.current)) {
				closeButton.current?.focus({ preventScroll: true });
			}
			setProfileResult(value ? { messageId, value } : null);
		}
		if (!open || !snapshot) {
			showEnrichment(null);
			return;
		}
		const controller = new AbortController();
		const requests = loadProfile(authorId, messageId, controller.signal);
		requests.role.then((value) => {
			if (!controller.signal.aborted) setRole(channelRoles.get(value) ?? null);
		});
		requests.photo.then((value) => {
			if (!controller.signal.aborted) setAvatarUrl(value);
		});
		requests.enrichment
			.catch(() => null)
			.then((value) => {
				if (!controller.signal.aborted) showEnrichment(value);
			});
		return () => controller.abort();
	}, [open, authorId, messageId, loadProfile, snapshot]);

	return (
		<>
			<button
				ref={trigger}
				className="loop-author-label loop-profile-trigger"
				type="button"
				aria-label={`View profile for ${name}`}
				aria-haspopup="dialog"
				aria-expanded={open}
				aria-controls={open ? id : undefined}
				onClick={() => {
					if (open) close(true);
					else {
						setRole(null);
						setAvatarUrl(null);
						setOpen(true);
					}
				}}
			>
				<Avatar name={name} />
				<strong>{name}</strong>
			</button>
			{open &&
				React.createPortal(
					<div
						ref={card}
						id={id}
						className="agend-loop-member-card"
						role="dialog"
						aria-labelledby={`${id}-name`}
						onKeyDown={(event) => {
							if (event.key === 'Escape') {
								event.preventDefault();
								event.stopPropagation();
								close(true);
							}
							if (event.key === 'Tab') {
								const controls = [closeButton.current, directoryLink.current, messageButton.current].filter(Boolean);
								const index = controls.indexOf(event.target);
								const nextInCard = controls[index + (event.shiftKey ? -1 : 1)];
								// Resume the conversation's tab order when leaving the portal.
								if (!nextInCard) close(true);
							}
						}}
					>
						<Avatar name={name} url={avatarUrl} />
						<button
							ref={closeButton}
							className="loop-profile-close"
							type="button"
							aria-label="Close profile"
							onClick={() => close(true)}
						>
							<span aria-hidden="true">×</span>
						</button>
						<div className="loop-profile-details">
							<strong id={`${id}-name`}>{name}</strong>
							<span className="loop-profile-role" aria-live="polite">{role}</span>
							{enrichment?.badges.length > 0 && (
								<ul
									className="loop-profile-badges"
									aria-label="Achievements"
									role="list"
								>
									{enrichment.badges.map((badge) => (
											<li key={badge}>{badge}</li>
										))}
								</ul>
							)}
							{enrichment?.directoryUrl && (
								<a
									ref={directoryLink}
									className="loop-profile-directory-link"
									href={enrichment.directoryUrl}
									target="_blank"
									rel="noopener noreferrer"
									aria-description="Opens in a new tab"
								>
									View directory profile
								</a>
							)}
							{enrichment?.canMessage === true && (
								<button type="button" ref={messageButton} className="loop-profile-message"
									onClick={() => {
										close();
										openDirectMessage(messageId, name, () => trigger.current?.focus({ preventScroll: true }));
									}}>
									Message
								</button>
							)}
						</div>
					</div>,
					document.body
				)}
		</>
	);
}
