# Agend Course Shop

Sells Agend Learn courses through WooCommerce. WooCommerce takes the payment. Agend decides who may buy, and gives access.

Needs Agend Apps Core, Agend WooCommerce Bridge (for its saved connection) and WooCommerce. If any is missing, the plugin does nothing except show an administrator a notice.

## How it works

1. An Agend administrator matches a WooCommerce product to one or more courses in Learn.
2. This plugin collects that list every five minutes. Courses stay off sale until Agend can take orders, sales are turned on and the list is less than a day old.
3. Each time someone adds a course to a cart, opens a cart or pays, the plugin asks Agend what that person may do. Only the answer `buy` allows payment. No answer means no sale.
4. A new course order line records the mapping it was sold under. A later mapping change does not alter it.
5. Every change to a course order is queued in the database, then sent as a full snapshot of the order. The plugin keeps trying, at most an hour apart, until Agend accepts it. A daily catch-up finds any change WordPress did not announce.

A copied site gets its own identity, because its address differs, and Agend refuses it. After a real address change, save the new shop address in Agend.

## Status

Settings > Agend Course Shop shows whether courses are on sale, when the list was collected and which orders are waiting. The button there collects the list and sends waiting orders straight away.

## Turning it off

Turn off sales in Agend first. Buyers can then no longer start a purchase, and existing learners keep their access. Deactivating the plugin stops order updates, including refunds, but keeps waiting orders for when it returns. **Deactivating also removes the cart checks**, so unpublish the course products before you do it.
