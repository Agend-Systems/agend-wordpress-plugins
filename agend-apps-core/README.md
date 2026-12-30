# Agend Apps Core

The shared WordPress layer every other Agend plugin builds on: the gateway HTTP
client, member sessions and bearer resolution, response caching, and the
per-endpoint REST wrappers.

## Changelog

### 1.114.0

- Clicks on Apply in the Agend Jobs Catalogue now count towards the job's Apply
  clicks in Agend, beside those made on the board Agend hosts. Links and email
  applications both count, a visitor counts once a job an hour, and nothing
  about the visitor is sent to Agend. The visitor is never held up: if counting
  fails, the application page or email still opens.
- Agend Member Jobs shows "Apply clicks: 12" under the dates of a member's own
  job once it has been live and has at least one. It appears only on jobs
  submitted after this site's first counted click, because clicks before that
  were missed.
- Needs an Agend API with `POST /v1/jobs/{slugOrId}/apply-clicks`. Until then
  nothing is counted or shown.

### 1.113.0

- The Agend Directory Search now shows the "Place search © OpenStreetMap
  contributors" credit that the place search needs, in small text under the
  search bar, on the right of the "Use my location" link or on its own line when
  that link is off. It appears only while the place box is on and goes away if
  the box is hidden. A search with the place box turned off is unchanged. The
  Location filter keeps its own credit.

### 1.112.0

- The Agend Map has a new Show setting. Set to "This listing", the map pins only
  the offices of the listing the page is about, so a listing's own page can show
  a small map of where it is. Placed in a listing detail template it centres on
  a single office, or fits several, and its pin shows the address and the
  directions link without a link back to the listing the visitor is already on.
  A listing with no office that has a map location shows no map at all, so the
  template can place it above the address and fall back cleanly. The default,
  "Matching the catalogue", is unchanged: maps already on a page behave exactly
  as before.

### 1.111.3

- Submitting a Gravity Forms form no longer logs a PHP warning
  ("foreach() argument must be of type array|object, false given") from the
  Agend Workflows integration when a payment-style add-on has no feed matching
  the submission. Gravity Forms hands over false instead of an empty list in
  that case, and the Workflows check now leaves it alone. Forms that do have
  matching feeds behave exactly as before.

### 1.111.2

- The Agend Directory Count, set to follow the catalogue's filtered total, now
  shows the right number when the page opens with filters already applied, for
  example from a search link, a bookmark or a reload. It used to show the whole
  directory's total until the visitor changed a filter, because the catalogue
  announced its first page before the count was listening. Placed in a filter
  template beside the List / Map switch, it gives a result count that sits in an
  ordinary row and needs no layout workaround.

### 1.110.3

- The Events widget's City filter, built in or from a filter template, now lists
  the cities of the events the widget can show, with its timeframe and
  exclusions applied, instead of the organisation's saved venues. A city used
  only by past events no longer appears in an upcoming catalogue, and an event's
  city appears even when its venue is not a saved venue. Spellings that differ
  only in case or spacing are one option. The events list proxy now forwards the
  gateway's `perPage`.

### 1.110.2

- The Events widget shows a checkbox or toggle attendee question's placeholder
  beside the box as a caption; clicking the caption ticks the box. A caption can
  link to a page with `[text](url)`: only `https://` and site-relative `/` links
  are linked and open in a new tab, anything else shows as typed. Clicking a link
  opens it without ticking the box.

### 1.110.1

- Removed the "Most Popular" label from the membership catalogue. It was applied
  to whichever tier sorted second on every site, whatever that site's tiers were.

### 1.110.0

- Added delivery status to connected Gravity Forms entry lists and entry details,
  including receipts, attempt history, safe failure reasons and local times.
- Staff with permission to edit entries can retry failed or retrying deliveries.
  Manual retries cancel the pending automatic retry and reuse the original entry
  identity and saved envelope. Delivered entries have no retry action.

### 1.109.0

- Added a write-only Agend Workflows connection key with server-side verification.
- Added a per-form Workflows switch that publishes supported field definitions
  and provisions one managed Gravity Forms Webhooks feed. Saving republishes;
  switching off marks the form unavailable and removes the managed feed.
- Active entries use signed JSON delivery with receipt and attempt metadata.
  Transient failures retry after 1 minute, 5 minutes, 30 minutes, 2 hours and
  12 hours. Retries preserve the original envelope and use a fresh signature.

### 1.108.0

- Added ordered event category detail templates under Agend Widgets settings.
  The first matching category wins; unmatched events use the default template.
- Added the Agend Field "Eligible-only ticket note" for event detail templates.
  It renders the text after a `[when eligible]` marker line only for members
  eligible for that restricted ticket. Multiple eligible notes follow ticket
  order. Eligibility comes from the member's own event tickets response.
- Event eligibility rules and notes mark the response private and uncacheable.
  Reloading after an eligibility form confirmation reads fresh ticket access.

### 1.107.0

- Added Gravity Forms contact tag feeds with optional conditions. Active feeds
  require sign-in through Gravity Forms' `requireLogin` setting. Tags are added
  synchronously to the signed-in user's linked Agend contact using the site key
  and the `crm.contacts.browse` and `crm.contacts.update` scopes. Existing tags
  are retained. No new email is sent by this integration.
- Event detail templates render after Gravity Forms processes submissions, so
  validation and confirmation stay in place in any Elementor widget. The step
  containing the response opens automatically. Other record pages keep their
  existing rendering order.
- Gravity Forms confirmations refresh the event tickets panel and any open
  registration view through the existing tickets endpoint, without a reload.

### Gravity Forms Workflows setup

Save the connection key from the Workflows Connectors page in **Settings >
Agend Apps > Agend Workflows connection key**. Saving verifies the connection
on the server. **Test connection** verifies the saved key again; neither action
returns the key to the browser. Blank saves preserve the key and the explicit
clear checkbox disconnects it. The key option has autoload switched off.

With Gravity Forms and its Webhooks add-on active, enable **Send entries to
Agend Workflows** in the form settings. Save the form to publish its title and
field descriptors. Settings and editor saves both reach the shared
`gform_after_save_form` action in the inspected Gravity Forms 2.10.5 source.
Layout, CAPTCHA, file and payment fields are excluded from both descriptors and entry answers. Compound fields publish their input IDs.
Only entries with status `active` can be sent; saving a draft or failing form
validation does not initiate a feed. Switching off stops local delivery and
publishes `active:false`. If synchronisation fails, staff see an error and can
save again after fixing the connection. Other Webhooks feeds are preserved.

The managed feed replaces the request body with the version 1 entry envelope
and signs its final JSON string. The Webhooks add-on source was unavailable
locally, so body finality inside that add-on has not been proven against an
installed version. Its documented request-arguments and post-request hooks are
used, plus the feed pre-processing filter to exclude non-active entries. A
real WordPress and Webhooks acceptance test remains necessary.

Delivery uses the `agend_delivery_status`, `agend_delivery_receipt`,
`agend_delivery_attempts` (JSON) and `agend_delivery_next_at` (Unix timestamp)
entry metadata. The original body and connection ID are held in private entry
metadata for replay. Cron calls `Agend_Apps_Workflows::send_entry( $entry_id )`,
which is also used by the staff retry action. A new key for the same
connection re-signs with the new secret; a different connection cannot receive
an earlier connection's saved envelope. A receipt clears pending retries.
HTTP 401, 404, 409 and 422 fail without retry. Network errors and server errors
retry up to five times, as do HTTP 429 rate-limit responses. A 200 without a
valid receipt also retries because it has not acknowledged delivery. WordPress cron needs traffic or an external
runner to execute the scheduled events.

Users with `gravityforms_edit_entries` permission see an **Agend delivery**
column for switched-on forms and an **Agend delivery** box on entry details.
Entries without delivery metadata show **Not sent**. The box shows the last
recorded status, receipt, attempt count and each attempt time and safe reason.
Times use the site's timezone, date format and time format.

**Retry delivery** is available for Failed and Retrying entries in the list and
in the detail box. It submits a nonce-protected admin POST, cancels any pending
automatic retry before sending and shows the recorded outcome in an admin notice.
The original saved entry envelope is replayed with a fresh signature. If Agend
already accepted that identity, its duplicate response supplies the original
receipt without starting another run. Delivered entries cannot be retried here.

### Gravity Forms contact tag setup

In the form's settings, open **Agend Contact Tags** and add a feed. Enter one
contact tag exactly as configured on the ticket audience. Add an optional feed
condition to check the member's answers. Multiple feeds are supported. The tag
is literal saved text; merge tags and submitted contact identifiers are never
used. Forms with an active feed require a signed-in WordPress user. The existing
Gravity Forms sign-in message is kept, or a default message is supplied.

The account must already be linked to an Agend contact through the plugin's
member sign-in or WordPress identity linking. An unlinked user's entry is saved
with the note `no Agend contact is linked`. Failed gateway reads or writes keep
the entry, add a note with a safe failure reason and show a confirmation asking
the member to contact the association. Feeds run during submission and are never
queued. The integration adds no notification or workflow delivery. Existing
Gravity Forms notification settings continue to apply.

Other Agend plugins (Agend Elementor, Agend Content Access, Agend Apps Shop)
depend on this plugin being active. They must depend only on the interfaces
listed below.

## Consumer contract (SPEC-CMS-20260727 US-1.3)

These are the interfaces a dependent plugin may call. Reaching into anything
else in this plugin is a review failure: the rest is internal and changes
without notice.

The stability column means what it says. `Stable` interfaces will not change
shape without a coordinated update to every consumer in this repository.

| Interface | Kind | Stability | When there is no member session |
| :--- | :--- | :--- | :--- |
| `agend_apps_bearer_token` | Filter | Stable | Returns `''`. A consumer must treat an empty string as "anonymous", never as an error. |
| `Agend_Apps_Member_Session::has_session( int $user_id ): bool` | Static method | Stable | Returns `false`. |
| `agend_apps_crm_get_me()` | Function | Stable | Returns a `WP_Error`. Never fabricate an empty member from it. |
| `agend_apps_crm_get_tiers( array $query = array() )` | Function | Stable | Returns the tier catalogue. This endpoint is public and does NOT require a session. |
| `agend_apps_crm_get_entitlement_types( array $query = array() )` | Function | Stable | Returns the entitlement type catalogue (scope `crm.entitlements.browse`). It is authorised by the API key alone and does NOT require a session. Core does not cache it. |
| `Agend_Apps_Cache::build_key( string $endpoint_key, array $params = array() ): string` | Static method | Stable | Not session-dependent. See the identity warning below. |
| `Agend_Apps_Settings::get_cache_ttl( string $endpoint_key ): int` | Static method | Stable | Not session-dependent. |
| `Agend_Apps_Records_Event_Eligibility::current_slug(): string` | Static method | Stable | The current server-rendered event detail slug, or `''` outside an event detail. |
| `Agend_Apps_Records_Event_Eligibility::eligible(): bool` | Static method | Stable | Returns `false`. Checks for at least one restricted ticket with `audience.eligible === true` from the current member's tickets response. |
| `Agend_Apps_Records_Event_Eligibility::mark_uncacheable( int $post_id = 0 ): void` | Static method | Stable | Sets `DONOTCACHEPAGE`, sends `Cache-Control: private, no-store` and fires `agend_content_access_uncacheable_render` for the event's host page when no id is supplied. |

### `agend_apps_bearer_token`

Resolves the Supabase bearer for the CURRENT WordPress user. Two providers hook
it: the member session (priority 9) and the token worker (priority 10). The
first non-empty string wins.

Read it through `agend_apps_get_bearer_token()` rather than calling
`apply_filters()` yourself, so provider precedence stays in one place.

An empty return is the normal anonymous case, not a failure. A consumer that
treats it as an error will break every logged-out pageload.

### `Agend_Apps_Member_Session::has_session()`

Answers whether a usable stored session exists for a user: one that decrypts
and belongs to that user. It does NOT check the token with the gateway, and it
says nothing about entitlements.

Use it to decide whether a member-scoped call is worth attempting. Never use it
as an authorisation check.

### `agend_apps_crm_get_me()` and `agend_apps_crm_get_tiers()`

Both return the decoded gateway payload or a `WP_Error`. Always branch on
`is_wp_error()`.

`agend_apps_crm_get_me()` is member-scoped and needs a bearer.
`agend_apps_crm_get_tiers()` is the public tier catalogue and does not.
It returns every tier, including tiers the organisation hides from its
website, because members can hold one. Pass `isPubliclyListed => 'true'` to
get only listed tiers. The `/agend-apps/v1/crm/tiers` REST route always sends
it, so the website catalogue never shows a hidden tier.

### `agend_apps_crm_get_entitlement_types()`

Returns the account's entitlement type catalogue: every active benefit that has
a `gate_key`, which is what content can be restricted by. Each entry in `data[]`
has `id`, `gate_key`, `name`, `description`, `managed_by_source_id` and `kind`
(`platform-gate`, `entitlement` or `unrecognised`, as the platform registry
resolves it: never infer it from a prefix). Pass `array( 'search' => 'text' )`
to narrow by a case-insensitive substring of the name or the `gate_key`.

It is an administrator-catalogue read that needs the `crm.entitlements.browse`
scope on the site's API key and no member bearer, and it says nothing about who
holds a type. A consumer that fills an editor picker from it should cache the
vocabulary itself, and guard the call with `function_exists()` so it still loads
beside an older Core. Like the other wrappers it returns the decoded gateway
payload or a `WP_Error`.

### Member sign-in mode

The site setting `Agend_Apps_Settings::get_member_auth_mode()` (`credentials`,
the default, or `sso`) decides whether the credential login surface exists at
all: the login bridge, the `user_register` provisioning hook, and the
`/agend-apps/v1/auth/*` REST routes are not loaded in `sso` mode, and the
Elementor member-login and header-auth widgets render nothing on the front end.
`agend_apps_bearer_token`, `Agend_Apps_Member_Session::has_session()`, and the
`agend_apps_auth_*()` gateway wrappers remain available in both modes, so a
consumer plugin never needs to branch on the mode itself.

Which SAML IdP plugin, if any, takes part in the Agend connection is decided by
`Agend_Apps_Settings::detected_idp_plugin()`. It auto-detects by default, but
the `agend_apps_idp_plugin` setting (Identity and SSO settings page) lets an
admin pin it to `saml`, `miniorange`, or `none` -- for a site running a SAML
IdP plugin for an unrelated purpose that must stay out of this connection.

### Linking members in `wordpress` sign-in mode

In `wordpress` mode a signed-in member is linked to their Agend identity by an
IdP-initiated SAML round trip through the site's own identity provider plugin
(`includes/wp-idp-saml-link.php`). Three triggers run that same round trip,
all gated by one eligibility check (`agend_apps_saml_link_eligibility()`), the
member's recorded link state and its throttle, and all inert unless the
**Background link** toggle on Settings > Identity and SSO is on (it is off by
default):

