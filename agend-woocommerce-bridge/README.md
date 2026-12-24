# Agend WooCommerce Bridge

Read-only WordPress bridge for WooCommerce Memberships, Memberships for Teams and WooCommerce Subscriptions. It sends holding state to Agend and never updates WooCommerce memberships, teams, subscriptions, users or metadata.

## Setup

Activate Agend Apps Core, WooCommerce Memberships and WooCommerce Subscriptions, then activate this plugin. Memberships for Teams is optional. Under **Settings → Agend WooCommerce Bridge**, enter the Agend connection ID and connection secret. The secret has its own non-autoloaded option and is never rendered back into the form. Leave it blank to retain the saved value. Saving requires `manage_options` and the form nonce.

The unversioned API root comes from `Agend_Apps_Settings::get_root_url()`, including Core's environment selection and `agend_apps_root_url` filter. Delivery uses `/webhooks/woocommerce`, with no `/v1` segment. The optional `x-vercel-protection-bypass` header comes from Core's `get_vercel_bypass_token()`, exactly as in Core's API client. Core's API key is not used for webhook authentication.

A root or connection-ID change starts a separate fingerprint scope. Jobs from another scope are never redirected and do not make a sweep fail. They expire after seven days from capture, including their permitted personal fields. Jobs captured before initial configuration bind to the first configured connection.

When Memberships or Subscriptions is inactive, capture and delivery do nothing; settings and CLI still load without fatal errors. Missing connection credentials leave captures queued for recovery.

## Captures and bounded delivery

- Membership hooks: `wc_memberships_user_membership_status_changed`, `wc_memberships_user_membership_saved`, `wc_memberships_user_membership_deleted`, `wc_memberships_user_membership_transferred`.
- Subscription hooks: `woocommerce_subscription_status_updated`, `woocommerce_subscription_date_updated` and `woocommerce_subscription_date_deleted` (next payment and end dates only), `woocommerce_subscription_deleted`, `woocommerce_subscription_trashed`. Subscription changes create a durable fan-out descriptor before resolving holdings. Queries return at most 100 IDs per page, exclude seats through both supported team metadata keys, and query team holdings separately, including teams without allocated seats. Progress is persisted after each page, after its holding captures are written.
- Teams' add hook uses `(member, team, user_membership)` to capture the team holding. A seat tombstone is sent only when this site has attempted delivery of that external ID as an individual. The attempt marker is written before HTTP, so a lost response cannot leave an old individual holding active. A legacy successful fingerprint also qualifies. Seats never attempted as individuals produce no individual payload. The removal hook has no roster side effect. No unused seat-dirty options are written; daily reconcile handles the complete seat list.
- WordPress trash and pre-delete hooks capture tombstones only for the membership or team being removed. Removing a subscription captures its linked holdings with their current states, without synthesising holding deletion. Pre-delete subscription hooks snapshot linkage before legacy or HPOS deletion can erase it. `untrashed_post` re-captures restored memberships, teams and subscriptions.

Each hook writes its queue row or fan-out descriptor before scheduling and without making an HTTP request. A non-autoloaded work marker supports cheap event repair on `admin_init` and before sweep, without scanning the queue. Delivery runs only from the shared WP-Cron event or the CLI; ordinary registration and page shutdown do not scan or drain the queue. A drain expands at most one fan-out page, then processes at most **100 due queue rows**, including unchanged rows. Jobs still in backoff or parked as permanent failures are checked before any membership is loaded. Delivery refreshes final post-save metadata and retains snapshots for removed records. Remaining work stays durable for later runs. Legacy per-holding cron entries are removed once on capture. Each HTTP attempt has a 10-second timeout.

The minute cron interval targets delivery within 60 seconds when a working cron runner is available. A bulk backlog, an outage or missing cron traffic can take longer; captures remain recoverable. An ordinary page request never performs network delivery.

## Wire contract

`POST {agend_api_root}/webhooks/woocommerce`, with `Content-Type: application/json`, `Agend-Connection: <connection id>` and `Agend-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256>`.

The HMAC input is the timestamp, a literal dot and the exact JSON bytes sent. Each batch attempt has a fresh timestamp and signature. Redirects are disabled so connection headers cannot follow redirects.

Push bodies contain only `version: 1`, `kind: membership_change`, `site_url`, UTC `sent_at` and up to 100 `items`:

- Individual: `type`, `external_id`, `wp_user_id`, `email`, `first_name`, `last_name`, `plan_id`, `membership_status`, `subscription_status`, `start_date`, `end_date`, `installment_plan`, `subscription_next_payment_date`, `subscription_end_date`, `fingerprint`.
- Team: `type`, `external_id` (`team-<id>`), `team_id`, `plan_id`, `subscription_status`, `start_date`, `end_date`, `subscription_next_payment_date`, `subscription_end_date`, `fingerprint`.

