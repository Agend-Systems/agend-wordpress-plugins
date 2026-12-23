# Agend Old Membership Orders

When memberships move from WooCommerce to Agend, some old membership orders are still unpaid, and others can still be refunded. This lists each such payment or refund once, with an owner and what to do, until finance settles it.

It needs only WooCommerce. It does not use Agend Learn, and it sends nothing to Agend.

## Use

1. At the switch, while WooCommerce Memberships still runs, open WooCommerce, Old memberships. Check the products it found, choose an owner and start.
2. From then on an item appears when an old order is paid, refunded, or cancelled after payment. An item also appears for a new membership order, because that means something is still selling them.
3. Settle each item with a note.

## Rules

- It never changes an order, a membership or an invoice.
- One item for each payment and each refund, however often WooCommerce repeats its hooks.
- Watching starts before the list is made, so a payment during it is not missed. On a large shop the list carries on in the background, and the page says so.
- A daily check looks again at orders changed since the check before, and three days further back, in case a hook was missed. It needs WordPress cron to run.
- Starting again is not offered, because it would forget what has happened since.
- Uninstalling leaves the items in the database.