- **Background.** A hidden iframe, started from `wp_footer` after the page has
  loaded. Invisible, but late: a page that reads a member's restricted data on
  the server (the directory's listing detail and first page of cards) has
  already been built without their bearer, and shows the logged-out
  placeholders until the next load.
- **Link members as they sign in** (default on). `login_redirect`,
  `woocommerce_login_redirect` and `woocommerce_registration_redirect` are
  rewritten to a same-origin start step
  (`/?agend_apps_saml_link_start=1&redirect_to=...`). The start step runs on the
  next, authenticated request and only then issues the IdP URL, because the
  IdP nonce is bound to the session and the new auth cookie is not in
  `$_COOKIE` while the sign-in request is still running. The member comes back
  linked, to the page they were heading for. wp-admin, the cart, the checkout
  and WooCommerce account form pages are never detoured. Other sign-in code
  that ends in a redirect can call `agend_apps_saml_link_signin_redirect()` with
  its destination and the member's id.
- **Link members before directory pages load** (default on). A signed-in,
  unlinked member's request for the dedicated directory page or a listing
  detail is redirected through the round trip on `wp` priority 3, before the
  priority 4 sign-in gate and the priority 5 server-rendered detail swap fetch
  anything, and returned to the same URL. A site that shares directory reads
  skips this, because those pages fetch nothing with the member's token. Filter
  `agend_apps_saml_link_prerender_required` (`$required`, `$context`) to add
  other member content pages.

A member who has just come back from a top-level round trip, linked or not, is
shown the page rather than sent round again: the loop guard is the link state's
`toplevel_at` marker, its `completed` flag and the existing throttle. The
diagnostics panel on the same settings page shows when a sign-in or pre-render
round trip was issued, and why one was skipped.

#### Setting the NameID by hand

"Connect this site" maps the Agend service provider's NameID for you. Without
it, set the mapping in agend-saml-idp. With no **Member ID Meta Key**
configured, members are identified by a GUID this plugin mints into the
`_agend_apps_external_id` user meta, and the IdP must assert that value as the
NameID:

1. Give every existing user a GUID. Users only get one when they register, so
   users created before the site switched to `wordpress` mode have none:

   ```sh
   wp agend-apps backfill-external-ids --dry-run
   wp agend-apps backfill-external-ids
   ```

   The command never changes an existing value, so it is safe to run again; run
   it again if users were deleted while it ran, since that can make it miss a
   user. It prints counts only, never anything about a user, and refuses
   outside `wordpress` mode or when a Member ID Meta Key is configured. It
   warns about users identified by another id (the `imk_membership_number`
   user meta, or the `agend_apps_current_user_external_id` filter): they get
   no GUID, so the IdP would assert an empty NameID for them. It fails on a
   user whose `_agend_apps_external_id` is stored empty, which it never
   overwrites: delete that value and run it again. On multisite it covers one
   site's users; run it for each site with `--url`.
2. In agend-saml-idp, on the Agend service provider, set **NameID Format** to
   unspecified, as "Connect this site" does. A service provider created by
   hand defaults to the email format, and the persistent and transient formats
   ignore the NameID Attribute.
3. In agend-saml-idp, open Attribute Mapping, choose the Agend service provider
   and set **NameID Attribute** to **Agend external id (GUID)**. This plugin
   adds that option only in `wordpress` mode with no Member ID Meta Key
   configured.

The Identity and SSO settings page names the key the IdP must assert. The
Attribute Mapping screen shows the saved NameID only after you choose the
service provider, and only when the saved key is one of its options. If the
dropdown then shows anything else, or nothing, saving that form changes the
NameID.

#### Linking to the member portal

The member portal replaces the WordPress account area. A member reaches it
signed in through an IdP-initiated SAML sign-in; the portal's own sign-in page
does not work for them, because their Agend login has no password. A plain
menu link does this, with no code:

1. In agend-saml-idp, on the Agend service provider, turn on unsolicited SSO
   and leave its **Default Relay State** empty. "Connect this site" creates the
   service provider with unsolicited SSO off.
2. Link "My account" to
   `/?saml=idp-sso&idp_initiated=1&sp=<Agend SP entity id>`, with the entity
   id URL-encoded. `idp_initiated=1` is required: without it agend-saml-idp's `idp-sso` route
   stops with "This endpoint is for IdP initiated SSO only". Leave out
   `RelayState`: with none, the Agend ACS sends the member to the portal home.
   agend-saml-idp throttles the link per member, and sends a signed-out visitor
   to the WordPress login first.
3. If you want a RelayState, it must be an absolute URL on an Agend app origin
   or the organisation's active custom portal domain, and also be on the
   service provider's unsolicited RelayState allowlist. The Agend ACS silently
   replaces any other value with the portal home. A relative path resolves to
   the API host, so never use one.
4. Do not redirect the WooCommerce My Account page (`/my-account/`) to this
   link at the web server while the site still uses the Agend theme's header
   login form: that form posts to the My Account page, and a server redirect
   drops the sign-in.

### Caching and identity

`Agend_Apps_Cache::build_key()` and `Agend_Apps_Settings::get_cache_ttl()` are
the sanctioned way to cache a gateway response.

**A cache key for an identity-enriched response must include the viewer.** The
cache is otherwise shared across every visitor, and a response computed for one
member will be served to the next. This is not hypothetical: it was a live
cross-member leak on `/events`, `/lms/courses` and `/cart`, fixed centrally in
`Agend_Apps_API::get_cached()`. If you are caching anything whose content
varies by who is asking, confirm the identity bypass covers your endpoint
before relying on it.

**A bearer read is never stored.** A read that carries a signed-in member's
token is resolved against that member's entitlements on every PHP request.
`get_cached()` never writes it to a transient, an option, user meta or the
object cache, and never reads it from one. Within a single PHP request it is
held in memory under a digest of the token that fetched it, so one page
render does not ask the gateway the same question twice; a cart read is not
held even that long. Add any new member-token read through `get_cached()` and
never write your own cache entry for it. The member responses earlier
versions stored (`_transient_agend_apps_<key>_b<16 hex>`) are deleted once, on
the first request after the update; under a persistent object cache they are
not in the options table and lapse with their lifetime instead.

**A response that is the same for every viewer is read anonymously.** Passing
`'anonymous' => true` in `get_cached()`'s `$args` resolves and sends no member
token and reads and writes the shared anonymous entry, for signed-in visitors
too. Directory categories and the site config always use it, and so do facet
requests that name at least one facet and no `custom.<key>` facet; a custom
facet, or no facet named, depends on the member's grants. Use it for nothing
that varies by viewer.

**A site can share every directory read.** The account can set a directory
field to show to members only, so by default a signed-in member's search,
facets, map pins, listings list and listing detail carry their token and are
never stored. A site whose directory shows members nothing extra ticks
"Members see the same directory" under Settings > Agend Widgets > Directory
(option `agend_apps_directory_shared_reads`, filter
`agend_apps_directory_reads_shared`). Those reads are then anonymous for
everyone and served from the shared entries, custom facets included, so a
member's filter change costs the same as a visitor's. If a field is later made
members-only, members see it hidden too; the public never sees more. The
pre-render SAML link (see "Linking members in `wordpress` sign-in mode") stops holding directory
pages, because they no longer fetch anything with the member's token. Listing
reviews, a member's own listing (`/me`) and every write still send the token.

**`get_cached()` stores only a successful response.** Every error, a 404
included, is returned and forgotten, so the next call asks the gateway again.
The site config is the one read that also remembers an answer that is not a
success: the gateway's not-found reply when the account has no published
config (see "How long site config is cached").

**Directory filters work at first paint.** A directory catalogue reads the
shared facets and categories entries its filter template needs from
transients, read-only, and inlines them into its config with the time they
were fetched, so `filters.js` builds those controls without a REST request. A
cold entry is left out and fetched by the browser as before, so the render
never calls the gateway for them. An entry a page cache serves after its
lifetime is used for first paint and refreshed once.

**A page render sends independent gateway reads together.**
`Agend_Apps_API::get_cached_many()` takes several reads in `get_cached()`'s
terms and serves each exactly as `get_cached()` would alone (the same stored
and held copies, the same rate-limit and scope refusals, the same retry after
a rejected member token), but sends the ones not already held at once through
`Agend_Apps_Http_Batch`, so the page waits for the slowest rather than the
sum. The member token is resolved once per batch, and each exchange is its own
row in the API log. A signed-in visitor's custom-field facets depend on their
grants and are never shared, so the directory catalogue fetches them beside
its first-page search and inlines them; the page arrives no later than before.

`Agend_Apps_Http_Batch` repeats what `WP_Http::request()` does for each
request around the Requests library WordPress bundles, firing the same filters
and actions with the same arguments, including `http_api_curl`, which core
fires only for a single request. `agend_apps_api_parallel` returning false
sends the same requests one after another through `wp_remote_request()`, and
so does a site without the library. Any new page-render read that does not
depend on another one goes through `get_cached_many()`.

### How long site config is cached

`agend_apps_sites_get_config()`, and the `GET /agend-apps/v1/sites/config`
route over it, cache the gateway's published brand, theme and enabled-apps
config under the `sites_config` key. The catalogue widgets fetch it on every
page load to inherit site fonts, and it rarely changes.

Before 1.37.4 the key was missing from the `Agend_Apps_Cache` map, so
`Agend_Apps_Settings::get_cache_ttl()` fell back to 60 seconds and the config
was refetched about once a minute. Since 1.37.4 it has its own entry with a
one hour default, shown as "Site Config" on the Cache tab and adjustable there
like every other entry. A site that never saved a TTL for it picks up the
default on upgrade, with no activation step.

- **One entry for every visitor.** The config belongs to the API key's account
  and does not vary by viewer, so it is read anonymously (see "Caching and
  identity"): no member token is resolved or sent, and signed-in and anonymous
  visitors share one stored entry. Earlier versions sent the member token, so a
  signed-in visitor's read was never stored and asked the gateway on every page
  view. A site that needs the token sent returns `'anonymous' => false` from
  the `agend_apps_sites_get_config_args` filter; the read is then held for one
  PHP request only, like any other member read, and a missing config is not
  remembered. A filter that returns args of its own without `anonymous` keeps
  the anonymous read.
- **No published config is remembered too.** When the account has no published
  site config, the gateway answers 404 `NOT_FOUND` with a message naming the
  site config. That answer is stored in the same `sites_config` entry, for the
  same lifetime, so a site that does not use one asks once an hour instead of
  on every page view, and each call in between returns the same `WP_Error`.
  Serving it does not extend its lifetime. Nothing else is remembered: a
  transport error, a 5xx, a 401 or 403, a 404 with any other code or message
  (the gateway also answers `NOT_FOUND` for an endpoint it does not have), and
  a local scope, app or rate-limit refusal are all asked again on the next
  call, because each can clear and must not hide a config that exists. A
  found config always replaces a remembered 404, and a 404 never replaces a
  stored config.
- **A key without the sites app is not asked at all.** A catalogue or the
  account link that inherits fonts or Agend colours has the browser read the
  site config on every page load. When the stored key scopes say the key may
  not (no `sites` app, or no `sites.config.browse`), the surface's `theme`
  config carries `siteConfig: false` (`agend_apps_records_site_theme()`, using
  `Agend_Apps_API::key_refuses()`), and the script skips the read instead of
  sending a request the site would refuse with a 403. The decision reads the
  stored scopes only: unknown scopes, or the
  `agend_apps_api_block_unauthorised` filter returning false, leave the config
  unchanged. A key granted the app is noticed at the next scope refresh, and a
  cached page keeps the old config until it is regenerated.
- **No automatic flush.** Nothing clears `sites_config` when the config is
  published or changed in the Agend dashboard, or when the site's API key,
  environment or custom URL changes, because the cache key carries none of
  them. Until the hour is up the old answer, found or not, is served. To see a
  change straight away, clear the "Site Config" row on the Cache tab, or use
  "Clear All Caches"; either removes a remembered "no published config" too.
  Both delete from the options table, so on a site with a persistent object
  cache (Redis, Memcached), where transients are not stored there, neither
  reaches the entry. It lapses with its lifetime, or when the object cache is
  flushed. This applies to every row on the Cache tab.

### How long member standing is cached

`agend_apps_crm_get_my_entitlements()` itself is never cached: standing changes
the moment a membership lapses or a seat is revoked. The `crm_me_entitlements`
key is for a consumer that caches the answer per member. Agend Content Access
does, and sizes that cache with
`Agend_Apps_Settings::get_cache_ttl( 'crm_me_entitlements' )`.

Before this key was registered, that call fell back to 60 seconds and the
setting could not be changed. It is now shown as "Member Standing" on the Cache
tab with a 300 second default, adjustable there like every other entry. A site
that never saved a TTL for it picks up the default on upgrade, with no
activation step.

- **Cleared by webhooks.** Agend webhooks clear a member's cached standing, so a
  change normally applies at once.
- **A missed webhook waits out the TTL.** A lapse that arrives without a webhook
  applies within this time, so lower the TTL if that delay matters more than the
  extra gateway calls.

### One member token mint at a time

The token worker mints a member's bearer with `POST /v1/sso/tokens` when the
token cached in the `_agend_apps_sso_token` user meta is within 60 seconds of
its 300 second expiry. A mint takes between about 0.4 and 3 seconds, and the
gateway allows 30 a minute per site key. Two tabs, or a page and its REST
fragment calls, used to mint once each. A 429 then negative-caches the member
for 60 seconds and they render as logged out.

Since 1.37.3 concurrent requests for one WordPress user share one mint:

- **The lock.** A `wp_options` row named `agend_apps_sso_mint_lock_<user id>`,
  autoload off, written with `INSERT IGNORE` straight against the table. Core's
  `add_option()` is `INSERT ... ON DUPLICATE KEY UPDATE` and can report success
  to two racing requests, so it is not used. The value is `timestamp:owner`, so a
  request deletes only its own row. It holds no token and nothing about the
  member.
- **The winner** mints exactly as before, writes the user meta, and releases the
  lock in every path: success, `WP_Error`, malformed response.
- **A loser** waits up to about 3 seconds (30 re-reads, 100 ms apart), re-reading
  the user meta from the store each time, and uses the winner's token only when
  it was minted for the same `external_id`. When the wait runs out it mints for
  itself, so a lost lock never renders a member anonymous.
- **A stale lock** (older than 20 seconds, which outlasts the 15 second API timeout; left by a request that died mid-mint)
  is replaced with a compare-and-swap, so two requests cannot both break it.
- **The negative cache** still wins: a loser that finds it set returns `''`.

The lock is per WordPress user. It never moves a token between users or between
`external_id` values: every read checks the cached token's `external_id` against
the member's current one. The token stays in user meta, never in the lock, a
transient or the browser (see `agend_apps_sso_mint_token()`).

`agend_apps_token_worker_sleeper` replaces the sleep between re-reads, as
`agend_entitlement_mirror_sleeper` does for the entitlement mirror. It exists so
tests never block on a real sleep.

**A revoked token is re-minted.** Since 1.40.1 a token the gateway rejects with
a 401 is discarded and re-minted once for that request, instead of the member
getting the public view until the cached token's own expiry (a sign-out
anywhere revokes the session server side). The API client announces the
rejection on `agend_apps_bearer_rejected`, which the worker uses to clear the
cache; a 403, or a token that is not the worker's, leaves it alone. A freshly
minted token that is rejected too is negative-cached for 60 seconds, so a
gateway that refuses every token costs one mint a minute per member.

### The next token is minted after the page is sent

A request that finds the member's token with more than 60 and at most 120
seconds left uses it for every gateway call it makes, then mints the next one
at `shutdown` (priority 9000), after `fastcgi_finish_request()` or
`litespeed_finish_request()` has sent the response. A member who keeps
browsing therefore never waits for a mint; one who returns after the token
has expired still mints inline, once, through the lock. The token's 300 second
lifetime and the 60 second inline threshold are unchanged.

- At most one refresh-ahead mint is scheduled per request, and none for a
  visitor who is not signed in, under WP-CLI, during WP-cron, after the gateway
  has rejected a token in that request, or on a host with neither finish
  function, where it would make the visitor wait.
- It tries the mint lock once and never waits for it. It re-reads the stored
  token from the store first, and mints nothing when that token has changed,
  belongs to another external id, has more than 120 seconds left, or is gone.
- The new token is written with a compare-and-set against the token it started
  from, so a sign-out during the mint leaves no token stored.
- A failed refresh-ahead mint never makes the member anonymous: it leaves the
  current token and the negative cache alone, and sets
  `agend_apps_sso_refresh_ahead_backoff_<user id>` for 60 seconds, during which
  no refresh-ahead mint is scheduled for that member.

The worker's invariants: every mint, inline or refresh-ahead, goes through the
mint lock; a refresh-ahead mint never writes the negative cache; and a token is
stored only in user meta.

`agend_apps_token_refresh_ahead_enabled` returning false switches refresh-ahead
off. `agend_apps_token_worker_finisher` and `agend_apps_token_worker_clock`
replace the finish function and the clock, so tests can observe the order and
pin the expiry boundaries.

### Member sessions: storage, refresh and sign-out

A member who signs in with their Agend email and password (`credentials` mode)
gets a Supabase session, which the plugin keeps in the
`_agend_apps_member_session` user meta. Its refresh token can be redeemed at
Supabase Auth directly, without the gateway or the site's API key, and it never
expires on its own. Since 1.38.2 the plugin treats it as a credential:

- **Encrypted at rest.** The session is encrypted with the same libsodium scheme
  and `wp_salt( 'auth' )` key as the site API key (`Agend_Apps_Secret_Store::encrypt()`),
  so a database copy alone (a backup, an export, a staging clone, a Redis dump)
  holds no usable session. The encrypted value names its WordPress user, so a
  value copied onto another user's row is refused. A session stored in plain
  text by an earlier version is encrypted the first time it is read. A value
  that no longer decrypts, for example after the salts change, counts as no
  session and is deleted.
- **One refresh at a time.** Concurrent requests for one member share a single
  `POST /v1/auth/refresh`, through a `wp_options` lock row named
  `agend_apps_member_refresh_lock_<user id>`. It works like the token mint lock
  above. The rotated session is written only over the value the request read,
  so a sign-out or a newer refresh that lands meanwhile is never overwritten.
- **Deleted only when the token is dead.** The stored session is deleted only
  when the gateway answers 401 `UNAUTHORIZED` or `MFA_REQUIRED`. A timeout, a
  transport error, a 5xx, a 429, or an API key or scope refusal leaves it in
  place, and the request goes out unattended. The gateway reports an Auth
  outage as a 500 from agend-dashboard PR #4651 onwards. Before that, an outage
  also arrived as a 401.
- **Never refreshed for someone else.** `is_live()` and `has_session()` are
  read-only, so an admin viewing a member's profile never rotates that member's
  session. The refresh call is always sent unattended, so no other user's bearer
  rides it.
- **Ended, not just forgotten.** `Agend_Apps_Member_Session::end_session()`
  revokes the session at the gateway with the member's own access token
  (`POST /v1/auth/logout`, which ends every session the member holds), then
  deletes it locally whatever the gateway answers. It runs on:
  - `wp_logout`;
  - user deletion (`delete_user`, `wpmu_delete_user`);
  - a password reset or change (`after_password_reset`, `wp_set_password`, and
    a `profile_update` that changes the password);
  - the widget's REST sign-out.

  Clearing the site's API key, or switching the member sign-in mode away from
  `credentials`, ends every stored session (`end_all()`). Revocation is
  time-boxed to 20 seconds; the rest are deleted locally only.
  Revocation needs agend-dashboard PR #4651 deployed, because before it the
  gateway's logout revoked nothing.
- **Removed with the plugin.** Uninstall and `wp agend-apps scrub-secrets`
  delete `_agend_apps_member_session` and `_agend_apps_sso_token` for every
  user. Neither can revoke: on uninstall the plugin is not loaded and the key is
  gone, and on a clone the stored sessions are the live site's own, so revoking
  them would sign those members out of the live site.

The public filters `agend_apps_auth_login_response`,
`agend_apps_auth_register_response`, `agend_apps_auth_refresh_args` and
`agend_apps_auth_refresh_response` no longer receive session tokens. Since
1.38.2:

- the response filters get a copy without `access_token` and `refresh_token`,
  and cannot change the session;
- `agend_apps_auth_refresh_args` gets args without the request body;
- the second argument of both refresh filters is always `''`.

`agend_apps_auth_logout()` accepts the member's access token explicitly. It is
added after `agend_apps_auth_logout_args` runs.

`agend_apps_member_session_sleeper` replaces the sleep between re-reads, as
`agend_apps_token_worker_sleeper` does for the token worker.

## What is NOT an authority

The membership snapshot usermeta written by `member-membership-sync.php`
(`_agend_apps_membership_*_display`) is a PRESENTATION signal only. It is a
cache, it fails open, and it keys on mutable tier slugs.

Never read it to decide access to protected content. Content gating goes
through Agend Content Access, whose typed policies resolve tier UUIDs
server-side and fail closed. See the file-level docblock in
`includes/member-membership-sync.php` for the full reasoning.

## Upbeat entitlement mirror

The Upbeat entitlement mirror (SPEC-AMS-20260804-upbeat-entitlement-mirror)
moved out to its own plugin, `agend-entitlement-mirror`, on 2026-08-04
(operator decision: this plugin carries connection details and generic
gateway API bindings only; Upbeat/kiosk-coupled logic lives in its own
plugin so non-Pro installs never carry it). See that plugin's README for
settings, triggers, and the WP-CLI sweep command.

This plugin still owns the thin gateway binding the mirror calls,
`agend_apps_crm_sync_entitlement_catalogue()` in `includes/api/crm.php` —
consistent with every other endpoint wrapper in that file, it carries no
Upbeat-specific knowledge.

## Shared front-end assets

The CSS/JS behind every Agend surface lives in `assets/` here, not in the
Elementor plugin: none of it is Elementor-specific, it only talks to the
rendered DOM and the REST fragments API. This plugin registers every
`agend-apps-records-*` handle on `init` at priority 5
(`includes/records/assets.php`), not on `wp_enqueue_scripts`, because a block's
`viewScript` and `style` name these handles and the block editor resolves them
outside the front-end enqueue hook. Sibling plugins enqueue these by handle
only; they do not register them again.

**Handle rename in 1.15.0.** The templated surfaces' asset (Agend Field,
Pills, Image, Link, Panel) moved out of the Elementor plugin and is now
`agend-apps-records-record-fields`, hosted here. It was
`agend-elementor-record-fields`, registered in `agend-elementor.php`. It had to
move: those surfaces render from core now, and a site running the block editor
alone has no Elementor plugin to register the handle, so a record block would
have rendered unstyled. The old handle no longer exists, so a site that
dequeued or depended on it by name needs updating.

## Deprecated names (removed in the release after 1.8.0)

The page-builder-agnostic record layer under `includes/records/` shipped
under the Elementor plugin's `agend_elementor_*` / `Agend_Elementor_*` prefix
before it moved here. `includes/records/deprecated.php` keeps every name
below resolving, with a deprecation notice, for one release.

