import { PostgrestClient } from '@supabase/postgrest-js';
import { postWordPress } from './wp-rest.mjs';

const clients = new WeakMap();

export function committeeAttention(root) {
	if (clients.has(root)) return clients.get(root);
	let session, expiry, pending;
	async function token() {
		if (session && Date.now() < expiry) return session;
		pending ??= postWordPress(root, root.dataset.sessionUrl)
			.then((data) => {
				expiry = Date.now() + Math.max(0, data.expires_in - 60) * 1000;
				session = data;
				return session;
			})
			.finally(() => { pending = undefined; });
		return pending;
	}
	async function rpc(name, args, signal, retry = true) {
		const current = await token();
		const db = new PostgrestClient(current.url + '/rest/v1', {
			headers: { apikey: current.key, Authorization: 'Bearer ' + current.token },
			fetch: (url, init) => fetch(url, { ...init, cache: 'no-store' }),
		});
		let query = db.rpc(name, args);
		if (signal) query = query.abortSignal(signal);
		const { data, error, status } = await query;
		if (status === 401 && retry) {
			if (session === current) expiry = 0;
			return rpc(name, args, signal, false);
		}
		if (error) throw Object.assign(new Error('Committee notifications are unavailable.'), { status });
		return data;
	}
	const api = {
		people: (arguments_, signal) => rpc('wordpress_loop_committee_people', {
			p_channel_id: root.dataset.channel, ...arguments_,
		}, signal),
		mute: (thread, muted) => rpc('wordpress_loop_thread_mute', {
			p_channel_id: root.dataset.channel, p_thread_id: thread, p_muted: muted ?? null,
		}),
		follow: (thread, followed) => rpc('wordpress_loop_thread_follow', {
			p_channel_id: root.dataset.channel, p_thread_id: thread, p_followed: followed ?? null,
		}),
		catchup: (channels, windowUntil, cursor, signal) => rpc('wordpress_loop_committee_catchup', {
			p_channel_ids: channels,
			p_window_until: windowUntil,
			p_before: cursor?.created_at ?? null,
			p_before_id: cursor?.id ?? null,
			p_before_kind: cursor?.kind ?? null,
		}, signal),
		list: (channel, cursor, signal) => rpc('wordpress_loop_committee_attention', {
			p_channel_id: channel ?? null, p_before: cursor?.created_at ?? null, p_before_id: cursor?.id ?? null,
		}, signal),
		read: (message) => rpc('wordpress_loop_committee_attention_read', {
			p_channel_id: root.dataset.channel, p_message_id: message,
		}),
	};
	clients.set(root, api);
	return api;
}
