# Agend Loop Conversations

Requires Agend Apps Core 1.106.0 or later for private gateway requests.

Places a live private committee channel on a WordPress page. The block offers the editor's private channels by name. The reader must independently belong to the selected channel. Posts and replies go through the Agend gateway. The live view uses a short-lived member session and Loop's data permissions.

## Install

Activate Agend Apps Core and connect it to the organisation. Enable member login. The site key needs channel browse, thread browse and manage, and message create scopes. A WordPress-first installation also needs the organisation's approved identity connection and an already linked member.

Activate Loop Conversations and enter the matching Supabase project URL and publishable key under **Settings → Loop Conversations**. A deployment can supply both values as `AGEND_LOOP_SUPABASE_URL` and `AGEND_LOOP_PUBLISHABLE_KEY` in wp-config.php. Signed-in pages must bypass shared page caching, as for the site's other member pages.

Insert **Loop Conversation** in the block editor and select a private channel. For an Elementor or classic page, use a Shortcode widget containing `[agend_loop_conversation channel="CHANNEL-UUID"]`.

## Pilot coverage

The screen shows the latest 50 top-level posts or the latest 50 replies in the selected thread. Members can reply and toggle three emoji reactions. Returning to a tab or reconnecting reconciles with the saved conversation. A denied member session clears the conversation. Text drafts remain in this browser tab while it is open.

Run `npm ci` and `npm run build` inside the plugin directory after changing the front-end source. The built JavaScript ships with the plugin.
