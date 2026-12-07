const emailInDisplayName = /[^\s<>@]+@[^\s<>@]+/;
const sqlEmailInDisplayName = '[^[:space:]<>@]+@[^[:space:]<>@]+';
const uuid = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;

export function displayName(author) {
	const name =
		typeof author?.display_name === 'string' ? author.display_name.trim() : '';
	if (!name || emailInDisplayName.test(name)) return null;
	if (!/^[\p{L}]+(?:[._][\p{L}]+)+$/u.test(name)) return name;
	return name
		.split(/[._]/)
		.map((part) => part[0].toLocaleUpperCase() + part.slice(1))
		.join(' ');
}

export function hideEmailDisplayNames(query) {
	// Filter the embedded author, while leaving the outer message visible.
	return query.not('author.display_name', 'match', sqlEmailInDisplayName);
}

export async function readProfilePhoto(
	db,
	projectUrl,
	channelId,
	authorId,
	messageId,
	signal
) {
	try {
		if (!uuid.test(authorId)) return null;
		const project = new URL(projectUrl);
		if (project.protocol !== 'https:' || project.username || project.password)
			return null;
		const objectUrl = `${project.origin}/storage/v1/object/public/account_image/${authorId}`;
		const escapedUrl = objectUrl.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
		const pattern = `^${escapedUrl}([?]v=[A-Za-z0-9_-]{16})?$`;
		const { data, error } = await db
			.from('messages')
			.select('author:users!messages_author_id_fkey!inner(avatar_url)')
			.eq('id', messageId)
			.eq('channel_id', channelId)
			.eq('author_id', authorId)
			.eq('is_deleted', false)
			.filter('author.avatar_url', 'match', pattern)
			.abortSignal(signal)
			.maybeSingle();
		const url = data?.author?.avatar_url;
		return !error &&
			typeof url === 'string' &&
			new RegExp(pattern).exec(url)?.[0] === url
			? url
			: null;
	} catch {
		return null;
	}
}

export async function readProfileEnrichment(request, message, signal) {
	const result = { badges: [], directoryUrl: null };
	try {
		if (!uuid.test(message) || signal?.aborted) return result;
		const data = await request({ message }, signal);
		if (signal?.aborted) return result;
		if (data?.canMessage === true) result.canMessage = true;
		if (Array.isArray(data?.badges)) {
			const badges = data.badges
				.filter((badge) => typeof badge === 'string')
				.map((badge) => badge.trim())
				.filter(Boolean);
			result.badges = [...new Set(badges)];
		}
		if (typeof data?.directoryUrl === 'string') {
			const url = new URL(data.directoryUrl);
			const local = ['localhost', '127.0.0.1'].includes(url.hostname);
			const trustedScheme =
				url.protocol === 'https:' || (url.protocol === 'http:' && local);
			if (trustedScheme && !url.username && !url.password)
				result.directoryUrl = url.href;
		}
	} catch {
		// Missing enrichment leaves the member's basic profile available.
	}
	return result;
}
