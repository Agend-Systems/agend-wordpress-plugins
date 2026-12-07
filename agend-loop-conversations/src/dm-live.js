import { RealtimeClient } from '@supabase/realtime-js';
import { postWordPress } from './wp-rest.mjs';
import { dmUuid } from './dm-data.mjs';

export function directMessageClient(root, onChange) {
	let socket;
	let session;
	let renew;
	let expiry;
	let closed = false;
	const lifetime = new AbortController();

	function request(operation, body, signal = lifetime.signal) {
		const url = new URL(root.dataset.endpoint);
		if (url.searchParams.has('rest_route')) {
			url.searchParams.set('rest_route', url.searchParams.get('rest_route') + operation);
		} else {
			url.pathname = url.pathname.replace(/\/?$/, '/') + operation;
		}
		return postWordPress(root, url, body, signal);
	}

	async function accessToken() {
		if (closed) throw new DOMException('Connection closed', 'AbortError');
		if (session && Date.now() < expiry) return session.token;
		renew ??= request('session').then((data) => {
			session = data;
			expiry = Date.now() + Math.max(0, data.expires_in - 60) * 1000;
			return data.token;
		}).finally(() => { renew = null; });
		return renew;
	}

	return {
		request,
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
			socket.channel(`wp-dm:${session.account}:${session.member}`)
				.on('postgres_changes', { ...invalidations, event: 'INSERT' }, onChange)
				.on('postgres_changes', { ...invalidations, event: 'UPDATE' }, onChange)
				.subscribe((state) => {
					if (state === 'SUBSCRIBED') onChange();
				});
			return session.member;
		},
		stopListening() {
			if (!socket) return;
			const previous = socket;
			socket = null;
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
