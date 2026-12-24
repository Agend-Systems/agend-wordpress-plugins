import { enableLocalDrafts } from './local-drafts.mjs';
import { PostgrestClient } from '@supabase/postgrest-js';
import { correctMessage } from './message-corrections.mjs';
import { RealtimeClient } from '@supabase/realtime-js';
import { postSession, postWordPress } from './wp-rest.mjs';
import { dmUuid } from './dm-data.mjs';
import { onLiveUpdates } from './live-updates.mjs';

export function directMessageClient(root, onChange) {
	let socket;
	let session;
	let renew;
	let expiry;
	let closed = false;
	let live = false;
	const lifetime = new AbortController();

	function request(operation, body, signal = lifetime.signal) {
		const url = new URL(root.dataset.endpoint);
		if (url.searchParams.has('rest_route')) {
			url.searchParams.set('rest_route', url.searchParams.get('rest_route') + operation);
		} else {
			url.pathname = url.pathname.replace(/\/?$/, '/') + operation;
		}
		if (operation === 'session') return postSession(root, url, signal);
		return postWordPress(root, url, body, signal);
	}

	async function accessToken() {
		if (closed) throw new DOMException('Connection closed', 'AbortError');
		if (session && Date.now() < expiry) return session.token;
		renew ??= request('session').then((data) => {
			session = data;
			enableLocalDrafts(root, data.draft);
			expiry = Date.now() + Math.max(0, data.expires_in - 60) * 1000;
			return data.token;
		}).finally(() => { renew = null; });
		return renew;
	}

	return {
		request,
		isLive: () => live,
		async correct(conversation, row, change) {
			const token = await accessToken();
			if (closed || !session) throw new Error('This private conversation is no longer available.');
			const db = new PostgrestClient(session.url + '/rest/v1', {
				headers: { apikey: session.key, Authorization: 'Bearer ' + token },
				fetch: (url, init) => fetch(url, { ...init, signal: lifetime.signal, cache: 'no-store' }),
			});
			await correctMessage(db, 'loop_wp_correct_dm', { p_conversation_id: conversation }, row.id, change);
		},
		async listen() {
			if (closed) return;
			if (socket) return session.member;
			await accessToken();
			if (closed || !dmUuid.test(session.account) || !dmUuid.test(session.member)) return;
			if (socket) return session.member;
			socket = new RealtimeClient(session.url + '/realtime/v1', {
				params: { apikey: session.key },
				accessToken,
			});
			const invalidations = {
				schema: 'public',
				table: 'loop_dm_invalidations',
				filter: `user_id=eq.${session.member}`,
			};
			onLiveUpdates(socket.channel(`wp-dm:${session.account}:${session.member}`), (ready) => {
				live = ready;
				if (live) onChange();
			})
				.on('postgres_changes', { ...invalidations, event: 'INSERT' }, onChange)
				.on('postgres_changes', { ...invalidations, event: 'UPDATE' }, onChange)
				.subscribe((state) => {
					if (state !== 'SUBSCRIBED') live = false;
				});
			return session.member;
		},
		stopListening() {
			if (!socket) return;
			const previous = socket;
			socket = null;
			live = false;
			void previous.removeAllChannels().finally(() => previous.disconnect());
			session = null;
			expiry = 0;
		},
		close() {
			closed = true;
			lifetime.abort();
			this.stopListening();
		},
	};
}