| Old name | New name |
| :--- | :--- |
| `agend_elementor_courses_list_args()` | `agend_apps_records_courses_list_args()` |
| `agend_elementor_detail_template_labels()` | `agend_apps_records_detail_template_labels()` |
| `agend_elementor_events_list_args()` | `agend_apps_records_events_list_args()` |
| `agend_elementor_fetch_list()` | `agend_apps_records_fetch_list()` |
| `agend_elementor_field_applies()` | `agend_apps_records_field_applies()` |
| `agend_elementor_field_kind()` | `agend_apps_records_field_kind()` |
| `agend_elementor_field_options()` | `agend_apps_records_field_options()` |
| `agend_elementor_field_terms()` | `agend_apps_records_field_terms()` |
| `agend_elementor_field_value()` | `agend_apps_records_field_value()` |
| `agend_elementor_filter_config()` | `agend_apps_records_filter_config()` |
| `agend_elementor_filter_options()` | `agend_apps_records_filter_options()` |
| `agend_elementor_filter_registry()` | `agend_apps_records_filter_registry()` |
| `agend_elementor_format_field()` | `agend_apps_records_format_field()` |
| `agend_elementor_listings_list_args()` | `agend_apps_records_listings_list_args()` |
| `agend_elementor_pill_field_options()` | `agend_apps_records_pill_field_options()` |
| `agend_elementor_preview_record()` | `agend_apps_records_preview_record()` |
| `agend_elementor_render_cards()` | `agend_apps_records_render_cards()` |
| `agend_elementor_render_field()` | `agend_apps_records_render_field()` |
| `agend_elementor_shop_cart_enabled()` | `agend_apps_records_shop_cart_enabled()` |
| `agend_elementor_shop_cart_page_url()` | `agend_apps_records_shop_cart_page_url()` |
| `agend_elementor_show_achievements_enabled()` | `agend_apps_records_show_achievements_enabled()` |
| `agend_elementor_ssr_colour_style()` | `agend_apps_records_ssr_colour_style()` |
| `agend_elementor_ssr_detail_enabled()` | `agend_apps_records_ssr_detail_enabled()` |
| `agend_elementor_unwrap_list()` | `agend_apps_records_unwrap_list()` |
| `agend_elementor_asset_url()` | `agend_apps_records_asset_url()` |
| `agend_elementor_asset_version()` | `agend_apps_records_asset_version()` |
| `agend_elementor_register_dompurify()` | `agend_apps_records_register_dompurify()` |
| `Agend_Elementor_Pages` | `Agend_Apps_Records_Pages` |
| `Agend_Elementor_Fragments_Controller` | `Agend_Apps_Records_Fragments_Controller` |
| `Agend_Elementor_Record_Context` | `Agend_Apps_Records_Record_Context` |
| `Agend_Elementor_Filter_Context` | `Agend_Apps_Records_Filter_Context` |
| `agend_elementor_cart_mode` (filter) | `agend_apps_records_cart_mode` |
| `agend_elementor_dedicated_page_id` (filter) | `agend_apps_records_dedicated_page_id` |
| `agend_elementor_detail_url` (filter) | `agend_apps_records_detail_url` |
| `agend_elementor_filter_registry` (filter) | `agend_apps_records_filter_registry` |
| `agend_elementor_show_achievements_enabled` (filter) | `agend_apps_records_show_achievements_enabled` |
| `agend_elementor_ssr_detail_enabled` (filter) | `agend_apps_records_ssr_detail_enabled` |
| `agend-elementor-*` enqueue handles (see above) | `agend-apps-records-*` |
| `agend-elementor/v1` REST namespace | `agend-apps/v1` |

The ten `AGEND_ELEMENTOR_*` option/kind/limit constants keep resolving too
(defined to their `AGEND_APPS_RECORDS_*` value), and the class aliases above
resolve via `class_alias()`. The stored option names themselves
(`agend_elementor_events_page_id` and friends) are unchanged and are not
deprecated: they are live site data, not a code-facing name.

## Content-settings schema (page-builder-agnostic)

A record surface (events catalogue, courses catalogue, and so on) declares its
Content-tab settings ONCE, as plain PHP data, in
`includes/records/schema/<surface>.php`. Every presentation adapter renders its
own controls from that same declaration instead of hand-declaring the same
settings a second time. Elementor's adapter is
`Agend_Elementor_Schema_Controls` in the Agend Elementor plugin; the future
block editor surface gets its own.

All 14 Elementor widgets now read their Content-tab settings from a core
schema: `events-catalogue`, `courses-catalogue`, `directory-catalogue`,
`memberships-catalogue`, `export-reports`, `filter`, `header-auth`,
`member-login`, `account-link`, `record-block`, `record-field`,
`record-image`, `record-link`, `record-pills`. Each schema is guarded by a
fidelity test (`agend-elementor/tests/*ControlsTest.php`) against a fixture
recorded from the pre-conversion widget, so a schema or adapter change that
drifts from the original controls fails the test rather than silently
changing what a saved page renders.

Fetch a surface's schema with `agend_apps_records_surface_schema( string
$surface ): array` (e.g. `'events-catalogue'`). It runs the result through the
`agend_apps_records_surface_schema` filter, so a site can add or amend a field
once and have it appear in every adapter's editor.

### Vocabulary

Schema = `array( 'sections' => Section[] )`. Section = `array( 'id', 'label',
'condition'?, 'tab'?, 'fields' => Field[] )`. `tab` accepts only `'style'`; a
section without it, or with any other value, is a content section, rendered on
Elementor's Content tab and in the block inspector's default slot. A `'style'`
section renders on Elementor's Style tab and under the block inspector's
`InspectorControls group="styles"` slot. Every field carries `name` (the
setting key, PERSISTED in saved pages — never change one), `label`, `type`,
`default`, plus optionally `description`, `condition`, `label_block`.

| Type | Extra keys | Default shape |
| :--- | :--- | :--- |
| `toggle` | — | boolean |
| `colour` | — | string, a CSS colour (Elementor's COLOR control, the block inspector's `ColorPalette`) |
| `text` / `textarea` | — | string |
| `number` | `min`, `max`, `step` | numeric |
| `select` | `options` (array, or a callable string resolved at render time) or `groups` | string |
| `multiselect` | `options` (same shape as `select`) | array, optional — omit for no default |
| `template` | `placeholder` (the "no template" entry's label) | string, `''` |
| `note` | `content` | none (no persisted value) |
| `heading` | `separator` (`'before'`/`'after'`/`'none'`), optional | none (no persisted value) |
| `adapter` | none read by the vocabulary; `label`/`description` are documentation only | n/a — the widget declares its own control |

`condition` is Elementor's own shape (`array( 'other_field' => $value )`, or
`array( 'other_field!' => $value )` for not-equal) kept as-is, since it is
simple and every adapter can evaluate it directly.

**`name` is a contract, not a label.** It is the key a saved page stores the
setting under. Renaming one orphans every page that already set it; add a new
field and migrate instead.

**`adapter`** is the escape hatch for a control the shared vocabulary cannot
describe: a repeater, a media picker, a URL field, or a control that needs a
builder-specific key such as `selectors`. (A colour is its own `colour` type,
not an `adapter` field, since US-1.1.) The schema records only the
field's `name` (so the section keeps its order); the widget itself supplies a
`public function register_adapter_control( string $name ): void` with a
`switch` on the name that runs its original `add_control()` /
`add_responsive_control()` call verbatim, including any surrounding
conditional logic (the Export Report widget's "no reports configured" notice
registers only when the account has none, which is a runtime check, not a
field-value `condition`). `Agend_Elementor_Schema_Controls::register()` calls
it when a field's type is `adapter`, guarded with `method_exists` so a widget
without one is skipped rather than fatal.

The templated surfaces (Agend Field, Agend Image, Agend Link, Agend Panel,
Agend Pills) have no record-type setting to declare. Each one's own field or
panel key names the type by itself, and a key that does not apply to the
surrounding template is caught where it is read, by
`agend_apps_records_field_applies()` and by the panel's own type check, both of
which can say WHICH field is wrong rather than only that something is.

**Linked contact fields.** A field the registry marks `linkable` (a listing's
phone, website and social profile URLs) offers Agend Field's "Link the value"
setting: a website links to its address, a phone number becomes a `tel:` link,
and optional link text replaces the displayed value. It is off by default and
never links inside a card that is already one big link. Since 1.38.0 the phone
field has its own `phone` kind, so its wrapper class is `agend-field--phone`
where it was `agend-field--text`; custom CSS that styled the phone through
`.agend-field--text` should target `.agend-field--phone` or
`.agend-field--listing-phone`.

When a Content-tab control genuinely has no schema equivalent, it becomes an
`adapter` field rather than forcing a bad fit into the vocabulary; the
vocabulary itself is extended (as `heading` was) only when the control is in
fact generic across page builders and not an Elementor-specific concept.

**An option list that costs a gateway call is resolved only in the editor.**
Elementor registers a widget's controls on every front-end render of it too,
and an `options` or `groups` callable takes no arguments, so each such callable
asks `agend_apps_records_is_editor_request()` and, outside an editor, returns
what a gated or empty list returns: no gateway call and no transient. The check
is true in Elementor's edit mode and preview frame, in the `elementor_ajax`
request that loads every widget's controls into the panel, and on the block
editor's schema route; the last two also need `edit_posts`. Nothing on a
visitor's render reads these lists: a stored choice renders without consulting
the list it was picked from.

The lists it covers:

- Agend Field: `agend_apps_records_custom_field_key_options()`, which reads the
  editor preview listing's custom fields, two gateway calls on a miss of that
  record's 10 minute cache, made with whichever member's bearer is present.
- Catalogue exclusions: `agend_apps_records_directory_catalogue_category_options()`,
  `agend_apps_records_event_category_options()`,
  `agend_apps_records_event_city_options()` and
  `agend_apps_records_courses_catalogue_category_options()`.
- Export Report: `agend_apps_records_export_reports_report_options()` and
  `agend_apps_records_export_reports_declared_parameters()`, which the parameter
  picker and the declared-parameters notice build on.

`agend_apps_records_export_reports_authoring_listing()` is deliberately not
editor-only: a signed-out visitor's render reads each report's audience from it
to decide who is offered a sign-in link. A new gateway-backed list gets the same
check; a list that is only a registry (`agend_apps_records_export_reports_catalogue_source_options()`)
makes no call and needs none.

## Catalogue renderers (page-builder-agnostic)

The events, courses, directory and memberships catalogues are rendered by core,
not by the editor that placed them: `agend_apps_records_render_<surface>_catalogue( array $settings ): string`
in `includes/records/render/` takes the surface's settings (the keys declared
by its schema, with Elementor-shaped values: toggles are `'yes'` or `''`) and
returns the markup plus the `data-agend-*-config` JSON the front-end script
reads. An adapter echoes the result; the Elementor widgets do exactly that.

Fidelity is pinned by `tests/fixtures/<surface>-catalogue-render.json`, HTML
recorded from the widgets before the render moved. `CatalogueRenderTest`
requires both the core function and the delegating widget to reproduce those
fixtures byte for byte. Change a renderer deliberately, re-record the fixture in
the same commit, and say so.

The member login surface follows the same pattern:
`agend_apps_records_render_member_login( array $settings ): string` in
`includes/records/render/member-login.php`, pinned by
`tests/fixtures/member-login-render.json` and proven byte-identical by
`MemberLoginRenderTest`. It returns `''` when the Elementor SSO gate
(`Agend_Apps_Settings::credential_login_enabled()`) is off; the widget keeps
its own edit-mode notice for that case and otherwise echoes the core
renderer.

### Directory: require sign-in to view details

The directory catalogue's `require_login_for_detail` setting (Detail View, off by
default) puts listing details behind a sign-in for a visitor who is not signed in
(`is_user_logged_in()`). It works on two levels.

**Links.** For that visitor every link to a listing points at
`wp_login_url( $detail_url )` instead: the card anchor and every field built from
`common:detail_url` (Agend Link, Agend Field and Agend Image `link to detail`) in
`agend_apps_records_render_cards()`, the cards the script builds itself, and a
click on a card in a catalogue that opens details in place. A direct load of a
detail path on a client-rendered catalogue sends the visitor to the same sign-in
page before anything is drawn. A signed-in visitor, or the setting off, gets
exactly the previous markup and config (`requireLogin` is only written when it
applies).

**Direct detail URLs.** A request for `/{page}/listing/{slug}/` (query var
`agend_dir_listing`, or the legacy `agend_listing`) is answered with a 302 to
`wp_login_url( $detail_url )` before anything renders and before any gateway
call: `agend_apps_records_maybe_redirect_directory_detail_to_login()`, on `wp` at
priority 4, ahead of the server-rendered detail swap at priority 5. It only acts
on a front-end GET for the main query. The setting lives on a widget, and a
server-rendered detail page never renders the widget, so the request cannot read
it there. Instead the setting is **mirrored on save** to a post meta flag on the
page, `_agend_apps_directory_require_login`, and the request reads that flag with
`agend_apps_records_directory_detail_requires_login( $page_id )`. The page is the
dedicated directory page when one is set, the queried page otherwise.

- The flag holds the list of builder sources that have the setting on, so one
  builder saving a page never clears what another recorded. Core records the
  `blocks` source on `save_post_page` (`parse_blocks`); Agend Elementor records
  `elementor` on `elementor/document/after_save`, through
  `agend_apps_records_directory_set_login_source()`. Core never reads
  `_elementor_data`.
- A page with several catalogues is flagged when **any one** of them has the
  setting on. Turning the last one off, or removing it, deletes the flag.
- A page saved before this existed has no flag. On the first request after an
  update the dedicated directory page is re-derived once
  (`agend_apps_records_directory_maybe_backfill_login_flag()`, per
  `AGEND_APPS_RECORDS_LOGIN_BACKFILL_VERSION`), and again whenever the dedicated
  directory page is changed. A builder takes part by listening to the
  `agend_apps_records_directory_backfill_login_flag` action.
- **Known blind spot:** only a catalogue placed in the page's own content is
  detected. One that lives only inside a saved template, an Elementor
  theme-builder template, a synced pattern or a block-theme template is not, and
  the setting then protects the links but not the direct detail URL. For a
  catalogue on a page that is not the dedicated directory page, save that page
  once after upgrading.

This setting gates navigation, not data: the directory proxy routes stay public,
like the catalogue itself. The decision lives in
`Agend_Apps_Records_Pages::login_target()`, so rendered links and the redirect
cannot disagree.

### Directory: item list custom fields

A listing's `item_list` custom field, for example a shopping centre's tenants, is
a list of objects. `GET /v1/directory/listings/{slugOrId}` returns it as
`{ key, label, type: 'item_list', value, item_fields }`: `value` is the items in
stored order, each `{ <item_key>: string | number }`, and `item_fields` is the
list's declaration, `{ key, label, type: 'text' | 'number' }` in declared order.
The gateway omits an empty list, and sends a restricted one as the usual gated
entry with no `value`. A gateway that predates `item_fields` sends none, and the
renderers then use the item keys in first-seen order as both the column order
and the headings.

Every surface that shows a custom field draws an item list through one PHP
renderer, `agend_apps_records_render_item_list()` in `includes/records/format.php`
(the catalogue script, `assets/js/directory-catalogue.js`, draws the same markup
client-side), so a list used to render as "Array", "[object Object]" or nothing
and now renders as one of two layouts:

- **Table** (the default). A header row of the item field labels and one row per
  item in stored order, inside `.agend-dir-cf__item-list-wrap`, which scrolls
  sideways on a narrow screen so the page itself does not. The wrapper takes
  keyboard focus (`tabindex="0"`) and is a named region (`role="region"`,
  `aria-label` is the field's label) so it can be scrolled without a mouse.
- **List**. One entry per item: the shown fields' values in declared order,
  joined by ", ", empty values skipped.

`number` cells take thousands separators (`number_format_i18n()` on the server,
the page's own `lang` in the script) and keep the value's own decimals. Every
cell is escaped. An item with nothing to show in the chosen fields is left out,
and a list with no item left renders nothing, not even its label. A number too
large to be one (`1e999`) stays as written.

`tests/fixtures/item-list-render.json` pins the markup. `ItemListRenderTest` holds
the PHP renderer to every case, and `tests/js/item-list-render.test.mjs` (run with
`node --test`, no dependencies, wired into the `blocks` CI job) loads the script's
renderer into a fake `document` and holds it to the same cases. Change the markup in
both renderers and re-record the fixture together.

Two controls choose how, both with new names that nothing else uses:

- `item_list_layout` (Table or List) and `item_list_fields` (item field keys,
  comma separated; blank shows all). **Item fields** limits the columns, or the
  list's values, to the named keys *in declared order*, ignores a key the list
  does not have, and shows every field when none of them match.
- On the **Directory catalogue** (Detail View) they apply to every item list on
  the detail. On the **Agend Field** surface (shown for a custom field) they
  apply to that one field.

Where each reaches the page:

- **Client-rendered detail.** The catalogue config carries
  `detail.itemList = { layout, fields }`, written only when it is not the default,
  so an existing catalogue's config is unchanged.
- **Server-rendered detail.** The detail never renders the widget, so
  `agend_apps_records_ssr_item_list_options()` reads the choice back from the
  catalogue on the host page, and only for a listing that has an item list. Core
  reads the first block-editor catalogue in the page's content; any other page
  builder answers the `agend_apps_records_directory_detail_settings` filter
  (Agend Elementor reads its own element data there; core never parses another
  builder's data). Nothing is mirrored or backfilled, unlike the sign-in flag.
  Only a catalogue in the page's own content is seen, so one inside a saved
  template, a synced pattern or a theme-builder template gives the defaults.
  A page with several catalogues uses the first.
- **Agend Field.** `common:custom_field` is `text` in the field registry, but a
  record whose entry for the key is an `item_list` makes it one:
  `agend_apps_records_field_kind_for_record()` settles the kind from the record
  (the `item_list` kind), and the field getter returns the whole entry rather than
  flattened text. It always renders in a `div`, whatever HTML tag is chosen, and
  without the before and after text. An empty or missing list shows the
  widget's fallback text; a restricted one shows its restricted text and no values.
- **Retired panel and templated details.** The retired `listing_custom_fields`
  panel, and any templated detail that still renders the whole Details section,
  always use the default table of every item field, since the Detail View controls
  belong to the catalogue widget. For a layout or fields chosen per widget, use an
  Agend Field pointed at the custom field.

The table and list styles are `assets/css/item-list.css`, registered as
`agend-apps-records-item-list` and a dependency of both the directory catalogue
and the Agend Field stylesheets, so each loads it with no further wiring. The
editor's preview listing carries a `tenants` item list, which also puts it in the
custom field picker.

### Agend Field: yes/no custom fields

A custom field entry with `type: 'boolean'` is a yes/no field. Its `value` is
usually a bool, but the gateway may send a string or a number. Read as text it
showed "1" for true and nothing for false, and the nothing fell through to the
widget's Fallback text, so a "no" looked like missing data. The Agend Field now
renders it as a `bool` instead, with the wrapper class `agend-field--bool`.

`common:custom_field` is `text` in the field registry, and
`agend_apps_records_field_kind_for_record()` settles the kind from the record, as
it does for an item list or a multi-select: a `boolean` entry whose value reads
as true or false is `bool`, and the field getter returns that bool rather than
flattened text.
`agend_apps_records_custom_field_bool_value()` decides what reads as which:

- A PHP bool is itself. A number is true unless it is zero.
- A string, trimmed and lowercased, is true for `1`, `true`, `yes`, `y` and `on`,
  and false for `0`, `false`, `no`, `n` and `off`.
- Anything else (an empty string, null, an array, text such as "Approved") is
  neither, so the field stays text and shows as written.

A custom field stored as text, such as `1` and `0` or `yes` and `no`, is not
detected, because the entry's type says text. The **Show as true or false**
toggle (`custom_field_bool`, off by default) reads any custom field's value by
the same rules. With it on, a value that does not read as true or false still
shows as written.

Two controls word the result, in the Formatting section and shown only for a
custom field:

- `custom_field_bool_true` (**Text when true**, default "True").
- `custom_field_bool_false` (**Text when false**, default "False"). Leave it empty
  to show the Fallback text for a false value instead.

An empty wording stays empty; only an absent setting takes the default. These
are separate from `bool_true` and `bool_false`, which keep their defaults ("Yes"
and nothing) and still word the built-in yes/no fields such as Sold out. The
two pairs never show together: `bool_true` and `bool_false` are hidden for a
custom field, and the custom field controls are hidden for any other field.

A custom field with no entry for the key, an entry with no value, and a value
that does not read as true or false stay text, so "no data" still shows the
Fallback text and "False" is only ever a recorded no. A restricted entry (gated)
is never read as a bool: it shows the Restricted text and no value, as for any
other custom field. Before and after text, the label, the link to the detail page
and the HTML tag behave as for any other field.

### Filter: category levels (directory)

The directory **Category** filter has a **Category level** setting
(`category_level`, shown only when the filter is Directory > Category) so two
filters on one page offer a category and then its subcategories:

- **All categories** (the default) is the filter as it was: every category the
  API returns, in the order it returns them, with checkboxes, a dropdown or
  buttons.
- **Top level** offers only categories with no parent.
- **Subcategories of selected** offers the children of the category chosen in
  the Top level filter, in API order, and is hidden until a top-level category
  with children is chosen. Its "Any" option uses the filter's own **"Any" option
  label** setting.

Top level and Subcategories of selected show as a dropdown or buttons only; a
saved Checkboxes presentation falls back to the dropdown, because a level shows
one category at a time. With **Choices I define** the level is ignored, since
author defined choices carry no category tree.

- **One selection.** Both levels write the catalogue's existing
  `state.categories`, so the query builders, the Agend Map and **Clear filters**
  need no change. A selected top-level category is shown by the Top level filter
  and its children are offered by the other; a selected subcategory is shown by
  the Subcategories filter, with its parent shown by the Top level filter.
  Choosing the Subcategories filter's "Any" sets the selection back to the
  parent, choosing the option a level already shows clears it the same way (on
  Top level, to no category), and choosing a different top-level category
  replaces the selection, so a stale subcategory never lingers. When another
  Category filter on the page leaves several categories selected, both levels
  show "Any" (the Subcategories filter only while every selected category sits
  under one top-level category; otherwise it is hidden), and a choice in either
  replaces the selection with that one category. A top-level category is sent
  alone; the API widens it to listings linked to any of its subcategories.
  Buttons are kept per category across redraws, so keyboard focus stays on the
  chosen button.
- **The derivation** is a pure module, `assets/js/category-levels.js`
  (`window.agendFilters.categoryLevels`), registered as
  `agend-apps-records-category-levels` and a dependency of
  `agend-apps-records-filters`, so it always loads first. `assets/js/filters.js`
  draws the two levels from it and redraws them on a state-change notification
  that every filter's write raises, because controls are otherwise built once
  and rebuilt only by Clear. `tests/js/category-levels.test.mjs` exercises the
  module under Node, and CI runs it.
- **The runtime config.** `agend_apps_records_filter_config()` writes
  `categoryLevel` (`all`, `top` or `sub`) for the directory Category filter, and
  its source carries `parentKey: 'parent_id'` (the registry entry's `parent`).
  The script reads each category's id, name and parent through the source's
  `value`, `labelKey` and `parentKey`. A Subcategories of selected filter is
  drawn hidden by the server and shown by the script only once it has
  subcategories to offer.
- **The categories request.** `agend_apps_directory_get_categories()`, now in
  `includes/api/directory-categories.php`, asks `GET /v1/directory/categories`
  for `limit=500&active_only=true&counts=false` (still filterable through
  `agend_apps_directory_get_categories_args`), so a tree larger than the API's
  default page of 50 arrives whole and an inactive category is never offered.
  The response is cached under a key that includes those arguments, so a list
  cached by an earlier release is not served after upgrading. The legacy filter
  bar and the catalogue's category exclusion options read the same function and
  so also receive up to 500 active categories. When an API version rejects a
  `limit` above 100 (a 400 or 422 response), the request is retried once at 100,
  cached under its own key, so the filters still get a list, capped at 100,
  instead of none; any other failure is not retried.

### Filter: range brackets (custom field)

The Agend Filter's **Range brackets** presentation (`range_brackets`, offered by
the custom field filter beside **Number range**) lets a visitor pick one preset
bracket, "Under 10,000", "10,000 to 30,000", "Over 30,000", instead of typing a
minimum and maximum. Both bounds are inclusive and either may be open. It is
only a way of filling in the existing `custom_fields[<key>][min]` and `[max]`:
choosing a bracket writes exactly the `{min, max}` strings the Number range
control writes, so the request, Reset and pagination are unchanged. No gateway
or proxy change is involved.

- **Where the brackets come from.** *Use Agend's brackets* (the default) reads the
  `presets` of the field's entry in `GET /v1/directory/facets`, an array of
  `{ label, min?, max? }` where an omitted or `null` bound is open. *Custom
  brackets* uses the widget's own list instead. If Agend is chosen but the facet
  has no presets, the widget's list is the fallback. Custom never falls back to
  Agend. With nothing to offer, a visitor sees no control (the script hides it,
  or the server draws nothing for an empty custom list) and an editor preview
  says why in place of the control.
- **The custom list** is one bracket per line, `Label | min | max`, a blank bound
  being open: `Under 10,000 | | 9999`. A bound is a plain number (no thousands
  separators), a minimum may not be above its maximum, and at least one bound is
  required. Lines that do not fit are skipped, not guessed at, and the editor
  preview lists them; at most 12 brackets are used. The same rules validate
  Agend's presets, quietly. Parsing is
  `agend_apps_records_filter_range_brackets_parse()`; the validated rows reach the
  script as `rangeBrackets.custom` in the filter's `data-agend-filter` config, so
  the script never parses the text.
- **Display** is a dropdown, buttons or radio buttons, each with an "Any" choice
  (label configurable, default "Any") that clears the range.
- **Restoring a selection.** When the control is built, the range already in the
  catalogue state decides what is selected. Bounds that exactly match a bracket
  select it. Bounds that match none (a hand-edited or shared range, or a
  bracket Agend has since changed) show **Any**, but the state is left alone, so
  the results stay filtered by that range and choosing **Any** clears it. The
  control never rewrites the state to suit itself. Catalogue state is not yet
  read from or written to the URL by these scripts; anything that puts a range
  into `state.custom_fields` before the controls are built is reflected.
  `window.agendFilters.rangeBrackets.find()` is the exact-match rule, for a layer
  that wants to name the active bracket (a chip).
- **The first paint** is the same disabled, `aria-busy` stand-in the other
  controls use, drawn in the final shape of the chosen display with only "Any".

### Filter: Organisation (directory)

The Agend Filter widget and block offer **Directory > Organisation**: a Search
box that narrows a directory catalogue, and an Agend Map following it, to the
listings that have at least one location whose name contains the typed text.
It is how a visitor finds practitioners by the practice they work at. There is
no settings toggle: a site turns it on by adding a filter to the catalogue's
filter template and choosing Organisation. The label is translatable through the
`agend-apps-core` text domain, and the placeholder can be set on the filter.

- **Registry entry.** `organisation` in `agend_apps_records_filter_registry()`
  (`includes/records/filters.php`), listing catalogues only. Scalar, with the
  Search box as its only control, so it keeps the Search box's 300 ms debounce
  and writes the `location_name` catalogue state. Everywhere except the visible
  label the filter is called location name, because that is what the API
  matches.
- **The request.** Both parameter builders send the state as the API's
  `locationName`: `agend_apps_records_listings_list_args()`
  (`includes/records/query.php`) and `queryParams()`
  (`assets/js/directory-catalogue.js`). The value is trimmed, sent unslashed (an
  apostrophe, as in `St Vincent's`, arrives with no added backslash), sent as one
  value that is never split on commas, and left out entirely when blank. The
  gateway does the matching: case-insensitive, a literal substring, and per
  listing rather than per location.
