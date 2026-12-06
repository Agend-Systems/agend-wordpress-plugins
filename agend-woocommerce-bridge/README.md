# Agend WooCommerce Bridge

Read-only WordPress bridge for WooCommerce Memberships, Memberships for Teams and WooCommerce Subscriptions. It sends holding state to Agend and never updates WooCommerce memberships, teams, subscriptions, users or metadata.

## Setup

Activate Agend Apps Core, WooCommerce Memberships and WooCommerce Subscriptions, then activate this plugin. Memberships for Teams is optional. Under **Settings → Agend WooCommerce Bridge**, enter the Agend connection ID and connection secret. The secret has its own non-autoloaded option and is never rendered back into the form. Leave it blank to retain the saved value. Saving requires `manage_options` and the form nonce.

The unversioned API root comes from `Agend_Apps_Settings::get_root_url()`, including Core's environment selection and `agend_apps_root_url` filter. Delivery uses `/webhooks/woocommerce`, with no `/v1` segment. The optional `x-vercel-protection-bypass` header comes from Core's `get_vercel_bypass_token()`, exactly as in Core's API client. Core's API key is not used for webhook authentication.

A root or connection-ID change starts a separate fingerprint scope. Jobs from another scope are never redirected and do not make a sweep fail. They expire after seven days from capture, including their permitted personal fields. Jobs captured before initial configuration bind to the first configured connection.

When Memberships or Subscriptions is inactive, capture and delivery do nothing; settings and CLI still load without fatal errors. Missing connection credentials leave captures queued for recovery.

## Captures and bounded delivery

- Membership hooks: `wc_memberships_user_membership_status_changed`, `wc_memberships_user_membership_saved`, `wc_memberships_user_membership_deleted`, `wc_memberships_user_membership_transferred`.
- Subscription hooks: `woocommerce_subscription_status_updated`, `woocommerce_subscription_deleted`, `woocommerce_subscription_trashed`. Subscription changes create a durable fan-out descriptor before resolving holdings. Queries return at most 100 IDs per page, exclude seats through both supported team metadata keys, and query team holdings separately, including teams without allocated seats. Progress is persisted after each page, after its holding captures are written.
- Teams' add hook uses `(member, team, user_membership)` to retire the former individual holding and capture its team. The removal hook has no roster side effect. No unused seat-dirty options are written; full seat reconciliation remains a later feature.
- WordPress trash and pre-delete hooks capture membership/team tombstones while fields are still readable. Pre-delete subscription hooks snapshot linked holdings before legacy or HPOS deletion can erase their linkage.

Each hook writes its capture without making an HTTP request. Delivery refreshes final post-save metadata while retaining a snapshot for deleted records. At shutdown, the bridge expands at most two fan-out pages and sends **one request with at most 100 items**. All remaining captures and fan-out progress are already durable and are handled by the shared cron event. No per-holding cron entries are created; legacy entries are removed once, and registration restores a missing drainer when queued work exists. A single HTTP attempt has a 10-second timeout; a web request never loops through HTTP batches.

Normal hook traffic targets delivery within 60 seconds. A bulk backlog, an outage or a site without a working cron runner can take longer; its captures remain recoverable. WP-Cron requires traffic or a server cron runner for timely background recovery.

## Wire contract

`POST {agend_api_root}/webhooks/woocommerce`, with `Content-Type: application/json`, `Agend-Connection: <connection id>` and `Agend-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256>`.

The HMAC input is the timestamp, a literal dot and the exact JSON bytes sent. Each batch attempt has a fresh timestamp and signature. Redirects are disabled so connection headers cannot follow redirects.

Bodies contain only `version: 1`, `kind: membership_change`, `site_url`, UTC `sent_at` and up to 100 `items`:

- Individual: `type`, `external_id`, `wp_user_id`, `email`, `first_name`, `last_name`, `plan_id`, `membership_status`, `subscription_status`, `start_date`, `end_date`, `fingerprint`.
- Team: `type`, `external_id` (`team-<id>`), `team_id`, `plan_id`, `subscription_status`, `start_date`, `end_date`, `fingerprint`.

Statuses are raw, except the contract's `deleted` marker. A trashed or hard-deleted membership sends `membership_status: deleted`; a removed team sends `subscription_status: deleted`. When an individual becomes a team seat, its individual holding is sent as `deleted` alongside the team holding, so its previous individual access ends. An individual tombstone clears its retired subscription association to null, avoiding an unknown `trash` subscription status. An active team seat is never sent as an individual membership, and an unavailable team never causes an active individual fallback. Dates remain UTC ISO 8601 or null when unavailable. Fingerprints are SHA-256 of the JSON item without `fingerprint`.

Personal fields are limited to email, first name, last name and WordPress/WooCommerce identifiers. Team names, owners, rosters, addresses, phone numbers and billing data are excluded. Remote response bodies, signatures and secrets are never persisted as diagnostics.

## Retry and sweep

HTTP **200** means delivered, including per-item `skipped` and `refused` results. Successful fingerprints are retained without expiry; identical payloads are skipped.

Transport errors, 401, 429 and server errors remain retryable. Other 4xx responses mark affected jobs **failed-permanent**. They stay visible to sweep and are not automatically sent every hour. Capturing changed state resets that permanent failure; an identical capture stays parked. Diagnostics contain only attempt count and HTTP status.

A single recurring `agend_woocommerce_bridge_retry` event runs every minute. Each job stores its own `next_attempt_at`, with backoff of 60, 120, 240, 480, 960 and 1,920 seconds, capped at 3,600 seconds. Each cron invocation sends at most one batch. Atomic `INSERT IGNORE` leases prevent overlapping deliveries; exact-value comparisons ensure a stale owner cannot erase another owner's lease or a newer capture.

```sh
wp agend woocommerce-bridge sweep
```

Sweep expands pending fan-outs, retries every retryable holding once in batches, and reports delivered, failed, permanent and orphaned counts. It bypasses due times, but does not resend permanent failures. Active failures cause an unsuccessful exit; captures bound to an old scope are reported separately and excluded from that exit code. This is failure recovery, not the future full membership/seat reconcile.

Deleting the plugin through WordPress runs `uninstall.php`, which removes its connection ID, secret, captures, fan-out progress, delivered fingerprints, leases, legacy dirty markers and all bridge cron entries on the current site. Unrelated plugin settings are preserved.

## Development

The suite uses the repository's WordPress-free PHPUnit harness:

```sh
php vendor/bin/phpunit
php vendor/bin/phpunit --testsuite agend-woocommerce-bridge
php vendor/squizlabs/php_codesniffer/bin/phpcs --standard=agend-woocommerce-bridge/phpcs.xml.dist agend-woocommerce-bridge
find agend-woocommerce-bridge -name '*.php' -print0 | xargs -0 -n1 php -l
```

The plugin PHPCS rules use WordPress standards with the repository's short class filenames and PHPUnit naming/fixture conventions. PHP_CodeSniffer and WordPress Coding Standards are local development tools, not root Composer dependencies. Tests cover signatures, batching, interruption recovery, tombstones, seat conversion, permanent errors, atomic leases, bounded fan-out, scope expiry and uninstall, alongside the original fingerprint/settings/dependency cases. Real WooCommerce hook ordering and network timing still require an isolated WordPress integration test.

Version `0.1.0` is discovered automatically by the release scripts. Tests are excluded from the release archive; no JavaScript build is needed.
