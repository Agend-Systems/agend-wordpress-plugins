# Agend Member Prices

Gives members their price in WooCommerce from the plans they hold in Agend. For a shop that keeps WooCommerce but no longer keeps memberships there.

## Needs

- WooCommerce, and Agend Apps Core with an API key that can read memberships and tiers (`crm.memberships.browse`, `crm.tiers.browse`).
- An Agend release that has `GET /v1/crm/contacts/{id}/memberships`.
- People linked to their Agend contact by Core (`_agend_apps_contact_id`). Anyone without a link pays the standard price.

## Moving from WooCommerce Memberships

1. In WooCommerce, Member prices, choose the Agend plan for each old plan and copy the discounts.
2. Compare everyone's prices, on the page or with `wp agend-member-prices compare`. It changes nothing.
3. Settle each difference. The page will not go live while there are any, unless you tick that they are approved.
4. Go live before turning WooCommerce Memberships off. While both run, only this plugin's discount applies.

## Rules

- A rule takes an amount or a percentage off, for one plan, on chosen products, categories or everything. It can be limited to the holder or to people with a seat.
- Someone with two plans gets the better discount, or both if you choose that. WooCommerce Memberships gives both unless a site changed it, and copying keeps what the site does.
- Active and grace memberships count. Nothing else does.
- A member's plans are kept for ten minutes, dropped when Agend says they changed, and read again just before payment, including when an earlier order is paid. If the price is not the one shown and charged, nothing is taken and the buyer sees the new total.
- If Agend cannot answer, products with member rules cannot be bought by a linked person until it can. Everything else sells as usual.
- Each order line records the standard price, the rules and the revision that set it.
- Orders staff create in the admin or through the API keep the price staff give, and so does a line they save at another price. If anything else changes a line, the order cannot be paid.
- An order made before member prices were live keeps the price it was made at.
- A member price does not count as a sale, so coupons that leave out sale items still work.
- On a large site, compare with the command, because the page may time out.

It does not hide products or restrict content.