- **Parity.** The two builders must stay in step key for key.
  `tests/fixtures/directory-location-name-params.json` holds the filter states
  and the value each must send; `ListingFieldsTest` asserts the PHP side and
  `tests/js/directory-query-params.test.mjs` the script, and CI runs both. A
  filtered page is not reloaded from the URL (filter state is not carried
  there), and the server-rendered first page is always built with no filter
  state, so this is proved by test rather than by reloading.
- **Allow-lists.** `locationName` is in
  `agend_apps_records_fragment_allowed_params()` for `listing`, which the
  server-built request and the card-template fragment route both pass through,
  and in `search_args()` and `search_filters()` of the REST proxy
  (`includes/rest/directory-routes.php`), which the markers route shares, so
  the map follows the catalogue. The proxy sanitises it with
  `sanitize_text_field`, which collapses runs of inner whitespace and strips
  `%XX` octets; a visitor does not type either on purpose. The card-template
  fragment route forwards `locationName` without `sanitize_text_field`, so a
  value such as `100%Beef` can ask the list and the markers slightly different
  questions; the sibling filters behave the same way.
- **Export reports.** The Export Report widget never offers Organisation: no
  report declares a parameter it would fill. It is excluded from both registry
  walks in `includes/records/schema/export-reports.php`,
  `agend_apps_records_export_reports_catalogue_source_options()` (the editor's
  picker) and `agend_apps_records_export_reports_filter_state_keys()` (the
  click-time map). Excluding it from only one would leave it in the editor and
  resolving to an empty value when clicked.
- **Needs the API.** The parameter does nothing until the gateway accepts
  `locationName` on `GET /v1/directory/search` and `/v1/directory/markers`
  (`SPEC-DIR-20261012-directory-organisation-filter`).

## Listing enquiry form

A visitor on a directory listing page can send an enquiry to the listed member.
WordPress sends no email: the browser posts to a nonce-checked route here, the
route checks the captcha, and the Agend gateway sends both messages.

- **Route**: `POST /agend-apps/v1/directory/listings/{slugOrId}/enquiries`,
  forwarded to `POST /v1/directory/listings/{slugOrId}/enquiries` by
  `agend_apps_directory_send_listing_enquiry()` in
  `includes/api/directory-enquiries.php`. Body: `first_name`, `last_name`,
  `email`, optional `phone`, `message`, optional `terms_accepted`, and
  `captcha_token` (read here, never forwarded). Fields are sanitised and checked
  against the gateway's limits first, so a visitor who mistyped a field keeps an
  unspent captcha token. Success is `{ "success": true }`; a failure is
  `{ "success": false, "code", "message", "fields"? }` with a visitor-safe
  message. A gateway or provider error body is never passed through.
- **Scope**: `directory.enquiries.send`. It is in the endpoint scope map and in
  the optional-feature registry as `directory_enquiry_form`, so the form stays
  hidden until the connected key holds it (run Verify Key after adding it).
- **The call is made without the member token**: an enquiry is a visitor's
  message, whoever is signed in.
- **Visitor IP**: sent as `x-agend-visitor-ip` for the gateway's per-visitor rate
  limit. It is `REMOTE_ADDR`; `X-Forwarded-For` is not trusted. A site behind a
  trusted proxy returns the real address from the `agend_apps_visitor_ip` filter.
- **Errors**: the gateway's error `code` (`VALIDATION_ERROR`, `NOT_FOUND`,
  `LISTING_NOT_ACCEPTING_ENQUIRIES`, `TERMS_REQUIRED`, `RATE_LIMIT_EXCEEDED`) is
  read from the standard error envelope, falling back to the HTTP status
  (400/422, 404, 429). A validation error's `details.fields` is used for its
  field names only: each known field gets this route's own message and the form
  highlights it. Anything else, including a validation error naming no known
  field, is a generic "could not send" message. A stale or missing nonce answers
  403 `agend_enquiry_session_expired`, which the form shows as "reload the page".
- **Rate limits are the gateway's, not the site's**: the call sets
  `isolated_rate_limit`, so a 429 for one visitor neither short-circuits other
  Agend calls on the site nor is overwritten by a successful enquiry's headers.
- **Text is not rewritten**: only invalid UTF-8 and control characters are
  removed. `<`, `&` and `%ab` reach the member as typed; the gateway owns output
  escaping. Length limits are counted in UTF-16 units, as the gateway counts.
- **Renderer**: `agend_apps_records_render_listing_enquiry()` in
  `includes/records/render/listing-enquiry.php`, page-builder agnostic. The
  Agend Elementor "Agend Listing Enquiry Form" widget is an adapter over it.
  It renders only for a listing in record context that the gateway says
  `accepts_enquiries`, and shows a terms checkbox only when the listing has an
  `enquiry_terms_url`. The listing's own email address is never read.
- **Assets**: `agend-apps-records-listing-enquiry` (script and style) are
  enqueued by the widget only on pages that use it. The script loads the
  captcha provider's own script itself, so a cached page or Elementor's element
  cache cannot leave a form without one, and no other page loads it.

### Captcha

Settings > Agend Apps > Form Captcha:

| Setting | Notes |
| --- | --- |
| Provider | None, Cloudflare Turnstile, Google reCAPTCHA v3 (invisible, score; stored value `recaptcha`) or Google reCAPTCHA v2 ("I'm not a robot" checkbox; stored value `recaptcha_v2`). A provider missing its site key or secret counts as not configured. |
| Site key | The provider's public key, for the selected version (v2 and v3 keys are not interchangeable). Rendered into the page. |
| Secret key | Write-only. Stored encrypted in the secret store, never rendered; the `AGEND_APPS_CAPTCHA_SECRET` constant overrides it. |
| reCAPTCHA v3 score threshold | v3 only. Default 0.5. |
| reCAPTCHA v3 action name | v3 only. Default `agend_enquiry`; the siteverify answer must carry the same action. |

With no provider configured the form is hidden and the route refuses
submissions. For local development only, define `AGEND_APPS_CAPTCHA_ALLOW_NONE`
true (or return true from the `agend_apps_captcha_allow_none` filter) to allow
submissions without one; the gateway's rate limiting is then the only control.
The hostname the provider reports must be the site's own (`home_url()` or
`site_url()`); the `agend_apps_captcha_allowed_hostnames` filter widens that list.

reCAPTCHA v2 renders the checkbox just above the submit row (where Turnstile
renders) and verifies success and hostname only; it has no score or action.
Google's published reCAPTCHA test keys (site key
`6LeIxAcTAAAAAJcZVRqyHh71UMIEGNQ_MXjiZKhI`, secret
`6LeIxAcTAAAAAGG-vFI1TnRWxMZNFuojJ4WifJWe`) are v2 keys: choose reCAPTCHA v2 and
enter both in the settings. They always pass, and Google reports the placeholder
hostname `testkey.google.com` instead of the site's own; with reCAPTCHA v2
selected and the test site key stored, that host is accepted automatically and
the settings page warns that the test site key is in use. With any other site
key it is refused. There are no v3 test keys; a v3 provider holding them refuses
their answer as `hostname_mismatch`, because the hostname is checked first.

Other providers' documented test keys also answer with a fixed placeholder
hostname, so a local, staging or Playwright setup using them is refused as a
hostname mismatch until `agend_apps_captcha_allowed_hostnames` adds that host. Every
captcha refusal records its reason code (`hostname_mismatch`, `action_mismatch`,
`low_score`, `rejected`, `unreachable`, `bad_response`, `missing_token`,
`not_configured`) in the API log, never the token or secret.

`Agend_Apps_Captcha::verify()` fails closed: a provider selected without a
secret, an unreachable provider, a non-2xx or malformed answer, a hostname
mismatch, a missing score, a low score and an action mismatch all refuse the
submission.

## Public certificate and badge lookups

`GET /agend-apps/v1/lms/certificates/verify/{code}` and
`GET /agend-apps/v1/lms/badges/verify/{token}` (and the PHP wrappers
`agend_apps_lms_verify_certificate()` and `agend_apps_lms_verify_badge()` behind
them) answer anyone, so every lookup passes the same guard
(`includes/credential-guard.php`, counters in `includes/public-throttle.php`,
the one throttle every public route shares: the Resources search and Ask use it
too, for a visitor, a signed-in member and the whole site):

- **Only real code shapes are forwarded.** A `VER-` plus 20 hex verification
  code, a 32 hex badge share token, or a legacy 8 to 12 character certificate
  code. Anything else, including every hyphenated certificate number
  (`CERT-2026-000123`), is refused with 400 `agend_apps_invalid_credential_code`
  before anything is counted or called, so the gateway's sequential numbers can
  never be walked through the site. A canonical code typed in the wrong case
  (`Ver-3fa...`) is corrected before it is sent. The wrappers apply the same
  check, so a PHP caller is covered too. A site holding another format adds it
  with the `agend_apps_credential_code_shapes` filter.
- **Per-visitor limits**: 10 a minute and 60 an hour, keyed on a salted hash of
  `REMOTE_ADDR` (an IPv6 address counts as its /64). `X-Forwarded-For` is not
  trusted; a site behind a trusted proxy returns the real address from the
  `agend_apps_visitor_ip` filter. A visitor with no usable address shares one
  set of limits with every other such visitor. No address is stored.
- **A site ceiling** of 20 lookups a minute in total, so a script spread across
  many addresses cannot spend the key's shared budget. Over it every visitor
  gets 429 `agend_apps_credential_busy`; a visitor over their own limit gets 429
  `agend_apps_credential_rate_limited`. Both carry `Retry-After`. Change the
  numbers with the `agend_apps_credential_check_limits` filter
  (`visitor_per_minute`, `visitor_per_hour`, `site_per_minute`); a value below 1
  is ignored, so the throttle cannot be switched off.
- **Called as a visitor's lookup**: the wrappers set `unattended` (no member
  token is minted or attached) and `isolated_rate_limit` (a gateway 429 for a
  lookup does not stop the site's other Agend calls, and the site's own stop
  state does not stop a lookup). Answers are sent `Cache-Control: no-store`.
- **No captcha** on the GET routes, because a GET cannot carry a token: a visitor
  over the limit is refused instead.

## Agend Form

Add **Agend Form** to a page and choose a published CRM form. The block and the Elementor widget save the form's ID, so renaming its published link keeps existing pages connected. Forms with file, membership, password, address or repeating section fields, plus forms that create a login or add products to a cart, open the hosted form on the member portal. Editors see which feature requires the link.

1. Give the website's Agend key the `sites.config.browse`, `crm.forms.read` and `crm.forms.submit` scopes.
2. In the organisation's Agend Dashboard, add the site's HTTPS origin under **Settings → Site builder → Domain → Allowed websites**.
3. Under **Bot protection**, configure the organisation's Turnstile key to cover that website. The Agend Form block gets the public site key from Agend.
4. Test message and redirect confirmations on the published page. If the form has a workflow that tags a member, submit while signed in and check the member's contact in Agend.

