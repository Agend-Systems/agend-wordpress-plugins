# Agend WooCommerce Bridge

Read-only WordPress bridge for WooCommerce Memberships, Memberships for Teams and WooCommerce Subscriptions. Sends holding state to Agend; it never updates WooCommerce memberships, teams, subscriptions, users or metadata.

## Setup

Activate Agend Apps Core, WooCommerce Memberships and WooCommerce Subscriptions, then activate this plugin. Memberships for Teams is optional. Under **Settings → Agend WooCommerce Bridge**, enter the Agend connection ID and connection secret. The secret is stored in a separate non-autoloaded option; the settings form never returns the saved value. Leave the secret field blank to retain it. Access and saving require `manage_options`, and saving requires the form nonce.

The API base URL comes from `Agend_Apps_Settings::get_base_url()`, including Core's environment selection and `agend_apps_base_url` filter. Core's API key is not used for webhook authentication. A change of API base or connection ID starts a separate fingerprint scope. Jobs captured for a previous connection are retained, and will only send if that connection is selected again; they are never redirected to the new connection. Jobs captured before initial configuration bind to the first configured connection.

When Memberships or Subscriptions is inactive, capture and delivery silently do nothing. Settings and the CLI command still load without fatal errors. With missing connection credentials, captured items remain queued for recovery.

## Captured changes

- Memberships: `wc_memberships_user_membership_status_changed`, `wc_memberships_user_membership_saved`, `wc_memberships_user_membership_deleted`, `wc_memberships_user_membership_transferred`.
- Subscriptions: `woocommerce_subscription_status_updated`, `woocommerce_subscription_deleted`, `woocommerce_subscription_trashed`. Each change finds all linked individual memberships and team holdings, including teams with no allocated seats.
- Teams: `wc_memberships_for_teams_add_team_member` and `wc_memberships_for_teams_after_remove_team_member` mark local membership state dirty for a later reconcile. This version sends no seat roster and implements no reconcile endpoint.

Membership changes are collected after WooCommerce finishes saving, at shutdown in the originating request, rather than waiting for WP-Cron or another visitor. This targets delivery within 60 seconds of the hook under normal request and network conditions. Failed requests are recoverable rather than guaranteed delivered within that interval. Each HTTP request has a 10-second timeout. A `before_delete_post` snapshot preserves fields before permanent deletion removes them.

A membership with `_team_id` or Teams' native `_wc_memberships_for_teams_team_id` is always represented by its team holding. There is no individual fallback if the team cannot be read. Final post-save lookup and retry-time checks prevent an individual snapshot from being sent after that membership has become a team seat.

## Wire contract

`POST {agend_api_base}/webhooks/woocommerce`, with `Content-Type: application/json`, `Agend-Connection: <connection id>` and `Agend-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256>`.

The HMAC input is the timestamp, a literal dot, and the exact JSON body bytes. Every attempt uses a fresh timestamp and signature. Redirects are disabled so the connection headers cannot follow an HTTP redirect.

Bodies contain only `version: 1`, `kind: membership_change`, `site_url`, UTC `sent_at`, and `items`. Each request currently carries one item:

- Individual: `type`, `external_id`, `wp_user_id`, `email`, `first_name`, `last_name`, `plan_id`, `membership_status`, `subscription_status`, `start_date`, `end_date`, `fingerprint`.
- Team: `type`, `external_id` (`team-<id>`), `team_id`, `plan_id`, `subscription_status`, `start_date`, `end_date`, `fingerprint`.

Membership statuses come directly from the post (`wcm-*`); subscription statuses come directly from Subscriptions, without a `wc-` prefix, or are null for an unlinked membership. Dates are UTC ISO 8601 or null when unavailable. The fingerprint is SHA-256 of the JSON item without `fingerprint`. No status mapping, company name, team name, roster, address, phone number, billing data or response body is sent or persisted by the bridge.

HTTP **200** means delivered, including per-item `skipped` and `refused` outcomes. The successful fingerprint is retained without an expiry; identical state is skipped. Every non-200 response (including 401 and 422) or transport error retains the item for retry, so credentials or payload issues can be repaired without losing the captured state. Diagnostics persist only the HTTP status and attempt count, never remote messages, signatures or secrets.

The fixed contract has no deletion/tombstone field. Permanent deletion therefore captures the last raw upstream status, without inventing a cancellation status. An unchanged deletion snapshot is skipped under the same fingerprint rule. Deletion-driven revocation needs an agreed contract extension; this plugin does not imply that deletion alone revokes a holding in Agend.

## Recovery

A per-holding, non-autoloaded option stores the latest undelivered payload. A separate option stores its last successful fingerprint. Per-holding delivery locks avoid overlapping sends. Failures schedule one `agend_woocommerce_bridge_retry` WP-Cron event with delays of 60, 120, 240, 480, 960 and 1,920 seconds, then a cap of 3,600 seconds. Retries continue until HTTP 200. Normal WP-Cron traffic or a server cron runner is needed for scheduled recovery.

For a server cron recovery sweep:

```sh
wp agend woocommerce-bridge sweep
```

The sweep retries every pending/failed holding, including snapshots whose WooCommerce record was deleted. It prints counts only and exits unsuccessfully if jobs remain failed. This is failure recovery, not the future full membership/seat reconcile. Jobs are retained until delivered; the only personal fields retained in failed individual jobs are the three permitted name/email fields and numeric identifiers.

## Development

The suite uses the repository's WordPress-free PHPUnit harness. Run the complete suite for repository acceptance:

```sh
php vendor/bin/phpunit
```

Focused bridge tests and code style checks:

```sh
php vendor/bin/phpunit --testsuite agend-woocommerce-bridge
php vendor/squizlabs/php_codesniffer/bin/phpcs --standard=agend-woocommerce-bridge/phpcs.xml.dist agend-woocommerce-bridge
find agend-woocommerce-bridge -name '*.php' -print0 | xargs -0 -n1 php -l
```

The plugin PHPCS rules use WordPress standards with the existing repository's short class filenames and PHPUnit naming/fixture conventions. PHP_CodeSniffer and WordPress Coding Standards must be installed locally; they are not currently root Composer dependencies. Unit tests cover exact signatures and body shape, raw statuses, successful fingerprint skips, team exclusion, subscription fan-out, cron backoff, sweep recovery, optional dependencies and secret rendering/storage. Real WooCommerce hook ordering and network timing still require integration testing on an isolated WordPress install.

Version `0.1.0` is discovered automatically by the repository's release scripts. The existing zip builder excludes tests. No JavaScript build is needed.
