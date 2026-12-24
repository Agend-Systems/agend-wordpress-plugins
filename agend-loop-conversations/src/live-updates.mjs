// Joining a channel succeeds before the server starts sending database changes. A system
// message confirms the start, or a failure, and is sent again after every new subscription.
export function onLiveUpdates(channel, changed) {
	return channel.on('system', {}, ({ extension, status }) => {
		if (extension === 'postgres_changes') changed(status === 'ok');
	});
}