Core reads the published forms list and each selected definition server-side. The block posts to `/agend-apps/v1/forms/{form_id}/submissions`, which forwards the visitor address and the signed-in member's bearer to Agend when available. The API exchange log records the request outcome without its answers or captcha token. If you use a full-page cache, have it bypass pages for signed-in WordPress users so the member's REST nonce reaches their browser. Sites behind a trusted reverse proxy can configure the existing `agend_apps_visitor_ip` filter to recover the visitor address.

## Credential check

The **Agend Credential Check** surface (`credential-check`; block
`agend-apps/credential-check`, Elementor widget in Agend Elementor) is a public
form where a visitor checks a certificate or badge code against the Agend
learning record: an employer with a printed certificate, a regulator, anyone
who scans a link. It needs the `lms.certificates.verify` scope (the surface gate)
and, for badge codes, `lms.badges.verify` too (the optional feature
`lms_credential_badges`: a certificate-only key refuses a badge code with a
clear message). It works the same in every member sign-in mode, because every
call is a visitor's lookup that carries no member token.

- **Route.** The form posts `{ code, captcha_token }` to
  `POST /agend-apps/v1/lms/credentials/verify` and always gets a JSON `status`:
  `valid`, `ended`, `not_found`, `invalid` (with a `reason`), `captcha_failed`,
  `busy` (with `retry_after`, and `Retry-After`) or `unavailable`. Every answer is
  `Cache-Control: no-store`. The route is public: the captcha and the throttle are
  the gate, not a nonce, which would fail on a page-cached visit from a scanned
  QR code for no gain on a read-only check. The two GET proxies under
  `lms/certificates/verify` and `lms/badges/verify` are kept for existing callers
  and deprecated in favour of this route, which also checks a captcha and keeps
  the code out of URLs and logs.
- **Order of refusal** (`agend_apps_credentials_handle()` in
  `includes/credential-check.php`): the format of the code (free, never counted),
  the visitor's limits (counted once a code is well formed, even if the captcha
  then fails, so farming tokens is throttled too), the captcha (a token is single
  use, so a mistyped code is refused before one is spent), the site-wide ceiling
  (spent only on a real lookup), then one gateway call. See "Public certificate
  and badge lookups" for the limits and the code allow-list.
- **What a pasted link does.** A link is reduced to its code and never fetched:
  the `agend_code` or `code` query value, else the segment after `/verify/` or
  `/badges/`, else the last segment. A pasted internal badge id (a UUID, which the
  LMS Share button copies and which never resolves) gets its own hint.
- **Captcha.** Required and fail closed, exactly as the listing enquiry: with no
  provider set up (and no `AGEND_APPS_CAPTCHA_ALLOW_NONE` development opt-out)
  `Agend_Apps_Captcha::submissions_open()` is false, visitors see nothing and
  the route answers `unavailable`. Editors are told why in the block notice and
  the Elementor canvas. The provider code lives in the shared script
  `assets/js/captcha-client.js` (handle `agend-apps-captcha-client`); the
  listing enquiry keeps its own copy until it is moved onto it.
- **Found means the record exists, and nothing more.** The result is a success
  only when the answer is a 2xx, `success` is not false, `data.valid` is `true`
  and the credential names a course or badge. `valid: false` is `not_found`. A
  transport error, a timeout, a 5xx, a 429, a missing key scope, or any answer of
  another shape is `unavailable` (or `busy`), never `not_found`: telling someone
  a real credential does not exist is the worst thing this can do. Every accepted
  code is exactly one call, so there is no second lookup whose failure could be
  mistaken for "not found". The wording says the record exists and does not say
  whether the holder is currently accredited.
- **What is shown.** A certificate: the course, the certificate number, the issue
  date, CPD points above zero, the instructor and up to five topics. A badge: its
  name, picture and colour, the course, the earned date and CPD points, and the
  earner's name only when the editor turns "Show the name of the person who
  earned a badge" on (off by default: the association, not the learner, makes a
  badge public). The page carries a key for that setting; a request without it
  never gets a name. A certificate never shows a holder name (the platform holds
  no consented value), no result shows an issuer (the answer carries no account,
  so the plugin cannot say whose it is) and none shows an expiry. If a future
  gateway sends `revoked_at`, an `expires_at` in the past or an inactive `status`
  the result says "No longer valid"; an `expires_at` in the future shows "Valid
  until". Every string is stripped of tags and capped, a colour must be hex and a
  picture must be https, and the script draws all of it with `textContent`.
- **Deep link.** The page address `?code=` (the name is a setting, and
  `?agend_code=` always works too) fills the box and, when "Check straight away"
  is on, runs the check on load. The page HTML is the same for every visitor, so
  a cached page can serve a printed link or QR code. With reCAPTCHA v3 or
  Turnstile the token is taken in the background; with the v2 checkbox the code is
  filled in and the visitor presses the button.
- **Assets.** `agend-apps-records-credential-check` (script and style, both named
  by the block's `viewScript` and `style`); the script depends on
  `agend-apps-captcha-client`.

## Member job credits

A member pays for each job they post from this site with a job credit held in
the association's CRM (in Upbeat, an entitlement record). Agend is the credit
authority: it checks for an unused credit when a job is posted, records the
spend, writes it back to the CRM, and frees the credit when staff reject the
job or the member withdraws it. This site never reads or writes credits itself.

- **Who the member is**: their contact pair, `external_source` plus
  `external_id`. The source is `upbeat-contacts` unless the
  `agend_apps_jobs_contact_source` option or filter says otherwise; the id is
  `agend_apps_user_external_id()`, the membership number on an Upbeat site.
  Agend matches the pair exactly, never by email.
- **Client** (`includes/api/jobs.php`): `agend_apps_jobs_get_credits()`,
  `agend_apps_jobs_get_submissions()`, `agend_apps_jobs_get_submission()`,
  `agend_apps_jobs_create_submission()`, `agend_apps_jobs_update_submission()`,
  `agend_apps_jobs_withdraw_submission()` and
  `agend_apps_jobs_close_submission()`, over `/v1/jobs/credits` and
  `/v1/jobs/submissions`. They send the site key only, never the member's
  bearer, because one key acts for every member.
- **The count** (`Agend_Apps_Jobs_Credits::count()`, `includes/jobs-credits.php`):
  how many unused credits a member has, cached for five minutes per member
  because one key carries every member's page views. It is forgotten when the
  member posts (`forget()`) and when a `jobs.submission.rejected` or
  `jobs.submission.withdrawn` webhook names the member. A count that cannot be
  read is an error (never zero) and is remembered for 30 seconds; a site that
  cannot count at all (`SOURCE_NOT_ALLOWED`, `JOB_CREDITS_NOT_CONFIGURED`,
  `JOB_SUBMISSIONS_DISABLED`, a missing scope) for five minutes.
- **Content Personalisation (ESAC)**: the "Agend Jobs > Has an unused job
  credit" condition passes only for a signed-in member whose count is above
  zero, so a section offering "Post a job" stays hidden, and its inverse (buy
  credits) shows, whenever the count is unknown. It is what the site offers,
  not a guarantee: Agend checks again when the job is posted. Not offered when
  the key is known to lack `jobs.submissions.browse`.
- **Gateway setup**: the site key holds `jobs.submissions.browse` (and, to
  post, `jobs.submissions.create` and `jobs.submissions.manage`); the key may
  create contacts under `upbeat-contacts`; the organisation has a job credit
  setting and member job submissions switched on.

## Member job submissions

A signed-in member posts a job to the jobs board from this site, paid for with
one of their job credits, and staff approve it in Agend before it goes live.
The **Agend Member Jobs** surface (`member-jobs`; Elementor widget in Agend
Elementor) shows the member's credits, their submissions with status, and the
"Post a job" form. Agend decides everything about credits (see "Member job
credits" above).

- **Routes** (`includes/rest/jobs-me-routes.php`, signed-in user only, cookie
  nonce; `me` is the signed-in WordPress user): `GET /agend-apps/v1/jobs/me`
  (`page`), `POST /jobs/me`, `GET /jobs/me/credits`, `GET /jobs/me/{id}`,
  `PATCH /jobs/me/{id}`, `POST /jobs/me/{id}/withdraw` and
  `POST /jobs/me/{id}/close` (`filled`). Answers are `{ success, data }` or
  `{ success: false, code, message, fields? }`; `code` is stable and `message`
  is this site's own wording, never the gateway's. Registered before the public
  `jobs/{slug_or_id}` route, which would otherwise read `me` as a slug.
- **Posting** (`Agend_Apps_Jobs_Submissions::submit()`): checks that cost
  nothing come first (signed in, the key not known to lack
  `jobs.submissions.create`, the member has a membership number, a first and
  last name and an email). Then `POST /v1/jobs/submissions` with the member's
  contact pair, name and email: Agend finds the contact by the pair, or creates
  it (never matching by email), and answers `202` with the job as
  `checking_credit`. The browser then polls `GET /jobs/me/{id}` every 3 seconds
  for up to 30: `pending` means a credit paid for it and it awaits review,
  `no_credit` means none was available and nothing was spent, and a check
  still running is left to finish (the row updates later).
- **No double posts**: the form sends a `request_id`, and the site sends
  `wp-<user id>-<request_id>` as the `Idempotency-Key`. The browser keeps the
  id while the outcome is unknown and starts a new one after a refusal. A
  timeout, a `5xx`, an unreadable answer or an idempotency `409` is
  `unconfirmed`: the member is shown their list rather than a second submit.
- **Statuses** as the member sees them: Agend's `approved` is `published`, or
  `expired` once its listing period ends; `closed` is `filled` when the member
  said so. The rest (`checking_credit`, `pending`, `no_credit`, `rejected`,
  `withdrawn`, `closed`) pass through. The browser never gets `credit_ref`,
  `account_id` or `contact`.
- **The list** groups the member's jobs into Current (`checking_credit`,
  `pending`, `published`) and Past (the rest), in the order Agend returns
  them, with the counts of the jobs loaded so far. Each row shows the place,
  employment type and work arrangement, a status pill, the submitted date and
  what has happened since. The table carries the Agend theme's
  `at-table-reset` class so the theme's table margins stay out of its panel.
- **Apply clicks** (`includes/jobs-apply-clicks.php`): the row shows "Apply
  clicks: 12" when the item carries `apply_clicks`. The site adds that only to a
  job that has been live, has at least one click and was submitted after
  counting began here, which is the moment Agend first confirmed a click from
  this site, not the moment the plugin was updated. Nought is never shown,
  because a click can fail to reach Agend. Agend's own `apply_click_count` is
  never passed to the browser. See "Counting Apply clicks" below.
- **Withdraw** a pending job and Agend frees its credit; **close** a live one
  and it does not, because the listing ran. The site forgets its cached credit
  count after a post, a settled check and a withdrawal. Agend's count can lag
  a few seconds behind a withdrawal, so after one the panel shows at least the
  count it had before plus the credit returned.
- **Fields**: everything `POST /v1/jobs/submissions` takes in `job` except the
  logo (the gateway only accepts an `https` address the site hosts, and there
  is no upload yet). The description is typed as plain text and sent as
  escaped paragraphs. Title, employment type and work arrangement are always
  required; the widget chooses which other fields are required or hidden
  (enforced by the form, the gateway re-checks its own rules) and adds "tag
  questions", each a dropdown or tick boxes over some of the board's tags, for
  example a salary band.
- **My Account > Jobs** (`includes/my-account-jobs.php`, WooCommerce only):
  a "Jobs" item after Orders at `/my-account/my-jobs/` (namespaced: a bare
  `jobs` endpoint would also claim any page path ending in `/jobs/`). It shows the template
  chosen in Agend Widgets settings ("My Account Jobs template"), or the Member
  Jobs surface on its own. Lay the template out with Content Personalisation
  rules such as "Agend Jobs > Has an unused job credit".
- **Buying credits**: "Job credit products" in Agend Widgets settings picks up
  to three WooCommerce products (the CRM credit products, imported by the
  products extension). Each becomes a Buy button in the widget, linking to
  `?agend_jobs_buy=<id>`. A signed-out visitor signs in first. WooCommerce's
  add-to-cart checks run as for any add (the products extension keeps a CRM
  renewal invoice on its own this way); the product goes in the cart once and
  checkout opens, or a refusal returns to My Account > Jobs with WooCommerce's
  notice. Only a configured product is accepted. Buying a product grants the
  credit in the CRM; Agend counts it from there.
- **Gateway setup**: see "Member job credits" above. Without
  `jobs.submissions.browse` and `jobs.submissions.create` the surface draws
  nothing for a visitor.

## Counting Apply clicks

The jobs board (`assets/js/jobs-catalogue.js`) sends a beacon to
`POST /agend-apps/v1/jobs/{id}/apply-click` when a visitor opens the application
link or email, by mouse, keyboard or middle click. The route is public with no
nonce, because the page may come from a cache, and always answers an empty 204.
`Agend_Apps_Jobs_Apply_Clicks` then calls `POST /v1/jobs/{id}/apply-clicks`
under `jobs.listings.browse`, which a key that shows the board already holds.

- **Dropped before any call**: a page on another site, a declared bot or empty
  user agent, and anything over a limit. A page is on this site when the browser
  says `Sec-Fetch-Site: same-origin`, or its `Origin` is this site's own address,
  scheme and port included. Another subdomain is another site. A browser that
  sends neither header is let through to the limits.
- **Limits**: one click a visitor (address and browser) a job an hour, 10 an
  address a job an hour, 60 an address an hour, and 30 a minute and 600 an hour
  for the site. Change them with the `agend_apps_jobs_apply_click_limits`
  filter. They are the shared public throttle's salted hashes and counts, which
  expire within the hour. An IPv6 address counts as its /64, so a connection
  given a larger block counts as many addresses.
- **What is kept about the visitor**: those hashes. The call's row in the API log
  has the job id and the time, with the network prefix and user left empty.
- **Behind a proxy** that does not restore the visitor's address, every visitor
  shares one address and clicks are undercounted. Return the real one from the
  `agend_apps_visitor_ip` filter.
- **When Agend does not count**: a job that is not live changes nothing. An
  outage or rate limit stops calls for a minute. A refusal (`401`, `402`, `403`,
  or an API without the route) stops them for five minutes, then an hour at a
  time, and hides the members' numbers until a click is counted again. Counting
  then carries on from where it began, unless the first and latest refusals were
  a day or more apart with no click counted between, in which case it starts
  afresh. Only refusals the site actually met count: two brief faults days apart
  on a quiet site can restart it, and a long outage nobody clicked through does
  not.
- **To start counting on a site**, click Apply once on any live job and check
  that the job's count went up. A click within an hour of a refusal may be
  dropped; if so, try again later. Changing the site's address, gateway, API key
  or WordPress salts starts counting again, and also ends any wait.
- **Not counted**: links inside the "How to apply" text, as on the board Agend
  hosts, since they may lead anywhere; and "Open in new tab" from the browser's
  own menu, which a page cannot see.
- **May count twice**: two clicks at the same instant from two tabs, because
  WordPress transients are not atomic.

## Member access state

`agend_apps_member_access_state()` (`includes/member-access-state.php`) answers,
for the visitor in front of the site, "can this member's own Agend details be
read right now, and if not, why not". It is the one function any surface that
shows a signed-in member their own data asks first. The Member Summary and the
Resources routes use it; the Learning Pathways progress feature is meant to.

- **Signed in** is `is_user_logged_in()`, in every mode. **Linked** is a
  non-empty `agend_apps_get_bearer_token()`, probed once per request (the
  resolver can mint a token and can wait about three seconds on another
  request's mint). The reason is only worked out when there is no bearer.
- **Never `window.agendApps.loggedIn`.** It is true only when a stored credential
  session exists, so it is false for every `wordpress` and `sso` member. The
  Member Summary never reads a signal in the browser: the server's answer comes
  back from its route. A surface whose page must stay the same for every viewer
  and that only needs to know whether to ask the site for a member's own details
  (the Resources scripts) reads `window.agendApps.signedIn` instead, which the
  page header sets from `is_user_logged_in()` in every mode, and leaves "is this
  user a member" to its route, which answers from this resolver. Older scripts
  that still read `loggedIn` (Account Link, the Courses catalogue's enrol button,
  and the Directory catalogue and detail page) are not changed here and still see
  `false` for `wordpress` and `sso` members. Header Auth carries its own flag for
  `wordpress` mode in its widget config.
- **Not `agend_apps_account_link_state()`.** It answers `linked` for every
  signed-in user in `credentials` mode without looking for a session, and in
  `wordpress` mode it ignores the recorded link state and calls the SSO status
  endpoint on every render. It is left as it is for the WooCommerce My Account
  endpoint, which is its one caller, and its docblock says so. The resolver calls
  it once, in `sso` mode, only when there is no bearer, for the address that
  starts the link.
- **States:** `signed_out`, `ready`, `connecting`, `not_linked`,
  `not_configured`, `no_member_record`, `unavailable`. Each answer also carries
  `reason` (machine), `action` (what the member can do), `retry_after`,
  `sign_in_url`, `initiate_url`, `mode`, `signed_in`, `linked` and `detail`.
- **Reasons by mode, when there is no bearer.** `credentials`: no stored session
  is `session_missing` (sign out and in again). `sso`: no external id,
  `missing_scope` (the key lacks `sso.identities.read` and `sso.tokens.create`,
  which the token worker needs), then one status read, `unlinked` giving
  `sso_unlinked` and a Connect link. `wordpress`: no external id, `missing_scope`,
  then the recorded link state (`link_pending`, `link_conflict`,
  `link_no_contact`, `link_forbidden`, `link_pending_approval`, and `connecting`
  while it is empty, asserted or errored). The SSO status endpoint is never
  called in `wordpress` mode.
- **A read that failed** is classified by `agend_apps_member_access_from_error()`:
  the client's own scope refusals first (a missing scope on a `/me` route reaches
  the caller as a 401 after the unattended retry), then 404 as `no_member_record`,
  401 as `session_expired`, 429 as `busy` with a wait, anything else
  `gateway_error`.
- **What a member may be told.** `agend_apps_member_access_message()` gives a
  title and one plain sentence chosen only from the state and action, never the
  reason. `detail` is plain text for administrators and is empty unless the
  viewer can `manage_options`.

## Member summary

The **Agend Member Summary** surface (`member-summary`; block
`agend-apps/member-summary`, Elementor widget in Agend Elementor) is a personal
"My membership" card set for a signed-in member: a membership band (standing,
tier, renewal), CPD against the member's real target, upcoming events,
certificates and badges, and the directory listing. Each part is switchable. It
needs the `crm.contacts.browse` scope for the surface itself; each part degrades
on its own scope (`crm.memberships.browse` for the membership, `crm.tiers.browse`
for tier names).

- **Never in a cached page.** The page holds a neutral shell (heading, loading
  state) that is identical for every member, and a script,
  `assets/js/member-summary.js`. The script POSTs the page's content settings to
  `agend-apps/v1/member/summary` and places the fragment the server draws, after
  DOMPurify. The route always answers 200 with a state in the body, `no-store`
  and `Vary: Cookie`. It is a POST so no shared cache can keep it, and so the
  settings travel in a body; the route rebuilds its config from them with the
  same builder the page used and trusts none of it. A visitor who is not signed
  in gets a sign-in card the server draws, with no script and no call; the route
  gives the same card to a cached shell that reaches a signed-out visitor.
- **The cards are drawn in PHP**, by `agend_apps_records_member_summary_render_body()`,
  so the live fragment, the editor's example and the tests share one set of
  markup and one place that escapes.
- **Calls.** `agend_apps_member_summary_fetch()` sends the reads together
  through `get_cached_many()` with a lifetime of 0, so nothing about the member
  is stored past the request: connected profile (CPD, events, certificates,
  badges, directory, first name), entitlements and memberships (standing, tier,
  renewal, `via_seat`), and tiers read anonymously so one shared copy serves the
  whole site. That is three calls warm and four cold; one if only the profile
  parts are on; none for a part switched off or ruled out by the key's scopes.
- **Protecting the site key.** A member may start six fetches a minute
  (`agend_apps_member_summary_fetches_per_minute`), and a fetch is held back
  when the key's last recorded `X-RateLimit-Remaining` is below 15
  (`agend_apps_member_summary_min_headroom`). A request with no bearer costs
  nothing and is not counted, so connecting polls are free. The counter holds a
  number and a time, nothing about the member.
- **Honest sections.** A part is `ready`, `empty`, `unavailable`, `no_access` or
  `hidden`; an empty answer is only ever an answer. CPD draws a target only when
  Agend resolved one (an invented target is never drawn), a failed read is never
  "0 points", and a null directory block is hidden rather than "you are not
  listed" because the gateway sends null for a failed read too. An unknown
  `cpd_resolution` makes the CPD part unavailable. The profile shape is pinned by
  `tests/fixtures/member-summary-gateway.json`.
- **Links.** The member's own screens are under the account's portal home
  (`membership`, `cpd`, `events`, `certificates`, `cpd/badges`), built only when
  the account is known; an editor's Membership page wins for the membership.
  Events and the directory listing link to their pages on the site through
  `Agend_Apps_Records_Pages::detail_url()`. Each certificate links to the
  editor's Credential check page with `?agend_code=` when one is set. The
  `agend_apps_member_summary_links` filter changes any of them.
- **States.** Signed out, loading, connecting (polled at 3, 3, 5, 5, 7 and 7
  seconds, then one more ask that says it has waited and offers a retry), sign in
  again, connect my account, check your email, contact us, no membership found,
  busy and unavailable. Wording for a member never names a scope, mode or
  reason. Administrators see the reason in a note that says only they see it.
- **Editor.** The block and the Elementor widget show a clearly labelled example
  of an imaginary member, from the same markup, with only the parts the editor
  switched on and no call. Nothing sample-shaped is ever drawn on the front end.
- **Look.** The Learning Pathways family: borders not shadows, the heading colour
  as the one deep band, the accent only a small mark, whole-row links with a
  chevron, container queries for layout, a skeleton that has the cards'
  proportions. Colours come from the site palette with `color-mix()` tints.

## My Communities

The **Agend My Communities** surface (`loop-my-communities`; block
`agend-apps/loop-my-communities`, Elementor widget `agend-loop-my-communities` in
Agend Elementor) is a page for a signed-in member that lists the communities
(Agend Loop channels) they belong to. Each has an **Access community** button
that signs the member in to Loop by single sign-on and lands them in that
channel. It replaces having only the yes or no "Is in an active Loop channel"
check above, which stays as it is.

**It needs an Agend change.** The list comes from the existing
`GET /v1/loop/integration/members/channels` route asked with `include=channels`.
A gateway that has not shipped that option ignores it and answers without a
`channels` key; the surface then shows its "not available" state and never an
empty list or an error page, so it is safe to install first.

- **The contract.** Same path, scope (`loop.memberships.read`) and site-key-only
  rule as the membership check. The request is
  `GET /v1/loop/integration/members/channels?external_source=..&external_id=..&include=channels`,
  sent by `agend_apps_loop_get_member_channel_list()` in
  `includes/api/loop-memberships.php`. With `include=channels`, `data` also has
  `channels`: the member's active (not archived, not direct message) channels in
  the organisation, by name, each `{ id, name, slug, description, channel_type,
  unique_id }` (`channel_type` is `channel`, `committee`, `space` or `feed`).
  `resolved: false` means Agend has no user for the pair and is shown as an empty
  list. The member's bearer is never sent: the function forces `unattended` after
  the `agend_apps_loop_get_member_channel_list_args` filter runs, so a filter
  cannot restore it. `agend_apps_loop_get_member_channel_list_response` filters
  the decoded answer.
- **The service.** `Agend_Apps_Loop_My_Communities::for_current_user()` returns a
  state and a normalised list (`id`, `name`, `description`, `channel_type`,
  `access_url`). States: `signed_out`; `no_contact` (no membership number);
  `refused` (the key lacks the scope, or Agend answered `INSUFFICIENT_SCOPES`,
  `APP_NOT_ALLOWED` or `SOURCE_NOT_ALLOWED`); `unavailable` (any other gateway
  error, or no `channels` key); `ok`. A channel entry with no id, name or slug is
  skipped. Types can be left out with the
  `agend_apps_loop_my_communities_excluded_types` filter (default: none, every
  type Agend returns is shown).
- **Caching.** Per member and contact pair, in a transient. A good answer is kept
  five minutes (Loop sends no membership webhooks, so a change shows within
  that), a read that failed 30 seconds, and a refusal five minutes. Only the
  channel facts are cached; the access links are built on each read, so a
  settings change applies at once.
- **Access links.** `{Agend host}/sso/{account slug}/loop-channel/{channel slug}`,
  with `?idp={connection slug}` when set. The Agend host is the configured
  gateway root (`Agend_Apps_Settings::get_root_url()`, so staging and custom
  environments follow), changeable with the `agend_apps_loop_sso_base_url`
  filter. The first path segment is the Agend **account** slug, the existing
  `agend_apps_account_slug` option (Settings > Agend Apps > Identity). The only
  new setting is the optional connection slug, option
  `agend_apps_community_sso_connection`, under Settings > Agend Apps > Community
  ("Single sign-on connection for My Communities"); empty lets Agend choose. The
  `agend_apps_loop_channel_access_url( $url, $channel, $user_id )` filter has the
  last word on each link. Without the account slug, channels show with no button,
  and only administrators see a note saying why.
- **Never in a cached page.** Like the member summary, the page holds a neutral
  shell and a script, `assets/js/loop-my-communities.js`. The script POSTs the
  page's content settings to `agend-apps/v1/member/communities`, with the
  `X-WP-Nonce` header, and places the fragment the server draws, after DOMPurify.
  The route needs a signed-in member (its permission callback; WordPress ignores
  a session without a valid nonce), answers 200 with a state in the body for every
  ordinary outcome, is `no-store` with `Vary: Cookie`, and takes the member from
  the session alone. A visitor who is not signed in gets a sign-in card drawn on
  the server, with no script and no call. Surface gate: needs
  `loop.memberships.read`.
- **States a member sees.** Signed out (sign-in card), loading, a list of cards
  (name, description if shown, an Access community button that opens in a new tab
  with `rel="noopener noreferrer"`), "You are not in any communities yet.", and a
  "not available right now" notice for `unavailable` and `refused`. Members are
  never told why; administrators see the reason in a note that says only they see
  it.
- **Editable words.** Heading, button, empty, not available, signed out message
  and sign in button are block attributes and widget controls, with colours and
  the card corner. The editor shows a labelled example and makes no call.

## Loop channel membership condition

"Is in an active Loop channel" shows a menu item, or any other content, only
to members who have been added to a Loop channel. It suits an association
piloting Loop with a few invite-only channels: members outside the pilot never
see a "Community" link to a space they cannot use.

- **If Menu**: on a menu item, Visibility > Show if > "Is in an active Loop
  channel" (group "Agend Loop").
- **Content Personalisation (ESAC)**: the "Agend Loop" condition set, for
  segments and display rules. A segment built on it is also offered to If Menu.

Agend is the authority. The site asks
`GET /v1/loop/integration/members/channels` with its own key, naming the
member by contact pair (`external_source` and `external_id`), and passes when
Agend says they belong to at least one channel that is neither archived nor a
direct message. The member's bearer is never sent, so it does not matter
whether they have ever signed in through this site's SSO. The functions are
`Agend_Apps_Loop_Channel_Membership::status()` (true, false or a `WP_Error`)
and `in_active_channel()` (any error reads as false).

The answer is cached per member and contact pair for five minutes. Loop sends
no membership webhooks, so a member added to or removed from a channel sees
the link change within that time. A failed read is remembered for 30 seconds,
and a site that cannot check at all for five minutes.

Requirements, without which the condition never passes:

- The site's key holds `loop.memberships.read` and has `loop` in its apps. A
  key known to lack the scope offers neither condition, so an editor cannot
  pick a rule that never passes.
- The key's allowed contact sources list this site's contact source. That is
  the `agend_apps_jobs_contact_source` option or filter, `upbeat-contacts`
  unless set; Jobs and Loop share it. Otherwise Agend answers
  `SOURCE_NOT_ALLOWED` and the condition never passes.
- The member has an external id (on an Upbeat site, a membership number).

A member Agend cannot match to a user yet, usually one who has never signed
in to any Agend app, is answered "no" until they sign in and staff add them
to a channel. Agend matches them through the contact holding the pair, or,
for `upbeat-contacts`, through a sign-in on an SSO connection that treats the
NameID as the Upbeat member number. Never by email.

## Directory map

The location search, the Nearest sort, the List / Map switch and the Agend Map
surface (`directory-map`, an Elementor widget and a block) are described for
authors in the Agend Elementor README. The pieces here:

- **Proxy routes**: `GET /agend-apps/v1/directory/markers` (the search filters
  plus `limit` up to 2000, `bbox`, `projection` and `ids`),
  `/directory/geocode?q=` and `/directory/map-settings`, wrapping the gateway
  endpoints of the same names in `includes/api/directory-map.php`.
  `/directory/search` also accepts `bbox`. `projection` is forwarded only as
  `points` or `markers`, and `ids` only as 1 to 100 comma-separated UUIDs;
  any other value of either is dropped. Gateway statuses pass through (403
  without the geocoding feature, 404 for no match, 503 while the geocoder is
  down), so the browser can tell them apart.
- **Place search limit**: `/directory/geocode` is public and spends the site's
  key, so each visitor gets 10 searches in a 60-second window that starts at
  their first search (`agend_apps_directory_geocode_throttle()`). Searches
  served from the WordPress cache count too. The 11th is answered 429
  `agend_apps_geocode_rate_limited` before any gateway call, with
  `Retry-After` and `Cache-Control: no-store`, and the Location filter shows
  it as "Place search is busy". The visitor is `REMOTE_ADDR` alone, never a
  forwarded header or the `agend_apps_visitor_ip` filter, because a client
  can vary those to escape the limit. An IPv6 address counts against its /64,
  and an IPv4-mapped address counts as its IPv4 address. The counter's
  transient key is `wp_hash()` of that bucket, so no address is stored.
  Concurrent requests can overshoot by the number in flight, because
  transients have no atomic increment.
- **Points first**: the map asks for `projection=points` (each listing's id,
  name and coordinates) with no `limit`, so the gateway's points cap of
  20,000 applies, and draws every pin. A pin's details are the listing's map
  marker, requested with `ids` and the same filters when the pin is opened and
  kept until the next points response. When the points `total` is at or under
  the "Preload pin details for up to" setting (stored as `marker_limit`), one
  request with `limit` set to that threshold preloads every pin's details
  after the pins are drawn; a pin missing from it, or a failed preload, falls
  back to loading on open. A gateway that ignores `projection` answers with
  map markers, which the map draws with their details as before. With "Group
  nearby pins" off, more than 2,000 pins (`UNGROUPED_PIN_LIMIT`) are grouped
  anyway.
- **Coordinate rounding**: `agend_apps_directory_round_coordinates()` rounds
  `lat`/`lng` to 3 decimals (about 110 m), `radius` to 1 and `bbox` edges to 4
  before a search or markers request, so near-identical searches share one
  cached response instead of writing a transient each.
- **Catalogue contract**: the directory catalogue publishes
  `window.agendCatalogues.listing` (`state`, `params()`, `lastParams`,
  `reload()`, `hrefFor( slug )`, `open( slug )`, `view`) and dispatches
  `agend:directory-results` (`detail.params`, the query it just answered) and
  `agend:directory-view` (`detail.view`, `'list'` or `'map'`) on `document`.
  `assets/js/directory-map.js` is the only consumer today; anything else that
  needs to follow a catalogue can use the same events. The state keys are
  `near` (`{lat, lng, radius, label}`), `bbox` (`"north,south,east,west"`) and
  `view`; `query.php` builds the same query from them for the server-rendered
  first page. `state.view` is empty until a List / Map switch sets it, so the
  switch's "Starts on" setting decides the first view (before 1.38.1 the state
  started as `'list'` and "Starts on: Map" was ignored). The published `view`
  still starts as `'list'`.
