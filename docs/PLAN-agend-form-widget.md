# Build plan: Agend Form widget

Status: implemented in this branch. Staging WordPress acceptance is pending the Agend gateway routes and organisation Turnstile setup.
Plugins: `agend-apps-core` (schema, renderer, REST proxy, script) and `agend-elementor` (widget adapter)
Spec: `SPEC-CORE-20261203-forms-on-client-websites` in agend-dashboard,
`.docs/specs/core/20261203-forms-on-client-websites/SPEC-CORE-20261203-forms-on-client-websites.md`.
This plan is the build detail for that spec's **US-2.1**. Acceptance criteria
live in the spec and are not restated here; the numbers below (AC1 to AC16)
refer to US-2.1.

## The ask

A site author places a published Agend CRM form on a WordPress page. Visitors
fill it in and submit it without leaving the website, in the website's own
styling. A signed-in member's submission lands on their own Agend contact, so a
workflow on the form ("Form submitted", then "Add tag") can unlock things for
them, such as a tag-restricted event ticket.

The first release renders the website-supported field types only. A form
holding anything else renders as a link to its hosted form on the member
portal.

## What Agend provides (agend-dashboard, Epic 1 of the spec)

| Gateway operation | Scope | Story |
| :--- | :--- | :--- |
| `GET /v1/sites/config` (forms list: `id`, `name`, `slug`, `url`) | `sites.config.browse` | exists today |
| `GET /v1/crm/forms/{slug}` (definition, every field type, `organisation_turnstile_site_key`) | `crm.forms.read` | US-1.1 |
| `POST /v1/crm/forms/{slug}/submissions` (values, Turnstile token; returns submission id and confirmation) | `crm.forms.submit` | US-1.3 |
| Same, with the member bearer from the token worker | as above | US-1.4 |

Refusals the widget must handle from the submission route:

| Status | Code | Widget behaviour |
| :--- | :--- | :--- |
| 422 | field errors (one per field id) | Show under each field, keep values (AC8) |
| 422 | `captcha_failed` | Message above the button, reset the challenge, keep values (AC9) |
| 429 | rate limited | Message above the button, keep values (AC9) |
| 409 | `not_accepting` | Message above the button |
| 409 | `unsupported_on_website` | Should not occur (the widget links instead, AC13); treat as `not_accepting` |
| 404 | `NOT_FOUND` | Form withdrawn: administrator notice, nothing for visitors |

Agend verifies the Turnstile token, not WordPress (spec Decision 2.4). Agend
issues one Turnstile key per organisation covering the Agend apps and the
organisation's live domain, and the form definition carries its site key. The
plugin stores **no** captcha secret for forms, and the existing
Settings > Agend Apps > Form Captcha options are not used by this widget. The
token's hostname must be one of the organisation's allowed websites, set in the
Agend Dashboard (spec US-1.2).

## Website-supported field types (first release)

`text`, `textarea`, `email`, `phone`, `number`, `date`, `select`, `radio`,
`checkboxes`, `checkbox`, `consent`, `content_block`, `name`, `hidden`,
`section_heading`.

Rendered as a link to the hosted form instead (AC13): any form holding `file`,
`membership`, `password`, `address` or `repeating_section`, a form with
"create a login" on, or a form in cart confirmation mode. Each of these gets
its own later plugin release; the gateway already accepts them once spec
stories US-1.5 to US-1.8 ship.

## How it fits the existing plugins

The widget follows the shared surface pattern: one declaration, one core
renderer, thin block and Elementor adapters (see
`docs/PLAN-record-field-contact-links.md` for the same pattern on the Agend
Field widget). The Listing Enquiry Form is the nearest existing surface and the
model for in-place submission, inline errors and the disabled button.

| Piece | File | Change |
| :--- | :--- | :--- |
| Surface schema (form picker, button text, styling controls) | `agend-apps-core/includes/records/schema/form.php` | New |
| Core renderer (server-rendered fields, link fallback, admin notices) | `agend-apps-core/includes/records/render/form.php` | New |
| REST proxy: definition read and submission | `agend-apps-core/includes/api/forms.php` | New |
| Required scopes `crm.forms.read`, `crm.forms.submit` | `agend-apps-core/includes/api/endpoint-scopes.php` | Modified |
| Browser script: Turnstile, submit, errors, confirmation, same-tab redirect | `agend-apps-core/assets/js/agend-form.js` | New |
| Styles inheriting the theme | `agend-apps-core/assets/css/agend-form.css` | New |
| Asset registration, loaded only where the widget is (AC16) | `agend-apps-core/includes/records/assets.php` | Modified |
| Elementor adapter | `agend-elementor/includes/widgets/class-agend-elementor-form.php` | New |
| Tests | `agend-apps-core/tests/FormRenderTest.php`, `FormProxyRouteTest.php`, `agend-elementor/tests/FormWidgetTest.php` | New |
| Docs | `agend-apps-core/README.md`, `agend-elementor/README.md`, root `README.md` | Modified |

## Request flow

1. On render, the core renderer reads the chosen form id, finds its current
   slug in `GET /v1/sites/config` (cached with the existing identity-aware
   response cache), then reads `GET /v1/crm/forms/{slug}` (AC1, AC2).
2. If any field type is outside the supported set, it renders the hosted-form
   link button with the form's name, and in the editor a notice naming the
   unsupported types (AC13, AC14).
3. If `organisation_turnstile_site_key` is null it renders an administrator
   notice and nothing for visitors (AC15).
4. Otherwise it renders the fields server-side and the Turnstile challenge with
   that site key (AC3 to AC5).
5. On submit, the script posts to the Core REST proxy route
   (`/agend-apps/v1/forms/{form_id}/submissions`). The proxy resolves the slug,
   forwards the values and token with the API key, sets `x-agend-visitor-ip`
   from the request, and attaches the member bearer from the token worker when
   a member is signed in (AC6, AC7). The API key never reaches the browser.
6. The script shows field and form errors in place (AC8 to AC10), replaces the
   form with the message confirmation (AC11), or sets `window.location` to the
   redirect URL (AC12).

## Testing

- PHPUnit, through the repo harness (`./vendor/bin/phpunit`, whole suite):
  schema declarations, renderer output for each supported field type, the link
  fallback and notices, proxy request shape (scope, visitor IP header, bearer
  only when signed in), and proxy mapping of each refusal.
- Manual QA on a staging WordPress site against staging Agend, recorded in the
  plugin PR: anonymous submission, signed-in member submission tagging the
  member's own contact, field error, captcha failure, message confirmation,
  same-tab redirect, link fallback for a form with a `file` field.

## Release

Ships after spec stories US-1.1 to US-1.4 are on the target environment. The
plugin version bump on `main` cuts the release (`docs/RELEASING.md`). Before a
client site uses it: the organisation's Turnstile key covers the live domain,
the domain is listed under allowed websites, and the site's API key holds the
two new scopes.
