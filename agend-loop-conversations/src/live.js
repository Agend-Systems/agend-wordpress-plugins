import { PostgrestClient } from '@supabase/postgrest-js';
import { RealtimeClient } from '@supabase/realtime-js';
import {
	hideEmailDisplayNames,
	readProfileEnrichment,
	readProfilePhoto,
} from './profile-data.mjs';

const authorColumns = 'author:users!messages_author_id_fkey(display_name)';
const columns = `id,author_id,content,created_at,parent_id,reply_count,thread_status,${authorColumns},reactions:message_reactions(id,emoji,user_id)`;
const denied = () =>
	Object.assign(
		new Error('This conversation is available to committee members.'),
		{ status: 403 }
	);
function unwrap(result) {
	if (result.error) throw new Error('Loop could not load this conversation.');
	return result.data;
}

export function connect(root, notify, status, onDenied) {
	const id = root.dataset.channel;
	const endpoints = {
		session: root.dataset.sessionUrl,
		post: root.dataset.postUrl,
		profile: root.dataset.profileUrl,
	};
	let session,
		expires = 0,
		inflight,
		socket,
		db,
		closed = false;
	let visibleMessages = new Set(),
		visibleReactions = new Set();
	async function request(path, body, retryNonce = true, signal) {
		const res = await fetch(endpoints[path], {
			method: 'POST',
			credentials: 'same-origin',
			cache: 'no-store',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': root.dataset.nonce,
			},
			body: JSON.stringify(body || {}),
			signal,
		});
		if (
			res.status === 403 &&
			(
				await res
					.clone()
					.json()
					.catch(() => ({}))
			).code === 'rest_cookie_invalid_nonce'
		) {
			if (!retryNonce)
				throw new Error(
					'Your session could not be refreshed. Please try again.'
				);
			const renewed = await fetch(root.dataset.nonceUrl, {
				credentials: 'same-origin',
				cache: 'no-store',
				signal,
			});
			const nonce = (await renewed.text()).trim();
			if (renewed.ok && /^[a-z0-9]{10}$/i.test(nonce)) {
				root.dataset.nonce = nonce;
				return request(path, body, false, signal);
			}
			if (nonce !== '0' && nonce !== '-1')
				throw new Error(
					'Your session could not be refreshed. Please try again.'
				);
		}
		if ([401, 403].includes(res.status)) {
			if (path !== 'profile') onDenied();
			throw denied();
		}
		if (!res.ok)
			throw new Error('Loop could not complete the request. Please try again.');
		return res.json();
	}
	async function token() {
		if (closed) throw denied();
		if (session && Date.now() < expires) return session.token;
		inflight ??= request('session')
			.then((data) => {
				if (closed) throw denied();
				session = data;
				expires = Date.now() + Math.max(0, data.expires_in - 60) * 1000;
				return data.token;
			})
			.finally(() => {
				inflight = undefined;
			});
		return inflight;
	}
	async function open(directory = false) {
		await token();
		db = new PostgrestClient(session.url + '/rest/v1', {
			fetch: async (url, init) => {
				const headers = new Headers(init.headers);
				headers.set('apikey', session.key);
				headers.set('Authorization', 'Bearer ' + (await token()));
				return fetch(url, { ...init, headers, cache: 'no-store' });
			},
		});
		socket = new RealtimeClient(session.url + '/realtime/v1', {
			params: { apikey: session.key },
			accessToken: token,
		});
		const live = socket.channel('wp-conversation:' + id);
		for (const table of directory
			? ['messages', 'channels', 'channel_memberships']
			: ['messages', 'channels', 'message_reactions', 'channel_memberships']) {
			const change = { schema: 'public', table, event: '*' };
			if (table === 'messages') change.filter = 'channel_id=eq.' + id;
			if (table === 'channels') change.filter = 'id=eq.' + id;
			if (table === 'channel_memberships')
				change.filter = 'user_id=eq.' + session.member;
			live.on('postgres_changes', change, (event) => {
				if (
					table === 'message_reactions' &&
					!visibleMessages.has(event.new?.message_id) &&
					!visibleMessages.has(event.old?.message_id) &&
					!visibleReactions.has(event.old?.id)
				)
					return;
				notify();
			});
		}
		live.subscribe((state) => {
			if (closed) return;
			status(state === 'SUBSCRIBED' ? 'Live' : 'Reconnecting…');
			if (state === 'SUBSCRIBED') notify();
		});
		socket
			.channel('user:' + session.member, { config: { private: true } })
			.on('broadcast', { event: 'membership:revoked' }, ({ payload }) => {
				if (payload.channelId === id && payload.userId === session.member)
					onDenied();
			})
			.subscribe();
	}
	async function overview() {
		const member = unwrap(
			await db
				.from('channel_memberships')
				.select('channel_id,last_read_at')
				.eq('channel_id', id)
				.eq('user_id', session.member)
				.maybeSingle()
		);
		if (!member) throw denied();
		const channel = unwrap(
			await db
				.from('channels')
				.select('name,is_locked,is_archived')
				.eq('id', id)
				.maybeSingle()
		);
		if (!channel || channel.is_archived) throw denied();
		let unread = db
			.from('messages')
			.select('id,parent_id,created_at', { count: 'exact' })
			.eq('channel_id', id)
			.eq('is_deleted', false)
			.is('system_event', null)
			.neq('author_id', session.member);
		if (member.last_read_at)
			unread = unread.gt('created_at', member.last_read_at);
		const result = await unread.order('created_at').order('id').limit(1);
		return {
			channel,
			first: unwrap(result)[0] || null,
			count: result.count || 0,
		};
	}
	async function snapshot(parent, anchor, summary) {
		const { channel } = summary;
		const rootMessage = parent
			? unwrap(
					await hideEmailDisplayNames(db
						.from('messages')
						.select(`id,author_id,content,thread_status,${authorColumns}`))
						.eq('channel_id', id)
						.eq('id', parent)
						.is('parent_id', null)
						.eq('is_deleted', false)
						.maybeSingle()
				)
			: null;
		if (parent && !rootMessage)
			return { channel, parent: null, rows: [], member: session.member };
		let query = hideEmailDisplayNames(db.from('messages').select(columns))
			.eq('channel_id', id)
			.eq('is_deleted', false);
		query = parent
			? query.eq('parent_id', parent)
			: query.is('parent_id', null);
		let rows = unwrap(
			await query
				.order('created_at', { ascending: false })
				.order('id', { ascending: false })
				.limit(50)
		).reverse();
		if (
			anchor &&
			anchor.parent_id === parent &&
			rows.length === 50 &&
			anchor.created_at <= rows[0].created_at &&
			!rows.some((row) => row.id === anchor.id)
		) {
			let windowQuery = hideEmailDisplayNames(db.from('messages').select(columns))
				.eq('channel_id', id)
				.eq('is_deleted', false)
				.gte('created_at', anchor.created_at);
			windowQuery = parent
				? windowQuery.eq('parent_id', parent)
				: windowQuery.is('parent_id', null);
			rows = unwrap(
				await windowQuery.order('created_at').order('id').limit(50)
			);
		}
		visibleMessages = new Set(rows.map((row) => row.id));
		visibleReactions = new Set(
			rows.flatMap((row) => row.reactions.map((reaction) => reaction.id))
		);
		return {
			channel,
			parent: rootMessage,
			rows,
			member: session.member,
		};
	}
	async function profileRole(authorId, signal) {
		try {
			const { data, error } = await db
				.from('channel_memberships')
				.select('role')
				.eq('channel_id', id)
				.eq('user_id', authorId)
				.abortSignal(signal)
				.maybeSingle();
			return error ? null : data?.role;
		} catch {
			return null;
		}
	}
	async function react(row, emoji, enabled) {
		const table = db.from('message_reactions');
		const own = { message_id: row.id, emoji, user_id: session.member };
		const result = enabled
			? await table.insert(own)
			: await table.delete().match(own);
		if (result.error && !(enabled && result.error.code === '23505'))
			throw new Error('Your reaction could not be saved.');
	}
	return {
		open,
		snapshot,
		overview,
		profile(authorId, messageId, signal) {
			return {
				role: profileRole(authorId, signal),
				photo: readProfilePhoto(db, session?.url, id, authorId, messageId, signal),
				enrichment: readProfileEnrichment(
					(body, requestSignal) =>
						endpoints.profile && request('profile', body, true, requestSignal),
					messageId,
					signal
				),
			};
		},
		async read(item) {
			unwrap(
				await db
					.from('channel_memberships')
					.update({ last_read_at: item.created_at })
					.eq('channel_id', id)
					.eq('user_id', session.member)
					.or('last_read_at.is.null,last_read_at.lt.' + item.created_at)
			);
		},
		react,
		post: (content, parent) => request('post', { content, parent }),
		close() {
			closed = true;
			if (socket) {
				socket.removeAllChannels();
				socket.disconnect();
			}
			session = null;
		},
	};
}