- **Map assets**: Leaflet 1.9.4 and leaflet.markercluster 1.5.3 are vendored
  under `assets/js/vendor/` (licences alongside) and registered as
  `agend-apps-records-leaflet` and `agend-apps-records-leaflet-markercluster`.
  The root `.gitignore` ignores `vendor/`, so files there are added with
  `git add -f`.
- **Opening a profile**: with a listing detail template set, catalogue cards
  and map pins navigate to the server-rendered profile instead of drawing the
  built-in detail in place (`agend_apps_records_directory_catalogue_ssr_detail()`).
  `includes/records/speculation.php` adds a speculation rule that prefetches
  Agend detail links (`a.agend-card-link`, built-in cards, map pin links) as
  soon as the pointer rests on one ("moderate" eagerness); the
  `agend_apps_records_detail_link_selector` filter changes or empties the
  selector. A detail template fetches reviews only if it has a reviews
  panel, and a signed-in member's profile views are cached per member.
- **Tiles**: `agend_apps_records_directory_map_tiles()` uses CARTO's light
  basemap with the key in the `agend_apps_map_carto_key` option (Settings >
  Agend Widgets > Maps), double-resolution (`{r}`) on a high-density screen,
  otherwise OpenStreetMap's own tiles. Both zoom to 19, but CARTO serves
  keyed tiles only to zoom 18 (`maxNativeZoom`), so at 19 the map enlarges
  zoom 18 tiles. The `agend_apps_records_directory_map_tiles` filter swaps
  in another provider; its `maxNativeZoom` defaults to its `maxZoom`.
  OpenStreetMap's tile servers are for light use only, so a live site needs
  a CARTO key.
- **Attribution**: the map drops Leaflet's own credit (and its flag) and
  keeps the tile layer's attribution, restyled small, then appends
  "Locations: Amazon Location Service" for the pins' coordinates. The credit
  is added after the `agend_apps_records_directory_map_tiles` filter, so a
  site that swaps its tiles keeps it. Every credit is a licence requirement
  of the map data: the OpenStreetMap credit, CARTO's with a key, and
  Amazon's. Restyle them, never hide them. On a narrow map the credits wrap
  short of the scale bar.
- **Place search credit**: when the Location filter draws its place box, it
  also draws "Place search © OpenStreetMap contributors" beneath it
  (`agend_apps_records_render_filter_place_search_credit()`), because the
  gateway answers place searches from OpenStreetMap's Nominatim. The credit
  is hidden together with the place box.
- **Gestures**: with "Zoom with the mouse wheel" off (the default) the map
  uses Google Maps' cooperative gestures. A plain wheel scrolls the page and
  shows "Use Ctrl + scroll to zoom the map" (Command on a Mac); Ctrl or
  Command + wheel, and a trackpad pinch, zoom. On a coarse-pointer device
  (a phone or tablet) one finger scrolls the page and shows "Use two fingers
  to move the map", and two fingers pan and pinch; once the visitor presses
  with a mouse or trackpad there, it drags the map as on a desktop. A wheel
  over a popup or a map button reaches it and never zooms the map. A
  full-screen map takes every gesture, as it has no page behind it. Resizing
  the map (full screen, a reflowing column) never counts as the visitor
  moving it, so "Update results as the map moves" ignores it.
- **Buttons and directions**: a full-screen button (the browser's Fullscreen
  API where it has one for an element; otherwise, as on an iPhone, the map is
  moved to the end of `<body>` and fixed over the page, so a transformed or
  stacking ancestor cannot trap it, and put back on exit; one set of document
  listeners serves every map), a My location button (moves the map to the visitor's
  position; it is not a location search), and a "Get directions" link on each
  pin's details. Each has its own setting, on by default. The directions link
  is Google Maps unless the
  `agend_apps_records_directory_map_directions_url` filter returns another
  https URL template with `{lat}` and `{lng}`.

## Resources

The three **Agend Resources** surfaces (`resources-collections`, `resources-search`
and `resources-ask`; blocks `agend-apps/resources-*`, Elementor widgets in Agend
Elementor) put the connected account's Atlas library on a page. They need the
`atlas.collections.browse`, `atlas.pages.search` and `atlas.questions.create`
scopes respectively, and draw nothing for a visitor (a disabled box for an
editor) without them. They share the `agend-apps-records-resources` stylesheet
and each has its own script, so a page loads only the surfaces it places.

What each one decides, and why:

- **One page for everyone.** Each renderer draws the same markup for a visitor
  and a signed-in member and makes no gateway call for anything a member sees,
  so a full-page cache can hold it. A script decides who is signed in from
  `window.agendApps.signedIn`, which the page header sets for any signed-in
  WordPress user in every member sign-in mode (`window.agendApps.loggedIn` is
  false for every `wordpress` and `sso` member, so it is not used), and adds the
  member's part through the routes below. Whether that user is a member Atlas
  knows is the route's answer, from the member access state: a signed-in user
  with no member gets a 403 `agend_apps_resources_no_member` carrying the access
  `state`, a plain `title` and `message`, and `retry_after`, so a member whose
  link is still being made after a first sign-in is told to wait, not to sign in
  again. Like the nonce beside it, `signedIn` is written for whoever the page is
  built for, so a page a signed-in user receives is not one a shared cache may
  serve to others.
- **Collections** publish only what an editor picked by hand. `GET /atlas/collections`
  carries no visibility (it lists every collection, whoever it is for), so it is
  read for the editor's picker and to look up the chosen ones, and the item
  count and dates are dropped before anything is drawn. A card has no link (a
  collection has no page of its own). A member's own collections come from
  `GET /atlas/me/collections` through `GET /agend-apps/v1/resources/collections/mine`,
  which returns the same card markup drawn on the server, `no-store`; their
  descriptions come from the shared list, matched by id, because the member's
  list has none. Source documents are not part of v1: nothing can open one.
