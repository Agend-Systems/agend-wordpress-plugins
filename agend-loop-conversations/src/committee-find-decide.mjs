export function committeeFindDecide(db, channelId) {
	return {
		async search(query, signal) {
			const { data, error } = await db
				.rpc('loop_wp_search_committee', { p_channel_id: channelId, p_query: query })
				.abortSignal(signal);
			if (error) throw new Error('Committee search is unavailable. Please try again.');
			return data;
		},
		async threadDecision(threadId) {
			const { data, error } = await db.rpc('loop_wp_thread_decision', {
				p_channel_id: channelId,
				p_thread_id: threadId,
			});
			if (error) throw new Error('The thread decision could not be loaded.');
			return data;
		},
		async saveDecision(threadId, replyId, ownerId, dueDate, refreshContent) {
			const { error } = await db.rpc('loop_wp_mark_decision', {
				p_channel_id: channelId,
				p_thread_id: threadId,
				p_reply_id: replyId,
				p_owner_id: ownerId,
				p_due_date: dueDate,
				...(refreshContent ? { p_refresh_content: true } : {}),
			});
			if (!error) return;
			if (error.code === '42501')
				throw new Error('Only a committee chair or administrator can record a decision.');
			if (error.code === '22023')
				throw new Error('Check that the reply is available and the owner is still on the committee.');
			throw new Error('The decision could not be saved. Please try again.');
		},
	};
}