WooCommerce leaves `end_date` empty on a membership or team tied to a subscription, so its paid-through date comes from the two subscription dates. They are null when there is no linked subscription or the date is not scheduled. `installment_plan` tells Agend that the next payment is an instalment rather than the end of the paid term. Agend rejects fields it does not know with a 422, so deploy Agend's support for these fields before installing 0.3.0.

Statuses are raw, except the contract's `deleted` marker. A trashed or hard-deleted membership sends `membership_status: deleted`; a removed team sends `subscription_status: deleted`. When a previously attempted individual becomes a team seat, its old holding is sent as `deleted` alongside the team holding, ending its previous individual access. A seat with neither an individual attempt marker nor a legacy successful fingerprint is not sent as an individual, including as a tombstone. An individual tombstone clears its retired subscription association to null, avoiding an unknown `trash` subscription status. An active team seat is never sent as an individual membership, and an unavailable team never causes an active individual fallback. Membership and team `start_date`/`end_date` use ISO 8601 in the site's timezone, including its offset (`wp_date( 'c', ... )`), or null when unavailable. This preserves the local calendar day, including local midnight across daylight-saving offsets. `sent_at` remains UTC. Fingerprints are SHA-256 of the JSON item without `fingerprint`.

Personal fields are limited to email, first name, last name and WordPress/WooCommerce identifiers. Pushes exclude team names, owners, rosters, addresses, phone numbers and billing data. Snapshots include the permitted identity fields for current seat holders. Signatures and secrets are never persisted as diagnostics; snapshots retain the completed report and a bounded failure reason.

## Retry and sweep

HTTP **200** means delivered, including per-item `skipped` and `refused` results. Successful fingerprints are retained without expiry; identical payloads are skipped.

Transport errors, 401, 403, 404, 408, 409, 429 and server errors remain retryable with normal backoff. Other 4xx responses mark affected jobs **failed-permanent**. A 422 for a batch of multiple items is retried as singleton requests, so only an item that fails on its own is parked. The server validates fields; the bridge does not reject or rewrite email/name values locally. The worker lease is renewed before each request during isolation. Changed captures reset permanent failure, while identical captures stay parked. Diagnostics contain only attempt count and HTTP status.

A single recurring `agend_woocommerce_bridge_retry` event runs every minute. Each job stores its own `next_attempt_at`, with backoff of 60, 120, 240, 480, 960 and 1,920 seconds, capped at 3,600 seconds. Each cron or CLI invocation selects at most 100 due items; a multi-item 422 may require singleton requests for those same items. When no queue or fan-out records remain, the minute event is removed. The drain then re-checks for captures racing with removal and reschedules when work remains. A generation check prevents clearing a newer capture's work marker. The next capture also schedules the event after writing its row, and admin/sweep guards repair a lost event from the work marker. Atomic `INSERT IGNORE` leases prevent overlapping deliveries; exact-value comparisons ensure a stale owner cannot erase another owner's lease or a newer capture.

```sh
wp agend woocommerce-bridge sweep
wp agend woocommerce-bridge sweep --retry-permanent
```

Sweep expands one pending fan-out page and attempts at most 100 due holdings, reporting delivered, failed, permanent, orphaned and busy counts. It respects backoff. `--retry-permanent` first requeues parked jobs for an operator-initiated retry, without changing their fields. Repeat sweep to drain larger backlogs. A non-busy sweep totals parked jobs across the whole current-scope queue, including rows beyond the 100-row processing cap; active failures cause an unsuccessful exit. Worker contention reports `busy` and exits successfully without a failed count. Old-scope captures are reported separately and excluded from the failure exit code. Use reconcile for a complete membership and seat snapshot.

## Daily reconcile

```sh
wp agend woocommerce-bridge reconcile
wp agend woocommerce-bridge reconcile --format=json
```

Reconcile sends `kind: membership_snapshot` through the same route, headers, signing and transport as a push. Each run generates a fresh UUID v4. Batches contain up to 100 records, counting each team seat as well as each membership and team, to keep each batch well inside Agend's database time limit. A team with 100 or more seats is sent whole, in a batch of its own. `total_items` counts memberships and teams, not seats. Batches are numbered from 1 and sent in order. Only the final batch sets `final: true` and supplies `total_items`; earlier batches use null. An empty site sends one final batch with no items and a total of zero.

