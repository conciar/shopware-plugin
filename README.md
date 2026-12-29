![Conciar for Shopware](.github/banner.jpg)

# Conciar for Shopware

Connects a Shopware 6 shop to [Conciar](https://conciar.com): products, stock, orders, customers, shipping, coupons and gift cards.

**[Download the newest version](https://github.com/conciar/shopware-plugin/releases/latest/download/ConciarShopware.zip)**, then upload it in Shopware under Extensions → My extensions → Upload extension. Install and activate it, and open Settings → Extensions → Conciar to connect.

For Shopware 6.6 (from 6.6.5) and 6.7 on your own server or Shopware PaaS. Shopware's cloud (SaaS) doesn't take plugins.

Everything else about Conciar is on **[docs.conciar.com](https://docs.conciar.com)**.

## What it does

| | |
| --- | --- |
| Products | In the direction the merchant chooses: from Conciar to the shop, or the other way. With variants, prices, VAT, pictures, manufacturer, sizes, translations and the category tree |
| Stock | One count for the shop and the till, read live in the cart and when ordering |
| Orders | Paid orders go to Conciar with the customer and addresses; changes, cancellations and refunds follow |
| Shipping | Shipped in Conciar → shipped here, with the tracking code. Shopware's own mail tells the customer |
| Coupons and gift cards | Customers enter Conciar codes in the normal promotion code field |

## Code

| Folder | What it does |
| --- | --- |
| `src/Connection` | Signing in (OAuth 2, authorization code with PKCE), encrypted tokens, API calls |
| `src/Catalogue` | Products: `Importer` from Conciar, `Exporter` to it |
| `src/Stock` | Stock, manual corrections, the live check in the cart |
| `src/Order` | Which orders Conciar has, sending them, and shipments coming back |
| `src/Voucher` | Coupons and gift cards in the cart, and taking them when an order is placed |
| `src/Sync` | Scheduled tasks and the message queue |
| `src/Controller`, `src/Resources/public` | The Conciar page in the administration. Plain JavaScript, so there is nothing to build |

## Stock

Conciar counts. Shopware's stock is set to

    available in Conciar − taken by orders Conciar doesn't have yet + manual changes it doesn't have yet

The first count Conciar gets from the shop therefore has the units in it that those orders took: they go
off there when the order arrives.

Orders are sent as a whole each time they change, so sending one twice does no harm. If Conciar can't be
reached, the shop carries on with what it knows.

## Coupons and gift cards

Right before an order is stored, `ReservingOrderPersister` takes the coupons and the money in Conciar, and
gives them back when storing fails. If a code is worth something else than the customer last saw, or
Conciar can't be reached, the order stops and the customer sees the new total first. An order that is paid
completely this way gets the payment method "Gift card or coupon", which customers can't choose themselves.

## Background work

Needs Shopware's scheduled tasks and message queue to run. Orders, stock and shipments go every five
minutes and shortly after a change; all products every hour. To do it now:

    bin/console conciar:sync
    bin/console conciar:sync --products

Problems are on the Conciar page in the administration, and in Shopware's log.

## Development

Link this folder as `custom/plugins/ConciarShopware` and put the API to use in the shop's `.env`:

    CONCIAR_API_URL=http://localhost:8095

The API accepts `http://` shops only on localhost, `*.localhost` and `*.test`.

## Branches

- `develop`: new work. Branch from it and open the pull request against it.
- `main`: what is released. It takes `develop`, or a `hotfix/...` branch made from `main` for something
  that can't wait. Merge a hotfix into `develop` as well.

Merge `develop` into `main` with a merge commit, not a squash: the next version number is worked out
from the separate commit messages.

## Tests and releases

    scripts/build.sh v0.0.0
    tests/smoke.sh dockware/shopware:6.7-latest

The second installs the zip in a fresh Shopware and uses it against a pretended Conciar. It needs Docker.

Every push to `main` that passes becomes the next version, with a tag and a release: `feat:` raises the
minor version, `feat!:` the major, anything else the patch. Add `[skip release]` to the commit message
to leave it for the next one. `scripts/build.sh` fills in the version number.

## License

MIT, see `LICENSE`.