- **Search** is a plain GET form to Atlas's public search page
  (`agend_apps_atlas_public_search_url()`), which runs a keyword search and
  costs nothing. A signed-in member's script searches through
  `GET /agend-apps/v1/resources/search` with their own token and view
  (never cached). Visitors get live results only when the editor chose "Results
  as they type": a key-only gateway search embeds every query on the
  association's allowance. The route then answers a visitor only when they send
  the proof such a page carries (`agend_apps_records_resources_visitor_token()`,
  derived from the site's own secret and stable, so a cached page keeps working),
  and a site can switch it off everywhere with the
  `agend_apps_resources_visitor_search_enabled` filter. A visitor's answers are
  held per normalised query in the shared cache (`atlas_search`).
- **Ask** is for signed-in members only, through `POST /atlas/me/ask` (metered to
  the verified member). An open box would let anyone spend the account's one
  monthly pool and, once it ran out, take Ask from members too. The route
  answers `answer`, `refusal`, `degraded` or `not_entitled`; the plan and the
  reason are never passed on. What the site has learned is kept in the option
  `agend_apps_atlas_ask_state` (`agend_apps_atlas_ask_state()`): a not-entitled
  verdict is believed for six hours, an answering one for one hour, an outage
  says nothing. While it is not entitled the surface draws nothing for visitors
  and members and a note for an editor, and the route answers `not_entitled`
  without calling the gateway. `agend_apps_atlas_check_ask()` asks one fixed
  question as the site, for an admin button that has not been built yet.
- **Links into Atlas** (`agend_apps_atlas_page_link()`): a page a visitor found
  links straight to Atlas's public reader (`{atlas}/read/{account}/{page id}`).
  A page only a member can see links through `agend_apps_account_link_initiate_url_to()`
  when this site is the identity provider (`wordpress` sign-in mode); on any other
  mode there is no link (a direct one is a not-found page until Atlas has a
  session) and the title is listed with one "Sign in to Atlas to read" note. A
  source document has no reader and is listed without a link.
- **Where Atlas is.** `agend_apps_atlas_app_url()` is `agend_apps_app_url( 'atlas' )`,
  the one function that finds every Agend app (see "Where an Agend app lives"): the `agend_apps_atlas_url` option, else the API root with a
  leading `api.` swapped for `atlas.` (and the local gateway port 3072 for 3066),
  then the `agend_apps_app_url` filter.

Limits, all before any gateway call, in `includes/resources-throttle.php`. The
counting is the shared public throttle in `includes/public-throttle.php`, the
same one the credential check uses (`REMOTE_ADDR` only, or the address a site
behind a trusted proxy returns from `agend_apps_visitor_ip`; IPv6 by its /64; a
salted hash for the transient key, so no address or user id is stored); the
Resources file keeps its own numbers, scopes and filter. Every number is
filterable with `agend_apps_resources_throttle_limit`. A signed-in user who is
not a member is held to the member limit too, because working out why they are
not one can ask Agend:

| Limit | Default |
| :-- | :-- |
| Visitor searches per address | 10 a minute |
| A member's searches or collection loads | 30 a minute |
| A member's questions | 3 every 10 minutes |
| Questions for the whole site | 30 a day |
| Uncached gateway calls from all of these together | 20 a minute |

A refusal is a 429 with `Retry-After` and `Cache-Control: no-store`. Every proxy
gateway call sets `isolated_rate_limit`, so the gateway's own refusal of one
visitor does not stop the other widgets on the site. Transients have no atomic
increment, so a burst can overshoot a limit by the requests in flight; the
site-wide cap bounds the damage.

Not included: documents, a public collections list (the gateway has no visibility
filter yet), anonymous Ask, and the admin button for `agend_apps_atlas_check_ask()`.

## Learning pathways

The **Agend Learning Pathways** surface (`learning-paths`; block
`agend-apps/learning-paths`, Elementor widget in Agend Elementor) lists the
connected account's published LMS learning pathways, each with its courses in
order. The editor-facing name is "Learning Pathways", as in the Agend LMS app;
the slugs, block name, widget name, functions and CSS classes keep `learning-paths`. It needs the `lms.paths.browse` scope and, like every surface, draws
nothing for a visitor (and a disabled box for an editor) without it. Paths are
public catalogue content: nothing about it needs a signed-in visitor, so it
works the same in every member sign-in mode.

- **Server-rendered, no script.** `agend_apps_records_render_learning_paths()`
  in `includes/records/render/learning-paths.php` draws the whole list, so the
  content is in the page for visitors and search engines and the browser makes
  no request. The only front-end asset is the `agend-apps-records-learning-paths`
  stylesheet. This differs from the catalogues on purpose: they filter, page and
  open a detail view in the browser, and this has nothing to do there.
- **Reads.** "All published paths" is one `agend_apps_lms_get_paths()` call
  (`limit` is the "Number of pathways" setting, newest first). "Only the pathways I
  choose" calls neither the list nor a page of it: each chosen id is read for
  itself through `agend_apps_lms_get_paths_by_id()`, so a path past the first
  page is found, and they are shown in the order chosen. The course list needs
  one more read per path (the list does not carry courses); those are sent
  together and each is cached under the entry `agend_apps_lms_get_path()` uses,
  so the page waits for the slowest rather than the sum. Switching "Show the
  course list" off drops those reads.
- **Anonymous reads.** The surface reads as an anonymous visitor would
  (`$anonymous = true` on the three wrappers). A path is the same for every
  viewer, and a read that carries a member's token is never shared (see
  "Caching and identity"): on a site whose visitors are mostly signed in that
  would be a live gateway call per path on every page view. The default of both
  wrappers is unchanged for their existing callers (the REST proxy).
- **What counts as a path.** A path the gateway marks unpublished is left out,
  including a chosen one unpublished since it was picked (the gateway answers a
  single read for any path it owns). A course with no title is left out. A path
  whose course list could not be read still shows, without one; the surface only
  says "Unable to load learning pathways." when no path could be read at all.
- **Course links.** A course links to its page on the Courses page set under
  Settings > Agend Widgets > Catalogue Pages (`{page}/course/{slug}/`, or the
  `?agend_course=` form without pretty permalinks), through
  `Agend_Apps_Records_Pages::detail_url()`, so the `agend_apps_records_detail_url`
  filter applies. With no Courses page set the courses are listed without
  links: the page the surface sits on is not a courses catalogue, so it has
  nowhere to send a visitor. "Open course links in a new tab" adds
  `target="_blank" rel="noopener"` and a screen reader note.
- **Empty and failed.** "Message when there are no paths" is the author's
  wording; "Hide the widget when there are no paths" draws nothing at all
  instead. A failed read always says so, hidden or not, and is not mistaken for
  an empty list. The surface draws nothing inside a card or detail template,
  where it would be fetched once per card.
- **Layout and look.** Each path is a card: a header in the heading colour (the
  difficulty level, title, hours and course count, description) and the courses
  as a numbered stepper, with a quiet connector between the steps when the path
  is sequential (the "complete in order" note is kept as text too). All markers
  look the same: an optional course says "Optional" in words only, because solid
  versus outline markers are kept for done versus not started once member
  progress is shown. A course row
  is one whole-row link whose text is the course title. "Columns" is the most
  columns across: a card is never narrower than 20rem, and one path, or fewer
  paths than columns, takes the full width. A wide card (about 42rem or more,
  by the card's own width, not the screen's) puts the header beside the steps;
  "Card layout: Always stacked" keeps the header above them. "Columns (Mobile)"
  (1 or 2, default 1, as in the courses catalogue) sets the columns on a phone;
  two across tightens the card and drops the chevrons. There is no
  box-shadow, because the Agend theme sets `box-shadow: none !important`
  everywhere; the stylesheet also cancels that theme's ID-level `li + li` top
  margin on its own lists.
- **Colours.** Heading, body and accent, resolved as the catalogues resolve
  them (`inherit_colours`, the theme palette and the
  `agend_apps_records_site_palette` filter). Every other colour in the
  stylesheet is derived from those three with `color-mix()` (header, lines,
  step markers, hover), with plain fallbacks for a browser without it. The
  header uses the heading colour with white text, so the heading colour must be
  one that reads on white, as it must for the titles anyway.
