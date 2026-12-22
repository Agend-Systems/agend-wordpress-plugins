export async function correctMessage(db, functionName, target, messageId, change) {
	const { error } = await db.rpc(functionName, {
		...target,
		p_message_id: messageId,
		p_delete: change.remove === true,
		p_content: change.remove ? null : change.content,
		p_expected_content: change.remove ? null : change.expected,
	});
	if (!error) return;
	if (error.code === '42501') throw new Error('This message can no longer be changed.');
	if (error.code === '40001') throw new Error('This message has changed. Cancel and reopen the editor to try again.');
	if (error.code === '22023') throw new Error('Enter a message of up to 10,000 characters.');
	throw new Error('The message could not be changed. Please try again.');
}
