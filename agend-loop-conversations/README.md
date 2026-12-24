# Agend Loop Conversations

Requires Agend Apps Core 1.106.0 or later for private gateway requests.

Places a live private committee channel on a WordPress page. The block offers the editor's private channels by name. The reader must independently belong to the selected channel. Posts and replies go through the Agend gateway. The live view uses a short-lived member session and Loop's data permissions.

## Install

Activate Agend Apps Core and connect it to the organisation. Enable member login. The site key needs channel browse, thread browse and manage, and message create scopes. A WordPress-first installation also needs the organisation's approved identity connection and an already linked member.

The organisation needs the Loop and mobile apps switched on in Agend. Each member needs an active or grace-period Agend membership, or a corporate seat. Without these, WordPress sign-in still succeeds, but Loop says the conversation is available only to committee members.

Activate Loop Conversations and enter the matching Supabase project URL and publishable key under **Settings → Loop Conversations**. A deployment can supply both values as `AGEND_LOOP_SUPABASE_URL` and `AGEND_LOOP_PUBLISHABLE_KEY` in wp-config.php. Signed-in pages must bypass shared page caching, as for the site's other member pages.

Every member's Loop requests share the site key's per-minute allowance. An open private conversation makes about three requests a minute while live updates are connected, and about nine while they are not. Set the key's allowance for the number of members you expect online together, including the site's other Agend features.

If a different member signs in on the same browser, pages left open by the previous member clear their messages and drafts and ask for a reload.

Insert **Loop Conversation** in the block editor and select a private channel. For an Elementor or classic page, use a Shortcode widget containing `[agend_loop_conversation channel="CHANNEL-UUID"]`.

## Faster Loop requests

WordPress starts every active plugin each time a member opens a conversation or sends a message. On a site with many plugins, that start-up can take longer than the request itself. **Settings → Loop Conversations → Faster Loop requests** starts only the plugins you keep. It is off by default and applies only to Loop's own REST requests, not to pages.

Keep every plugin that controls security, sign-in or who can see content, because Loop requests skip the checks made by any other plugin. If a plugin you keep relies on another, keep both. Agend Apps Core and Loop Conversations always run, and a plugin you activate later keeps running until you save the form again. After saving, sign in as a member, open a conversation and send a message.

Turning this on adds `agend-loop-fast-requests.php` to the site's must-use plugins folder. If WordPress cannot write there, the settings page shows the file for your host to add. Turning it off, or deactivating Loop Conversations, removes the file. Deleting the file by hand also turns the feature off. It is not available on multisite networks.

## My Committees and thread links

Publish the conversation pages first. On a separate page titled **My Committees**, add a Shortcode block containing `[agend_loop_committees pages="96,104"]`. Replace the example IDs with your published conversation page IDs. Each listed page can contain the Loop Conversation block or the conversation shortcode in its WordPress content. Add **My Committees** to the site navigation as a page link. The directory lists committees the signed-in member can access. The menu shows the combined unread count. When one committee has unread activity, its menu link opens that committee directly.

The count includes other members' posts and replies since the member's shared Loop channel read position. Opening the committee reveals the first unread item. Viewing it advances the shared position. **Go to next unread** opens the next discussion when needed. Loop desktop uses the same position and its own sidebar count covers top-level posts.

In a thread, **Copy thread link** gives the member a WordPress URL. The site returns a signed-out visitor to that thread after login and checks access again.

## Member profiles

Select an author’s name or initials to see their mini profile. The card shows their display name, their Loop account photo when available, and their role in the current committee when visible to the reader. Escape or **Close profile** returns focus to the author. Opening the card keeps the current discussion and its draft in place. **View directory profile** opens the author’s published listing in a public directory for the connected organisation. When that listing enables badge display, the card also shows the author’s public course badges from the organisation.

Installations with a custom Directory app origin can set `AGEND_LOOP_DIRECTORY_URL` in wp-config.php. If WordPress reaches the same Supabase project at a different address from the browser, set `AGEND_LOOP_SUPABASE_INTERNAL_URL` to the server-side project origin. When WordPress needs a different internal origin to check public Directory pages, set `AGEND_LOOP_DIRECTORY_INTERNAL_URL` to that origin. The member-facing link always uses the public Directory origin.

## Private messages

The connected site key needs `loop.dms.browse` and `loop.dms.manage`, and the connected organisation must enable direct messages. A linked member can open **Private messages** above a committee conversation or the committee directory. To place the link elsewhere, add `[agend_loop_messages_link]` to a Shortcode block or widget. The link displays the count of unread private messages for that member. The inbox is available to eligible members without a committee membership at `/?loop_inbox=1` relative to the site's home URL.

Choose **Message** on an eligible discussion author's profile to open the private composer. The first send checks the author's recipient preference and current shared committee access. After a send succeeds, **Open in private inbox** opens the saved conversation. Copy the conversation URL from that page to return to it after sign-in. WordPress and Loop use the same transcript and read position.

