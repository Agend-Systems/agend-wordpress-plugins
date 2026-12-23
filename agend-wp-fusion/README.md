# Agend WP Fusion

Keeps membership fields and tags in the CRM that WP Fusion is connected to up to date from Agend. Agend decides who is a member. WP Fusion keeps its connection to the CRM, and the CRM keeps its automations and its email.

## Needs

- Agend Apps Core with an API key that can read contacts, memberships, seats and membership tiers (`crm.contacts.browse`, `crm.memberships.browse`, `crm.seats.browse`, `crm.tiers.browse`).
- An Agend release that has `GET /v1/crm/contacts/{id}/memberships`. Until then every change waits.
- WP Fusion, connected to the CRM and allowed to push.
- Agend's membership and seat webhooks pointed at Core's receiver.
- A real server cron that runs WordPress's scheduled events every minute.
- People linked to their Agend contact by Core (`_agend_apps_contact_id`). Anyone without a link is left alone.

## Set up

1. In WP Fusion, Contact Fields, map the fields under Agend membership. Turn off any other field that writes to the same CRM field.
2. In Settings, Agend WP Fusion, choose a tag for each plan and status, a separate tag for each event, and one for each reminder.
3. Save in Preview. Check a few people. Nothing is written.
4. Clear every warning on the page, then switch to Live.

Each save is a new revision. Going back to an earlier one returns it in Preview.

## Rules

- A person's tags come from every membership that covers them, so losing one keeps what another still justifies.
- The plugin removes only tags it added. A tag someone else added is left, unless Existing tags is on.
- Event tags are taken off and put back, so the same event next year starts the automation again. One event is announced once, even when it is delivered twice.
- An event tag the person already has, that this plugin did not add, waits for staff unless Existing tags is on.
- An event that is no longer true, was followed by a newer one of the same kind, or happened more than three days ago, updates the record and announces nothing.
- Reminders go to the person who pays for the membership, not to seat holders. One missed by more than a day is not sent late.
- A change for another organisation is refused.
- New Groundhogg contacts are unconfirmed unless you choose otherwise. With any other CRM, a person who is not in it yet waits for staff, because that CRM may subscribe anyone the site adds. Consent on an existing contact is never changed.
- If the site stops while an event tag is being applied, the row waits for a person to decide. It is not repeated automatically.

## When something goes wrong

A delivery is acknowledged only after it is saved, so Agend sends it again if the site is down. If Agend or the CRM cannot be reached, the change waits and is tried again, at most an hour apart. A daily comparison catches anything missed.

Turn it off by choosing Off, or by deactivating the plugin. The CRM keeps the last values. Deleting the plugin removes its settings and saved work, and leaves the CRM alone.
