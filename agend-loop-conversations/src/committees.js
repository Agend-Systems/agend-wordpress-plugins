import { connect } from './live';

export function conversationUrl(base, channel, thread) {
	const url = new URL(base, document.baseURI);
	url.searchParams.set('loop_channel', channel);
	if (thread) url.searchParams.set('loop_thread', thread);
	else url.searchParams.delete('loop_thread');
	return url.href;
}

export function startDirectories() {
	const shells = [
		...document.querySelectorAll('[data-loop-menu], [data-loop-directory]'),
	];
	const entries = new Map();
	let memberChanged = false;
	for (const shell of shells) {
		for (const node of shell.querySelectorAll('[data-loop-entry]')) {
			const id = node.dataset.channel;
			if (!entries.has(id)) entries.set(id, { node, status: 'loading' });
		}
	}
	function render() {
		for (const shell of shells) {
			const models = [...shell.querySelectorAll('[data-loop-entry]')].map((n) =>
				entries.get(n.dataset.channel)
			);
			const ready = models.filter((m) => m.status === 'ready');
			const count = ready.reduce((sum, m) => sum + m.data.count, 0);
			if (shell.hasAttribute('data-loop-menu')) {
				const badge = shell.querySelector('[data-loop-count]');
				badge.hidden = !count;
				badge.textContent = count ? count + ' unread' : '';
				const link = shell.closest('a');
				if (link) {
					link.dataset.directoryUrl ||= link.href;
					const active = ready.filter((m) => m.data.count);
					link.href =
						active.length === 1 &&
						models.every((m) => m.status === 'ready' || m.status === 'denied')
							? conversationUrl(
									active[0].node.dataset.url,
									active[0].node.dataset.channel
								)
							: link.dataset.directoryUrl;
				}
			} else {
				const notice = shell.querySelector('[role=status]');
				notice.textContent = memberChanged
					? 'You are signed in as a different member. Reload this page to continue.'
					: models.some((m) => m.status === 'error')
					? 'Some committees could not be loaded.'
					: models.some((m) => m.status === 'loading')
						? 'Loading committees…'
						: ready.length
							? ''
							: 'You have no committees on this page.';
				notice.hidden = !notice.textContent;
				for (const n of shell.querySelectorAll('[data-loop-entry]')) {
					const m = entries.get(n.dataset.channel);
					n.hidden = m.status !== 'ready';
					if (n.hidden) {
						n.replaceChildren();
						continue;
					}
					let link = n.querySelector('a');
					if (!link) {
						link = document.createElement('a');
						n.append(link);
					}
					link.href = conversationUrl(n.dataset.url, n.dataset.channel);
					link.textContent =
						m.data.channel.name +
						(m.data.count ? ' · ' + m.data.count + ' unread' : '');
				}
			}
		}
	}
	for (const m of entries.values()) {
		let client,
			timer,
			fetching = false,
			again = false,
			opened = false;
		const schedule = () => {
			clearTimeout(timer);
			timer = setTimeout(update, 100);
		};
		function deny() {
			m.status = 'denied';
			delete m.data;
			opened = false;
			client?.close();
			render();
		}
		async function update() {
			if (document.hidden || memberChanged) return;
			if (fetching) {
				again = true;
				return;
			}
			fetching = true;
			try {
				if (!opened) {
					client?.close();
					client = connect(m.node, schedule, () => {}, deny);
					await client.open(true);
					opened = true;
				}
				const data = await client.overview();
				if (opened) {
					m.data = data;
					m.status = 'ready';
				}
			} catch (e) {
				if (e.status === 403) deny();
				else if (!memberChanged) m.status = 'error';
			} finally {
				fetching = false;
				render();
				if (again) {
					again = false;
					schedule();
				}
			}
		}
		window.addEventListener('pageshow', schedule);
		window.addEventListener('online', schedule);
		document.addEventListener('visibilitychange', schedule);
		document.addEventListener('loop-read', schedule);
		const interval = setInterval(schedule, 60000);
		document.addEventListener('loop-member-changed', () => {
			memberChanged = true;
			clearInterval(interval);
			clearTimeout(timer);
			deny();
		});
		update();
	}
	render();
}