The inbox uses content-free change notices to reconcile from the member gateway. It also refreshes periodically and when the browser comes back online or becomes visible. Allow signed-in requests to the inbox and Loop REST endpoints to bypass shared caches.

## Pilot coverage

The screen initially shows up to 50 posts or replies. An older unread item or linked reply opens at its place in the discussion. Members can load earlier or newer items in batches of 50, or jump to the latest. Loading earlier items preserves the reading position. Members can reply and toggle three emoji reactions. Returning to a tab or reconnecting reconciles with the saved conversation. A denied member session clears the conversation.

Run `npm ci` and `npm run build` inside the plugin directory after changing the front-end source. The built JavaScript ships with the plugin.

The browser regression test posts one reply from a second member. Run it against a test site with Chrome installed. First open the channel in Loop as the WordPress reader to clear existing activity. In the plugin directory, run `npm run test:browser` with `DIRECTORY_URL`, `LOOP_URL`, `THREAD_TEXT`, `WP_SESSION` and `LOOP_SESSION`. The session settings are paths to local Playwright storage-state files for different test members. Set `COMMITTEE_NAME` when testing a committee other than Education Committee.

Run `node --test tests/member-profile-data.test.mjs` to check the profile field filters. Run `node tests/member-profile.cjs` with `COMMITTEE_URL`, `WP_SESSION`, `PROFILE_AUTHOR` and `PROFILE_REPLY_AUTHOR` to exercise the card in Chrome. Choose a post with a reply from the second named author. Supply `PROFILE_ROLE` to check the first author's committee role and `DENIED_WP_SESSION` to include a signed-in non-member.

Run `npm run test:dm` in the plugin directory after building the bundle and installing the root npm dependencies. The Chromium fixture exercises the WordPress browser flows with a simulated gateway. Set `WP_TEST_REACT_ROOT` to the path containing the React and ReactDOM dependencies if they are installed outside the repository root.

## Committee tools

The composer supports bold text, bulleted lists, named web links and automatic links for pasted HTTP or HTTPS addresses. Members can select, paste or drop up to five images or PDFs of up to 3 MB each. The same file controls work in private messages. Downloads use the connected member’s current access.

In a committee post or reply, type **@** to choose a member. **Committee notifications** opens the member’s mentions and replies. A notification opens the precise message. Members can mute a thread. The committee directory includes notifications automatically. Use `[agend_loop_attention pages="12,34"]` to show them elsewhere, replacing the example IDs with the WordPress pages that host the conversations.

**Search this committee** finds posts, replies and filenames. A committee owner or channel administrator can choose **Mark as decision** on a reply and optionally add an owner and due date. The saved decision appears above the thread. These tools require the matching Loop gateway and database update.


## Returning to WordPress conversations

### Catch up on a committee

Open **My Committees → Since your last visit** for new decisions, actions assigned to you and replies from threads you follow. Each item opens its message in WordPress. Choose **Follow thread** or **Unfollow thread** from the thread itself. Following controls catch-up. **Mute thread** controls notifications independently.

Your first catch-up shows the previous seven days. A visit uses the same snapshot across your devices for 30 minutes. The next visit starts where the previous window ended.

### Save a message or file

Select **Save** on a committee message or private message. To save an attachment separately, open **Save files** and choose the file. Return to **My Committees → Saved for later** to open the message, download a file or remove it from your list. Saved items are private to you. WordPress checks your access to the source again when you return. If an older saved message has become unavailable, you can still read the rest of the conversation while you have access.

### Correct a message you sent

Use **Edit message** to correct the text, or **Remove message** and confirm to remove it from the conversation. The controls appear on eligible messages you sent. Edited messages are marked in the conversation. A recorded committee decision retains its adopted text if the source reply is removed.

### Report a message or block private contact

Use **Report message** on another member’s message, check the text shown in the dialog and choose a reason. Organisation moderators receive the reported message, its sender and time, your name and any details you enter. For a private message, the rest of the transcript and attachments stay private.

Use **Block member** in a private conversation to stop new messages between you. You can still read existing messages. Choose **Unblock member** to remove your block.

### Recover an unfinished draft

An eligible browser can recover the text of an unfinished post, reply or private message after a reload in the same WordPress login session. The browser stores the draft encrypted. Reattach any files before sending a recovered draft.

### Read updates with a keyboard or screen reader

Use Tab to reach the conversation controls and the message composer. The conversation uses a polite live region for new messages from other members. Opening a conversation or loading older history keeps the live region quiet.

### Browser regressions

After building the bundle, run `node tests/saved-items.cjs` for opening an older saved private message and downloading its PDF, including when the message’s paging cursor becomes unavailable. The test uses a simulated gateway and no site credentials. Run `node tests/accessibility-and-drafts.cjs` for the browser accessibility tree, keyboard entry and encrypted draft recovery. Run `node tests/refused-requests.cjs` for a change of member in the same browser, refused posts and files, and replies to a removed post. These commands use the same `WP_TEST_REACT_ROOT` setting as `test:dm`. Set `CHROME_CHANNEL=chrome` to use a locally installed Google Chrome.