- **Not included.** A path detail page, enrolment and progress (the member
  routes are not part of the public display), and card templates (the template
  system's record types are events, courses and listings).

## Community (Agend Loop)

Three surfaces show the association's Agend Loop community on the website:
**Community announcements** (`community-announcements`), **Community channels**
(`community-channels`) and **Community popular posts** (`community-feed`). Each is
a block (`agend-apps/community-*`) and an Elementor widget (`agend-community-*`,
in Agend Elementor), drawn on the server with no script and one shared stylesheet,
`agend-apps-records-community`. Announcements and popular posts need
`loop.activity.read` and `loop.channels.browse`; channels needs
`loop.channels.browse`. The surface gate applies as for every surface.

**Loop "public" is not public to the internet.** A public Loop channel is visible
to every member of the association. Showing its posts to anonymous visitors is a
decision the association makes, so the site keeps a list of the channels it
publishes and everything else is held to it.

- **The allowed list.** Option `agend_apps_community_channels` (channel ids), set
  under Settings > Agend Apps > Community (administrators only), default empty,
  which publishes nothing. A widget's "Channels to show" can only choose from it.
  Public channels and feeds are offered; committees, private channels, direct
  messages, archived channels and any channel type added later are never listed
  and are dropped even if their id is saved. An id that no longer resolves is
  dropped silently.
- **Read wrappers** are in `includes/api/loop-public.php`, separate from the
  member reads: `agend_apps_loop_get_channels()`,
  `agend_apps_loop_get_public_announcements()` and
  `agend_apps_loop_get_public_activity()`. They fail closed: they return only the
  allowed channels and their posts (nothing, with no gateway call, while the list
  is empty), always as an anonymous visitor, so a signed-in member's page is the
  same markup and carries no token. They return a normalised shape, not the
  gateway response, and the author id and the post HTML are dropped before
  anything is stored. Mentions (`@[uuid]` and `@handle`) become "a member".
  Names written in the prose of a post cannot be found, which is why the allowed
  list is the consent step and the settings page says so.
- **What counts as a post.** A titled post has a post type (announcement, update,
  discussion, question, event or poll). Chat messages and plain feed posts are
  untitled and never appear unless "Include chat messages" is switched on for the
  newest-first list. System messages ("Members joined the channel." and the five
  like it) and posts written by the workflow bot or the shared system user are
  dropped in every case. Loop messages have no title field: the title is the first
  heading, else the first sentence, and excerpts are plain text with no markdown,
  links or web addresses.
- **Popular** follows Loop's own Trending sidebar rule on the data the gateway
  gives: a titled post that is featured, or has at least "Replies needed" replies
  (default 5), featured first, then most replies, then newest. A list is never
  padded with ordinary posts, so there can be fewer than the count. There are no
  view counts, so nothing is ranked by activity and the word "trending" is not
  used. "Newest first" is the other order.
- **Authors** are off by default. "Show the author" has five modes (none,
  initials, first name, first name and last initial, full name), applied to the
  display name from Loop ("ben.thompson" is written "Ben Thompson"; an email
  address is cut before the @). Profile photos are a separate switch, off, and
  only offered once an author is shown; a member with no photo gets their
  initials in a circle. Photo addresses must be http(s) and are sent with
  `referrerpolicy="no-referrer"`. Whether photo addresses load without a Loop
  session has not been checked on staging, so treat the switch as unproven until
  it has.
- **Caching.** Normalised results are stored per read under the cache keys
  `loop_channels` (300 s), `loop_public_announcements` and `loop_public_activity`
  (120 s), editable on the Cache tab, with the allowed list's fingerprint in the
  key, so taking a channel off the list stops it being served at once. A second
  copy is kept for 24 hours and served if the gateway fails or the site's ceiling
  is reached (this is the stale-if-error helper, used by these wrappers only).
  Loop sends no event when a post is removed, so "Clear community content" next to
  the allowed list drops both copies. The ceiling is the
  `agend_apps_community_call_ceiling` filter (default 20 uncached Loop calls a
  minute, shared by all three surfaces); a refresh of every surface is at most 8
  calls (the channel list, announcements, and up to
  `AGEND_APPS_COMMUNITY_MAX_CHANNEL_READS` = 6 channels read one by one so a
  chatty channel cannot crowd the others out of one 100 post window). The raw
  response is never stored, and the post paths are kept out of the API log.
- **Links** go to the channel, never to a post: Loop cannot open one. "The channel
  in your community" is the platform's pretty sign-in link
  (`{api root}/sso/{account}/loop-channel/{channel}`) when this site is the
  identity provider (WordPress sign-in mode), and the channel's own address
  (`{loop}/home/{account}/loop/{channel}`) in any other mode, where Loop shows its
  own sign-in. Both are fixed per channel, so the page stays cacheable. "One page
  I choose" sends every item to one address and "Nowhere" removes the links. The
  closing "Open the community" link goes to the editor's address, else the Loop
  home. The Loop address is `agend_apps_community_loop_url()`, which is
  `agend_apps_app_url( 'loop' )` (see "Where an Agend app lives").
- **States.** Nothing to show: the author's message, or nothing (hide), and the
  community link stays. Could not load: always says so, hidden or not. Nothing
  allowed yet: a visitor gets the ordinary empty state; an editor (Elementor
  canvas, or the block editor's notice) is told where to allow channels.
- **Filters.** `agend_apps_community_exclude_post` (hide a post; the option
  `agend_apps_community_hidden_posts` holds ids and has no screen),
  `agend_apps_community_scrub_mentions`, `agend_apps_community_call_ceiling`,
  `agend_apps_app_url`.

## Where an Agend app lives

A link that takes a person into Loop or Atlas needs that app's address, which the
gateway does not report. `agend_apps_app_url( $app )` (`includes/app-urls.php`)
finds it the same way for every app, and `agend_apps_community_loop_url()` and
`agend_apps_atlas_app_url()` are one line each over it:

1. The app's option, if it is a web address: `agend_apps_loop_url` or
   `agend_apps_atlas_url`. A value that is not `http` or `https` is ignored.
2. Otherwise the address derived from the API root: a leading `api.` becomes
   `loop.` or `atlas.` (`https://api.agend.com.au` gives `https://loop.agend.com.au`),
   and the local gateway on port 3072 becomes the app's own port (Loop 3063,
   Atlas 3066). A host with neither form gives '' rather than a guess. The portal
   address is not used, because it can be an association's own domain while the
   apps stay on the platform.
3. Then the `agend_apps_app_url` filter has the last word, with the address and
   the app name (`loop` or `atlas`).

A new app is one line in `agend_apps_app_directory()`.

## Directory search, filter shortcuts and count

Three surfaces that sit beside a Directory Catalogue instead of inside its
filter template: `directory-search` (Agend Directory Search),
`filter-shortcuts` (Agend Filter Shortcuts) and `directory-count` (Agend
Directory Count). Each has a schema, a renderer in `includes/records/render/`
and a script and stylesheet registered as `agend-apps-records-<surface>`. They
are gated on `directory.listings.search`. They ship as Elementor widgets; no
compiled block exists for them yet, so `AGEND_APPS_RECORDS_BLOCK_SURFACES` does
not list them.

**On a page with a catalogue** the scripts drive it through
`window.agendCatalogues.listing.apply( changes )`, where `changes` is
`{ search, near, lists: { <state key>: [values] }, custom: { <field key>: [values] } }`.
It writes the state, redraws the filter controls from it (as Clear all does) and
searches again. Widgets learn of the catalogue from the `agend:directory-ready`
event and follow it through `agend:directory-results`, so Clear all, a restored
search link or a filter change shows in the search box and the active tile.

**On a page without one** the search box and the tiles send the visitor to the
dedicated Directory page (or the widget's own page setting) with a search link
(`q`, `near`, `radius`, `address`, `cf_<key>`, `category_ids`, `state`, `city`).
The destination catalogue reads a parameter only when its filter template holds
a matching filter (Search, Location, the custom field, and so on). A device
position carried to another page is rounded to two decimals, because the
address is shareable. Without script the search box is a GET form carrying `q`
and each dropdown's parameter, and each tile is a plain link.

The search box's **Dropdown fields** setting adds one dropdown per row between
the keyword and location fields, each for one directory filter (a custom field
by key, category, state or city) with every value the directory holds. Search
sends the dropdowns' choices with the keyword and place. A dropdown shows the
catalogue's value when it holds exactly one, and its first option ("All
professions") otherwise; choosing that option clears the filter, but leaves
alone several values a checkbox filter chose. A row with nothing to offer is
not drawn. Rows resolve their filter and values through the Filter Shortcuts
functions, so the two widgets list the same values.

Filter Shortcuts "all values" and the search box's dropdowns read the directory
facets (or categories) on the server. A signed-in visitor's custom field values
depend on their entitlements, so for them the page leaves those to the browser.

Directory Count reads the total from the pagination meta of a one-listing
directory search, so it is cached like any search.

## Agend Field text case

The Agend Field `text_case` setting ("Title case for all-capital values")
changes a text or list value only when it contains no lower case letter:
`MELBOURNE` becomes `Melbourne`, `Mount Eliza VIC` is left alone. Initialisms
inside an all-capital value ("NSW") become "Nsw". Cards drawn by the catalogue
script come from the same server renderer, so there is no client-side copy of
the rule.

## Block editor surface

The block editor is the primary target for new surface work. Elementor is
supported at parity, not led.

`includes/records/blocks.php` registers one block per surface, listed in
`AGEND_APPS_RECORDS_BLOCK_SURFACES` (inserter order): `events-catalogue`,
`courses-catalogue`, `learning-paths`, `resources-collections`,
`resources-search`, `resources-ask`, `jobs-catalogue`,
`community-announcements`, `community-channels`, `community-feed`,
`directory-catalogue`, `directory-map`, `memberships-catalogue`, `member-login`,
`header-auth`, `account-link`, `credential-check`, `member-summary`,
`export-reports` and `filter`, all namespaced `agend-apps/`, followed by the
record blocks (`record-field`, `record-pills`, `record-image`, `record-link` and
`record-block`) used inside a card or detail template. Every block is a thin adapter over the two seams
above: its attributes are derived from the surface schema
(`agend_apps_records_block_attributes()`), and its render callback is the
surface's core renderer, fed the attributes converted to Elementor-shaped
settings (`agend_apps_records_settings_from_attributes()`). Every block
registers under the "Agend" inserter category (`block_categories_all`).

`member-login` is the one surface that does not allow several instances per
page: two sign-in forms is not a real layout, and its script binds one session
status per page. `header-auth` and `account-link` look similar but do allow
several, because their scripts bind per element rather than per page, so a
header and a mobile menu can each carry one.

Agend Apps Shop registers its own cart blocks the same way, from its own build
directory, by calling `agend_apps_records_register_surface_blocks()`. Core does
not know those surfaces exist: the schema and renderer lookups either side of
that call are global function-name lookups, so a sibling plugin owns its
surfaces end to end.

**A surface setting is declared in the schema or it does not exist.** A widget
or block may not register its own control for a setting the renderer reads;
the schema is the single declaration both builders read, and a setting living
in only one builder is the class of defect this seam exists to prevent.

The block inspector fetches the schema from
`GET /agend-apps/v1/surfaces/<surface>/schema` (editors only, option lists
resolved) and renders it with `src/blocks/shared/schema-inspector.js`, so a
setting added to a schema appears in the block editor and in Elementor from
the same line. `SchemaInspector` takes a `tab` prop (`'content'` or `'style'`)
so an edit component can render each half of the schema in its own
`InspectorControls` slot; a `colour` field renders as `ColorPalette` from
`@wordpress/components`, sourced from the active theme's
`useSettings( 'color.palette' )`. The schema response also carries a top-level
`notices` array (empty for most surfaces; `member-login` reports the SSO-mode
warning here when credential sign-in is off), which the edit component renders
above its placeholder.

Most blocks' `index.js` registers through the one shared edit component,
`createSurfaceEdit( { surface, icon, label, instructions } )` in
`src/blocks/shared/surface-edit.js`: content sections in the default
`InspectorControls` slot, style sections in `group="styles"`, any schema
notices above a `Placeholder` standing in for the front-end render.
`instructions` is an optional `( attributes ) => string`, defaulting to the
column/pagination summary the catalogue blocks share; `member-login` supplies
its own.

### Surfaces that render nothing without context

A templated surface (`filter`, and the record surfaces used inside a card or
detail template) renders nothing on a page where it has no catalogue or record
in scope. A bare placeholder would tell a template author nothing about what
they are styling, so those blocks show the core renderer's own stand-in markup
instead, fetched through `useSurfacePreview()` in
`src/blocks/shared/surface-preview.js` from
`POST /agend-apps/v1/surfaces/<surface>/preview` (editors only).

That is a dedicated route rather than `ServerSideRender` for a specific
reason: a block's registered render callback is also the LIVE front-end path,
and `agend_apps_records_render_block()` forwards only the attributes, with no
way to say "this call is a preview". A callback that renders nothing without
context therefore cannot tell a preview request from a real page. Widening the
shared render contract so every block carried a preview flag it never uses was
rejected; one editor-only route that passes the extra opt is the smaller
change.

The route also returns a `reason` code, resolved through
`agend_apps_records_surface_render_reason()`, which finds the surface's
`agend_apps_records_<surface>_render_reason()` companion beside its renderer.
Those companions return a stable code, never translated copy, so the
conditions behind an editor notice live with the render they belong to while
each editor owns its own wording. Per-instance reasons cannot go through
`agend_apps_records_block_surface_notices()`, which is keyed by surface id
alone and never sees a block's attributes; that function is for
account-wide states such as SSO mode.

Source lives in `src/blocks/<surface>/`; the compiled block directory in
`build/blocks/<surface>/` is COMMITTED because deployment copies files without a
build step. After changing anything under `src/`, run `npm run build` at the
repo root and commit the output; the `Block build matches source` CI job fails
when the committed output is stale. `npm start` watches during development.

`BlockSurfaceTest` proves each block left at its defaults renders exactly what
its Elementor widget renders at its control defaults.

## Block card and detail templates

A card, detail or filters template can be authored in the block editor as well
as in Elementor.

### Authoring one

1. Go to Appearance > Patterns (Site Editor > Patterns on a block theme) and
   create a pattern. It must be a SYNCED pattern: an unsynced one is copied
   into the page and leaves no post to address.
2. Build it from the Agend blocks in the "Agend" inserter category: Agend
   Field, Agend Image, Agend Pills, Agend Link / Button and Agend Panel for a
   card or detail template, or Agend Filter for a filters template. These are
   the same surfaces as the Elementor widgets of the same names, so
   `agend-elementor/README.md`'s table of what each one does applies
   unchanged.
3. Publish it. Saving is what tags it: the content is parsed for Agend record
   blocks, and the record type they imply is recorded in postmeta. A pattern
   with no Agend record block in it is not tagged and will not appear in a
   template picker.
4. Point a catalogue at it: the Card Template, Detail Template and Filters
   Template pickers on any Agend catalogue block or widget list every tagged
   pattern alongside any Elementor saved templates. When both builders are
   registered, each title is suffixed with its builder so two identically
   named templates can be told apart.

There is no record-type control to set, exactly as in Elementor: the field or
panel each block is set to names its own type.

### How it works

`includes/templates/` holds the block editor's own implementation of the two
template contracts, registered on every request because the block editor is
part of WordPress:

- `Agend_Apps_Block_Template_Renderer` renders a template once per record.
- `Agend_Apps_Block_Template_Source` lists the templates a picker can offer.

A block template is a `wp_block` post, the post type behind synced patterns. It
is addressable by a bare integer post id, which the registry requires, and it
gets a real editing UI and edit-once semantics for free. Registered block
patterns have no post id at all, and `wp_template_part` needs a block theme, so
neither can serve.

That post pool holds every reusable block on the site, most of them nothing to
do with Agend, so a qualifying template is TAGGED on `save_post_wp_block`: the
content is parsed for blocks named `agend-apps/record-*`, and the record type
they imply is stored in postmeta. The picker filters on that flag rather than
inspecting content on every read, exactly as the Elementor source filters on
`_elementor_template_type`.

Two things differ from the Elementor renderer and are worth knowing:

**There is no output cache to defeat.** Elementor's renderer has to disable
Elementor's own per-document element cache for the duration of every render,
or every card after the first returns the first card's markup. WordPress has
no equivalent: `WP_Block::render()` re-invokes a dynamic block's render
callback on every call, and `core/block`'s recursion guard stores reference
ids, not output. This was checked against core source, not inferred, because
the whole per-record design rests on it. The renderer still keeps its OWN
recursion guard and depth limit, because core's guard only covers `core/block`
references and does nothing about a nested catalogue calling back into the
registry.

**CSS reaches a card by two different routes.** `ensure_styles()` runs during
the host page request and enqueues the block types' registered style handles,
so the host page carries them as ordinary `<link>` tags. `$with_css` covers
only what that structurally cannot: block-supports CSS that does not travel
inline with the markup, chiefly layout rules, which WordPress normally drains
into the page footer. A REST fragment request never fires `wp_footer`, so it
never happens there, and the renderer captures
`wp_style_engine_get_stylesheet_from_context( 'block-supports' )` after the
render instead. Capturing does not drain the store, `with_css` is only ever set
from the fragments REST controller (so the store holds this template's rules
alone), and the generated class names are content-hash-derived from a structure
identical across records, which is why `cards.php` asks for it on the first
card only. That function needs WordPress 6.1, so it is guarded and degrades by
omitting the layout CSS.

Known limitation: `page_contains_surface()` uses `has_block()`, which
substring-searches serialised content, so a surface placed inside a synced
pattern that the host page only references by id is invisible to it. That
method is advisory, so a false negative suppresses a hint and nothing more.

This subsystem is covered by unit tests against stubs. There is no integration
suite in this repo, so per-record rendering, the layout-CSS capture and the
tagging have not been exercised against a running WordPress.

## Updates

None of the Agend plugins are on WordPress.org, so updates are served from
GitHub Releases via a static manifest published on GitHub Pages at
`https://agend-systems.github.io/agend-wordpress-plugins/manifest.json`. Every
Agend plugin's main file declares
`Update URI: https://agend-systems.github.io/agend-wordpress-plugins/{slug}`,
and Core registers the WordPress 5.8+ per-hostname
`update_plugins_agend-systems.github.io` filter (`Agend_Apps_Updater`,
`includes/class-agend-apps-updater.php`) that answers it for every installed
Agend plugin, not only itself. Because Core is a dependency of every sibling
plugin, this one class covers the whole family from a single manifest fetch.
It also hooks `plugins_api` so the Dashboard's "View details" modal shows the
manifest's description and changelog.

The manifest is cached in the `agend_apps_update_manifest` site transient for
12 hours; a failed fetch is cached as a sentinel for 1 hour so a dead endpoint
does not get hit on every admin page load. Two filters tune this without
touching code:

- `agend_apps_update_manifest_url` — override the manifest URL (e.g. to point
  a staging site at a different manifest).
- `agend_apps_update_cache_ttl` — override the fresh-manifest cache TTL, in
  seconds.

**Forcing a re-check.** Clicking "Check again" on Dashboard > Updates deletes
WordPress's own `update_plugins` site transient; `Agend_Apps_Updater` listens
for that (`delete_site_transient_update_plugins`) and flushes its own cache at
the same time, so a forced check always re-fetches the manifest. Code can do
the same via `Agend_Apps_Updater::flush_cache()`.

Every Agend plugin also gets a "Check for updates" link on the Plugins screen
(next to "Visit plugin site"), for users with the `update_plugins`
capability, modelled on the equivalent link plugin-update-checker adds.
Clicking it flushes both caches, forces `wp_update_plugins()`, and redirects
back to the Plugins screen with a dismissible "Checked for Agend plugin
updates." notice.

### Theme updates

The same class serves the Agend themes. The Agend Base theme lives in its own
repository (`Agend-Systems/agend-base-theme`), which publishes a second
manifest at `https://agend-systems.github.io/agend-base-theme/manifest.json`
with a top-level `themes` map. The theme's `style.css` declares
`Update URI: https://agend-systems.github.io/agend-base-theme/agend-base`, and
Core registers `update_themes_agend-systems.github.io` to answer it. Every site
that runs an Agend theme also runs Core, so the theme carries no updater of
its own.

The theme manifest is cached separately, in the
`agend_apps_theme_update_manifest` site transient, with the same TTLs, and is
flushed when WordPress deletes its `update_themes` site transient ("Check
again" on Dashboard > Updates) or via `Agend_Apps_Updater::flush_theme_cache()`.

**Theme updates are offered, not installed.** The site shows "New version
available" for an Agend theme on the Themes screen and Dashboard > Updates, and
an admin clicks "Update now". Agend themes get no special auto-update
treatment: WordPress's own per-theme auto-update setting, and the host's
(Kinsta's "Automatic updates"), decide as they would for any theme. The theme
filter answers even when the installed theme is current (WordPress compares
the versions), so WordPress knows the theme is managed. The Plugins screen's
"Check for updates" link under any Agend plugin refreshes the Agend themes as
well, so a new release shows up straight away instead of after the 12-hour
cache.

- `agend_apps_theme_update_manifest_url` — override the theme manifest URL.

Agend Apps Core 1.46.0 briefly shipped a job that installed theme releases
itself (daily, and after a plugin update or "Check for updates"). It was
withdrawn in 1.47.0; on `init`, `Agend_Apps_Updater::clear_retired_theme_self_update()`
removes the `agend_apps_theme_self_update` and `agend_apps_theme_self_update_now`
cron events and the options that job left on sites that ran 1.46.0.


## Endpoint scope guard

Core refuses to send a gateway call that the stored API key is known not to be
allowed to make. The refused call still appears in the API log, with outcome
`blocked` ("Blocked locally: key lacks access"), no status, and an error code of
`agend_apps_scope_missing` or `agend_apps_app_not_allowed` whose message names
the missing scope or app. Callers get a `WP_Error` with the same code and a
`status_code` of 403 (plus `path`, `missing` and `app`), so they treat it as the
gateway's own 403.

The guard only acts when it is sure. It never blocks when the key's scopes are
not known for the configured key, when the endpoint is not in the map, for
`/health`, or while a scope refresh is in flight. An empty `app_ids` list from
`/v1/health` means "unrestricted" (the gateway reports `[]` for both that and
"restricted to nothing"), so apps are never blocked on it. A `*` scope, or an
`app.*` scope, satisfies every scope it covers. Because the cached scopes can be
up to an hour old, a call about to be blocked on data older than five minutes
triggers one throttled refresh (at most once per five minutes) and is
re-checked against the fresh scopes first.

Switch it off for a site with:

    add_filter( 'agend_apps_api_block_unauthorised', '__return_false' );

The filter receives `( bool $block, string $method, string $path, string[] $missing )`.

### How the cached scopes refresh

The scopes come from `GET /v1/health` and are cached in the
`agend_apps_key_scopes` option (`Agend_Apps_Key_Scopes`). `all()` and `has()`
call `maybe_refresh()` first, and that runs on ordinary visitor requests, so a
refresh on the request path would make an unlucky visitor wait on the gateway
once an hour.

- **Never fetched, or the key or environment changed.** Refreshed inline. There
  is nothing trustworthy to answer from, so the one gateway round trip stays on
  the request.
- **Stored but older than an hour.** The stored scopes are served as they are,
  and a single WP-Cron event (`agend_apps_key_scopes_refresh`) refreshes them.
  `wp_next_scheduled()` keeps it to one event however many requests notice the
  staleness. The event is scheduled during a request, so WordPress cron picks it
  up from the next request's `init`, or from the system cron on a site with
  `DISABLE_WP_CRON`.
- **After a failed refresh.** A five minute back-off transient
  (`agend_apps_key_scopes_backoff`) stops `maybe_refresh()` retrying, because a
  failure does not advance `fetched_at` and every request would otherwise try
  again. The transient records the key hash it failed for, so saving a new key
  or switching environment is never held back by a failure against the old one.
  A successful fetch, including the admin Verify Key button, clears it.

The explicit refreshes (saving the key or environment, and the endpoint scope
guard's throttled re-check above) are not gated by the back-off.

### Regenerating the endpoint scope map

`includes/api/endpoint-scopes.php` is generated from the gateway's OpenAPI
contract and committed. Rerun it whenever the gateway adds or changes an
endpoint or its scopes:

    php agend-apps-core/bin/generate-endpoint-scopes.php /path/to/agend-dashboard/apps/api/openapi.json

The output is deterministic, so an unchanged contract produces no diff. Keys
are `METHOD /path` relative to the `/v1` base URL, with `app` (the first path
segment) and `scopes` (a list of alternatives: any one fully held is enough).
Only `apiKey` security requirements are mapped. The matcher is
`Agend_Apps_Endpoint_Scopes` and prefers literal segments over parameters.

## API log

Core records every call it makes to the Agend gateway, and every webhook the
gateway delivers to `agend-apps/v1/webhooks/incoming`, in the
`{prefix}agend_apps_api_log` table. View it at **Tools > Agend API Log**
(`manage_options`). It replaces nothing: the Agend Pro membership-kiosk log is
a separate system.

**Personal data is redacted before anything is stored.** The redactor
(`includes/logging/class-agend-apps-log-redactor.php`) applies three layers to
the request and response bodies, query string, URL path, error message and
page path:

1. **Key rules**, at every depth of the JSON. Emails, phone numbers, dates of
   birth and demographics, addresses and coordinates, person and company names,
   ABN/ACN/TFN and licence numbers, member and external ids, IP addresses,
   free text (notes, bios, messages, content, descriptions, answers, reasons,
   search terms), profile and social URLs, secrets, tokens and session ids,
   and payment details. Every leaf beneath a matched key is redacted, so
   `addresses[]` and `custom_fields` are covered in full. Inside custom fields
   only the answer goes; `key`, `label` and `type` stay so a failure can be
   traced to its field.
2. **Value scanners** on every remaining string: emails, AU, North American
   and international phone numbers, Luhn-valid card numbers, JWTs, `Bearer`
   tokens, provider keys (`ag_live_…`, `cs_live_…`), and the query string of
   any URL inside a value (signed links, checkout URLs).
3. **Known values.** Every personal value the exchange carries (bodies,
   query parameters, listing slugs, path tokens), plus the signed-in user's
   own name and email, is scrubbed from free text anywhere in the same row, so
   a gateway error echoing a name ("Jane is too short") or a slug ("Listing
   jane-smith-physio not found") does not leak it.

Paths are redacted too: the segment after `invitations`, `verify`, `tokens`,
`confirm` or `reset` is a token and is always removed, and a slug after a
person collection (`listings`, `contacts`, `members`, `users`...) is replaced
with a correlation marker. Only the first segment of the front-end page path is
kept readable. The `WP_DEBUG` lines the client writes to `debug.log` use the
same path and message redaction.

Redacted values read `[redacted:email#a1b2c3]`: the six characters are a keyed
hash, so the same value correlates across rows but cannot be recovered. Secrets
carry no hash.

**Never stored:** request headers (the API key, member bearer and cart session
never reach the logger), the referrer, the full IP address (`/24` or `/48`
only), the requester's email (a salted `user_hash` instead, which the viewer
and CLI match when you search by email; the viewer's filter form is posted and
hashed server-side so the email never appears in a URL), and the webhook
signature. An unverified webhook delivery (bad signature, or no secret
configured) stores no body, event id or type: anyone can POST to that route,
so it is recorded as metadata only. Request and
response bodies are never stored at all for `/auth/login`, `/auth/register`,
`/auth/refresh`, `/auth/mfa/verify`, `/auth/reset-password`,
`/auth/change-password`, `/auth/session-handoff` and `/sso/tokens`.

**What is kept:** method, host, path and path template, status, outcome
(`success`, `http_error`, `transport_error`, `invalid_response`,
`rate_limited`, `blocked`, `retried`, and for webhooks `signature_invalid`, `duplicate`,
`invalid_payload`, `not_configured`), duration, attempt number, the gateway's
`X-Request-Id` (or `X-Vercel-Id`), the webhook event type and id, a UUID shared
by every call in one PHP request, and allowlisted response headers, including
the gateway's `X-Agend-Instance` (`cold` on the first call a newly started
gateway instance serves, `warm` after). Successful calls keep up to 5,000
characters of each redacted body, and a successful body over 16 KB is
summarised as its size rather than redacted, because the logger runs inside
the page render that made the call; failed calls keep the whole redacted body
up to 1 MB. On an endpoint whose bodies are never stored, a successful call's
bodies are not decoded at all, while a failed call's bodies are still read to
scrub its error message.

**What cannot be guaranteed:** a third party's name or street address written
as prose inside a non-personal field (an event description that names a
speaker) has no pattern to match. Emails, phone numbers, cards and tokens are
still caught there.

**Writes** are buffered and flushed in one multi-row INSERT on `shutdown`
(early, every 50 entries, in WP-CLI and cron), so logging adds no queries
inside a request. A write failure never breaks the request; a batch that fails
is retried row by row so one bad row cannot drop the rest.

**Retention:** a daily WP-Cron event (`agend_apps_api_log_prune`) deletes rows
older than the retention setting (default 30 days, 1 to 365) in batches of
5,000 using the `created_at` index, up to a million rows a run; a run that
reaches that cap schedules a follow-up five minutes later.

**Switches and filters:**

- `define( 'AGEND_APPS_API_LOG', false );` in `wp-config.php` turns logging off
  and locks the setting.
- `define( 'AGEND_APPS_API_LOG_FULL_BODIES', true );` in `wp-config.php`
  redacts and keeps the first 5,000 characters of successful bodies up to
  256 KB, for debugging. It costs every page render that calls the gateway, so
  remove it when you are done.
- `agend_apps_log_sensitive_keys` / `agend_apps_log_safe_keys` widen the key
  rules. The safe list cannot un-redact a built-in personal key.
- `agend_apps_log_body_excluded_paths` adds endpoints whose bodies are never
  stored.
- `agend_apps_log_entry` sees each redacted row (never the raw entry) before
  it is buffered; return `false` to drop it.

**WP-CLI:** `wp agend-apps logs list [--status=5xx] [--path=/v1/crm]
[--since="1 day ago"] [--email=<email>]`, `wp agend-apps logs prune
[--days=<n>]`, `wp agend-apps logs purge [--yes]`.

**Sibling plugins** that call third-party systems directly can log through the
same redaction with `agend_apps_log_http()`:

```php
if ( function_exists( 'agend_apps_log_http' ) ) {
	agend_apps_log_http(
		array(
			'source'        => 'agend-directory-sync',
			'method'        => 'GET',
			'url'           => $url,
			'status'        => is_wp_error( $response ) ? null : wp_remote_retrieve_response_code( $response ),
			'duration_ms'   => $elapsed_ms,
			'response_body' => is_wp_error( $response ) ? '' : wp_remote_retrieve_body( $response ),
			'error'         => is_wp_error( $response ) ? $response->get_error_message() : null,
		)
	);
}
```

There is deliberately no field for request headers.
