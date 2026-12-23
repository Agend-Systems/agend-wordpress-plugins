import { enableLocalDrafts } from './local-drafts.mjs';
import { committeeHistory } from './committee-history.mjs';
import { correctMessage } from './message-corrections.mjs';
import { committeeFindDecide } from './committee-find-decide.mjs';
import { PostgrestClient } from '@supabase/postgrest-js';
import { RealtimeClient } from '@supabase/realtime-js';
import { postSession, postWordPress } from './wp-rest.mjs';
import {
	hideEmailDisplayNames,
	readProfileEnrichment,
	readProfilePhoto,
} from './profile-data.mjs';

const authorColumns = 'author:users!messages_author_id_fkey(display_name)';
const attachmentColumns = 'attachments:message_attachments(id,file_name,file_size,mime_type)';
const columns = `id,author_id,content,created_at,parent_id,reply_count,thread_status,is_edited,system_event,${authorColumns},${attachmentColumns},reactions:message_reactions(id,emoji,user_id)`;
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
	let visibleMessages = new Set();
	async function request(path, body, signal) {
		try {
			if (path === 'session') return await postSession(root, endpoints.session);
			return await postWordPress(root, endpoints[path], body, signal);
		} catch (error) {
			if (![401, 403].includes(error.status)) throw error;
			if (path === 'post') {
				// The thread may have closed. The refresh decides whether membership has ended.
				notify();
				throw new Error('Your message was not posted. This conversation may have changed.');
			}
			if (path === 'session') onDenied();
			throw denied();
		}
	}
	async function token() {
		if (closed) throw denied();
		if (session && Date.now() < expires) return session.token;
		inflight ??= request('session')
			.then((data) => {
				if (closed) throw denied();
				session = data;
				enableLocalDrafts(root, data.draft);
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
			const change = { schema: 'public', table };
			if (table === 'messages') change.filter = 'channel_id=eq.' + id;
			if (table === 'channels') change.filter = 'id=eq.' + id;
			if (table === 'channel_memberships')
				change.filter = 'user_id=eq.' + session.member;
			for (const event of ['INSERT', 'UPDATE']) {
				live.on('postgres_changes', { ...change, event }, ({ new: row }) => {
					if (table === 'message_reactions' && !visibleMessages.has(row?.message_id)) return;
					if (table === 'messages' || table === 'channel_memberships') document.dispatchEvent(new Event('loop-attention-change'));
					notify();
				});
			}
		}
		live.subscribe((state) => {
			if (closed) return;
			status(state === 'SUBSCRIBED' ? 'Live' : 'Reconnecting…');
			if (state === 'SUBSCRIBED') notify();
		});
		const invalidations = {
			schema: 'public',
			table: 'loop_committee_invalidations',
			filter: 'channel_id=eq.' + id,
		};
		const reconcile = () => {
			if (!closed) notify();
		};
		socket
			.channel('wp-conversation-invalidations:' + id)
			.on('postgres_changes', { ...invalidations, event: 'INSERT' }, reconcile)
			.on('postgres_changes', { ...invalidations, event: 'UPDATE' }, reconcile)
			.subscribe((state) => {
				if (state === 'SUBSCRIBED') reconcile();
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
				.select('channel_id,last_read_at,role')
				.eq('channel_id', id)
				.eq('user_id', session.member)
				.maybeSingle()
		);
		if (!member) throw denied();
		const channel = unwrap(
			await db
				.from('channels')
				.select('name,is_locked,is_archived,channel_type')
				.eq('id', id)
				.maybeSingle()
		);
		if (!channel || channel.is_archived) throw denied();
		const { first, count } = await firstUnread(member.last_read_at);
		return {
			channel,
			canEditOlderMessages: ['owner', 'admin', 'moderator'].includes(member.role),
			first,
			count,
		};
	}
	async function firstUnread(lastRead) {
		let unread = db
			.from('messages')
			.select('id,parent_id,created_at', { count: 'exact' })
			.eq('channel_id', id)
			.eq('is_deleted', false).is('deleted_at', null)
			.is('system_event', null)
			.neq('author_id', session.member);
		if (lastRead) unread = unread.gt('created_at', lastRead);
		const result = await unread.order('created_at').order('id').limit(50);
		const rows = unwrap(result);
		const parents = [...new Set(rows.map((row) => row.parent_id).filter(Boolean))];
		const open = new Set(parents.length ? unwrap(await db.from('messages').select('id').eq('channel_id', id)
			.in('id', parents).eq('is_deleted', false).is('deleted_at', null)).map((row) => row.id) : []);
		const index = rows.findIndex((row) => !row.parent_id || open.has(row.parent_id));
		const first = rows[index] || null;
		// Nobody can open a reply whose post was removed, so it cannot stay unread.
		// Never move the read position to the time of a message the member can still open.
		const removed = (first ? rows.slice(0, index) : rows)
			.filter((row) => !first || Date.parse(row.created_at) < Date.parse(first.created_at));
		if (removed.length) await read(removed.at(-1));
		if (!first && rows.length === 50) return firstUnread(rows.at(-1).created_at);
		return { first, count: Math.max(0, (result.count || 0) - (first ? index : rows.length)) };
	}
	async function read(item) {
		unwrap(
			await db
				.from('channel_memberships')
				.update({ last_read_at: item.created_at })
				.eq('channel_id', id)
				.eq('user_id', session.member)
				.or('last_read_at.is.null,last_read_at.lt.' + item.created_at)
		);
	}
	async function snapshot(parent, anchor, summary, current, direction) {
		const { channel, canEditOlderMessages } = summary;
		const rootMessage = parent
			? unwrap(
					await hideEmailDisplayNames(db
						.from('messages')
						.select(`id,author_id,content,created_at,thread_status,is_edited,system_event,${authorColumns},${attachmentColumns}`))
						.eq('channel_id', id)
						.eq('id', parent)
						.is('parent_id', null)
						.eq('is_deleted', false).is('deleted_at', null)
						.maybeSingle()
				)
			: null;
		if (parent && !rootMessage)
			return { channel, parent: null, rows: [], member: session.member };
		async function fetchRows(mode, cursor, limit, idsOnly = false) {
			let query = db.from('messages').select(idsOnly ? 'id' : columns)
				.eq('channel_id', id).eq('is_deleted', false).is('deleted_at', null);
			if (!idsOnly) query = hideEmailDisplayNames(query);
			query = parent ? query.eq('parent_id', parent) : query.is('parent_id', null);
			const ascending = mode === 'from' || mode === 'after';
			if (cursor) {
				const op = ascending ? 'gt' : 'lt';
				const tie = mode === 'from' ? 'gte' : op;
				query = query.or(`created_at.${op}.${cursor.created_at},and(created_at.eq.${cursor.created_at},id.${tie}.${cursor.id})`);
			}
			return unwrap(await query.order('created_at', { ascending }).order('id', { ascending }).limit(limit));
		}
		const history = await committeeHistory(fetchRows, anchor?.parent_id === parent ? anchor : null, current, direction);
		visibleMessages = new Set(history.rows.map((row) => row.id));
		return { channel, parent: rootMessage, member: session.member, canEditOlderMessages, history, rows: history.rows };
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
		search: (query, signal) => committeeFindDecide(db, id).search(query, signal),
		threadDecision: (threadId) => committeeFindDecide(db, id).threadDecision(threadId),
		saveDecision: (...args) => committeeFindDecide(db, id).saveDecision(...args),
		async messageAnchor(messageId) {
			return unwrap(await db.from('messages').select('id,parent_id,created_at')
				.eq('channel_id', id).eq('id', messageId).eq('is_deleted', false).is('deleted_at', null).is('system_event', null).maybeSingle());
		},
		open,
		snapshot,
		overview,
		profile(authorId, messageId, signal) {
			return {
				role: profileRole(authorId, signal),
				photo: readProfilePhoto(db, session?.url, id, authorId, messageId, signal),
				enrichment: readProfileEnrichment(
					(body, requestSignal) =>
						endpoints.profile && request('profile', body, requestSignal),
					messageId,
					signal
				),
			};
		},
		read,
		react,
		correct: (row, change) => correctMessage(db, 'loop_wp_correct_committee_message', { p_channel_id: id }, row.id, change),
		post: (content, parent, attachments, requestId) => request('post', { content, parent, attachments, request_id: requestId }),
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