The collector pages membership and team posts in groups of 100 IDs, querying IDs greater than the last one seen so deletions cannot shift later records out of a page. Runtime object caches are flushed after each page. Every non-team membership is included without status filtering, using the same fields, site-local dates and fingerprint calculation as pushes. Team-linked memberships are never sent as individual holdings. Every team includes `members`, its complete current seat list, with duplicate users removed. Both `_team_id` and `_wc_memberships_for_teams_team_id` links are supported. A linked membership allocates a seat unless it is trashed; an owner appears only when they hold a seat. Teams without seats send an empty list. Each member includes the seat membership's raw `membership_status`, including paused or cancelled states. Snapshot team fingerprints include `members`. A missing user is skipped, with the membership post ID and `user_missing` reason retained in the run outcome and CLI summary. An unreadable membership or team still fails the run with its post ID, including when Teams is unavailable.

An atomic lease prevents simultaneous reconciles; a second start reports busy. The reconcile lease expires after 120 seconds and is renewed between source pages and before every HTTP attempt. Snapshot requests allow 30 seconds, leaving headroom for the maximum two-second backoff. Transport errors and 5xx responses retry the same batch up to three total attempts, waiting one then two seconds. Other responses, including 401, 422 and 409 `run_conflict`, abandon the run immediately. Failures are logged with their reason. A resend of the last accepted batch can return 200 with empty results and the saved report when final. An interrupted or abandoned run is never resumed; the next invocation starts with a fresh UUID.

A final 200 response must include the matching run report. The last completed report and its time are saved without autoload, alongside the latest completed or failed outcome. A failed run preserves the previous completed report. The settings page shows both in a short read-only section. CLI summary output includes before and after counts by status, status changes, skips grouped by reason, absent and superseded holdings, and seats added, removed and unresolved. JSON output contains the whole report.

Reconcile requests WordPress' cron memory limit and removes PHP's execution time limit where allowed. For large sites, use a system cron to run `wp agend woocommerce-bridge reconcile` daily.

The recurring `agend_woocommerce_bridge_reconcile` event uses WordPress' daily schedule, first due one day after scheduling. An `admin_init` guard repairs a missing event when Memberships and Subscriptions are available, independently of push work. Deactivation clears daily and retry events while retaining stored reports and queued work. Snapshot runs do not alter push captures, delivered fingerprints, hooks, queue, drain or sweep.

Deleting the plugin through WordPress runs `uninstall.php`, which removes its connection ID, secret, captures, fan-out progress, delivered fingerprints, attempt markers, the work marker, leases, legacy dirty markers, reconcile reports and outcomes, and all bridge cron entries on the current site. Unrelated plugin settings are preserved.

## Development

The suite uses the repository's WordPress-free PHPUnit harness:

```sh
php vendor/bin/phpunit
php vendor/bin/phpunit --testsuite agend-woocommerce-bridge
php vendor/squizlabs/php_codesniffer/bin/phpcs --standard=agend-woocommerce-bridge/phpcs.xml.dist agend-woocommerce-bridge
find agend-woocommerce-bridge -name '*.php' -print0 | xargs -0 -n1 php -l
```

The plugin PHPCS rules use WordPress standards with the repository's short class filenames and PHPUnit naming/fixture conventions. PHP_CodeSniffer and WordPress Coding Standards are local development tools, not root Composer dependencies. Tests cover signatures, batching, interruption recovery, tombstones, seat conversion, permanent errors, atomic leases, bounded fan-out, scope expiry and uninstall, alongside the original fingerprint/settings/dependency cases. Real WooCommerce hook ordering and network timing still require an isolated WordPress integration test.

Version `0.3.0` is discovered automatically by the release scripts. Tests are excluded from the release archive; no JavaScript build is needed.

## Changelog

### 0.3.0

- Send the linked subscription's next payment and end dates, so a renewal of a membership or team without its own end date moves its paid-through date in Agend.
- Capture `woocommerce_subscription_date_updated` and `woocommerce_subscription_date_deleted`, so a renewal or edit that only moves the schedule is sent without waiting for the daily reconcile.
- Count team seats towards the reconcile batch limit, so several large teams no longer share one batch and risk exceeding Agend's database time limit.
- Requires Agend to accept the new fields first.

### 0.2.0

- Add daily and WP-CLI reconcile snapshots with ordered batches, complete team seat lists and raw seat statuses, bounded retries and run conflict handling.
- Use ID cursors and runtime cache flushing for large runs, with 30-second snapshot requests and a renewed 120-second lease.
- Skip orphaned users with post IDs in the run outcome and CLI summary; retain post IDs in unreadable source failures and handle malformed report skip reasons.
- Retain the last completed report and latest run outcome, with CLI summary or JSON output and a read-only settings section.
- Clear daily and retry schedules on deactivation and remove reconcile state on uninstall.

### 0.1.0

- Initial read-only membership and subscription push bridge, durable queue, signed delivery and recovery sweep.
