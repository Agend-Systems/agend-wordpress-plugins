let opening;

// The first session of a page load creates the browser token and the site caches it.
// Later sessions wait for it, so a page with several committees does not create several.
export async function postSession(root, endpoint, signal) {
	if (opening) {
		// A stalled first session must not hold up the others for long.
		await new Promise((resolve) => {
			const timer = setTimeout(resolve, 5000);
			const done = () => { clearTimeout(timer); resolve(); };
			opening.then(done, done);
			signal?.addEventListener('abort', done, { once: true });
		});
		return postWordPress(root, endpoint, undefined, signal);
	}
	const request = postWordPress(root, endpoint, undefined, signal);
	opening = request;
	try {
		return await request;
	} finally {
		if (opening === request) opening = undefined;
	}
}

export async function postWordPress(root, endpoint, body, signal, retryNonce = true) {
	const response = await fetch(endpoint, {
		method: 'POST',
		credentials: 'same-origin',
		cache: 'no-store',
		headers: {
			'Content-Type': 'application/json',
			'X-WP-Nonce': root.dataset.nonce,
			'X-Agend-Loop-User': root.dataset.user ?? '',
		},
		body: JSON.stringify(body ?? {}),
		signal,
	});
	const data = await response.json().catch(() => null);
	if (response.status === 403 && data?.code === 'rest_cookie_invalid_nonce') {
		if (!retryNonce) throw new Error('Your session could not be refreshed. Please try again.');
		const renewed = await fetch(root.dataset.nonceUrl, {
			credentials: 'same-origin',
			cache: 'no-store',
			signal,
		});
		const nonce = (await renewed.text()).trim();
		if (renewed.ok && /^[a-z0-9]{10}$/i.test(nonce)) {
			root.dataset.nonce = nonce;
			return postWordPress(root, endpoint, body, signal, false);
		}
		if (nonce !== '0' && nonce !== '-1')
			throw new Error('Your session could not be refreshed. Please try again.');
	}
	if (response.status === 403 && data?.code === 'loop_member_changed') {
		document.dispatchEvent(new Event('loop-member-changed'));
	}
	if (!response.ok || data === null) {
		throw Object.assign(new Error('Loop could not complete the request. Please try again.'), {
			status: response.status,
		});
	}
	return data;
}
