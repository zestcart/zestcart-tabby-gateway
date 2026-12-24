<p align="center"><a href="https://zestcart.io/product/tabby/?utm_source=github&utm_medium=logo&utm_campaign=tabby-gateway"><img src="https://zestcart.io/wp-content/uploads/2026/12/tabby-gateway-300x300.png" width="96" height="96" alt="ZestCart Tabby"></a></p>

<h1 align="center">ZestCart Tabby</h1>

<p align="center"><b>Let shoppers in Saudi Arabia and the UAE pay in instalments with Tabby, or pay in full.</b></p>

<p align="center"><img src="https://img.shields.io/badge/version-1.1.0-ffcc00" alt="Version 1.1.0"> <img src="https://img.shields.io/badge/PHP-8.1%2B-777bb4" alt="PHP 8.1+"> <img src="https://img.shields.io/badge/WordPress-6.7%2B-21759b" alt="WordPress 6.7+"> <img src="https://img.shields.io/badge/licence-GPL--2.0--or--later-blue" alt="GPL-2.0-or-later"> <img src="https://img.shields.io/badge/price-free-2ea44f" alt="Free"></p>

<p align="center"><a href="https://zestcart.io/product/tabby/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=tabby-gateway">Product page</a> · <a href="https://zestcart.io/docs/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=tabby-gateway">Docs</a> · <a href="https://zestcart.io/add-ons/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=tabby-gateway">All add-ons</a> · <a href="https://zestcart.io/support/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=tabby-gateway">Support</a></p>

> A free add-on for **[ZestCart](https://zestcart.io/?utm_source=github&utm_medium=readme&utm_campaign=tabby-gateway)**, the free e-commerce plugin for WordPress with 0% transaction fees. Needs the [ZestCart plugin](https://github.com/zestcart/zestcart) (0.1 or newer) to be installed and active.

Let shoppers in Saudi Arabia and the UAE split their purchase into instalments with Tabby, or pay in full. Tabby approves the shopper on its own page; you are paid in full.

## What you get

- **Buy now, pay later.** Instalments or pay in full, for Tabby accounts in Saudi Arabia (api.tabby.sa) and the UAE (api.tabby.ai).
- **Payments confirmed properly.** The payment is fetched from Tabby and must match the order’s reference, amount and currency before it is marked paid.
- **Protected webhook.** Tabby echoes a secret you choose, and calls without it are refused.
- **Capture your way.** Capture as soon as Tabby approves, or only authorise and capture later from the Tabby dashboard.
- **Refunds from the order.** Full or partial refunds, straight from the order screen.
- **Clear messages.** Shoppers are told plainly when an order is over their limit or below Tabby’s minimum, and are never charged.

## Screenshots

![Settings → Payments → Tabby: secret key, merchant code, region, webhook secret and capture.](https://zestcart.io/wp-content/themes/zestcart-io/assets/product-shots/gw-tabby.webp?v=6b170f60)

*Settings → Payments → Tabby: secret key, merchant code, region, webhook secret and capture.*

## How it works

1. Copy your secret key and merchant code from the Tabby merchant dashboard.
1. Enter them in Settings → Payments → Tabby, choose your region and switch the gateway on.
1. Register the webhook URL with Tabby, using the same secret you entered here.

[Read the guide in the docs →](https://zestcart.io/docs/payments/more-providers/?utm_source=github&utm_medium=readme&utm_campaign=tabby-gateway)

## Install

1. Install and activate the [ZestCart](https://github.com/zestcart/zestcart) plugin.
2. Download **zestcart-tabby-gateway.zip** from the [latest release](../../releases/latest) or from the [product page](https://zestcart.io/product/tabby/?utm_source=github&utm_medium=readme&utm_campaign=tabby-gateway).
3. In WordPress go to **Plugins → Add New → Upload Plugin**, choose the zip and click **Install Now**, then **Activate**.

Or install it in one click from **ZestCart → Add-ons** inside your store.

**Requires:** WordPress 6.7+, PHP 8.1+, ZestCart 0.1+.

## Setup and technical details

A free ZestCart add-on: take payments with [Tabby](https://tabby.ai), the buy-now-pay-later provider. Settings live in **Settings → Payments → Tabby**; no screen of its own.

### Where Tabby works

Tabby is BNPL for the Gulf, and this add-on offers it only for orders in:

| Region | Currencies | API host | Customer page |
|---|---|---|---|
| United Arab Emirates | AED | `https://api.tabby.ai` | `checkout.tabby.ai` |
| Saudi Arabia | SAR | `https://api.tabby.sa` | `checkout.tabby.sa` |

A store selling in any other currency is not shown Tabby at checkout at all. Tabby cannot settle a USD or EUR order, and an option that takes a payment it can never collect is worse than an option that is not there.

### One-off payments only — no subscriptions

**Tabby cannot be used for a ZestCart subscription.** It is one-off BNPL: there is no tokenisation API, no stored payment method, and no way to charge a shopper again without them. This add-on therefore declares `refunds` and `webhooks` and nothing else — `can_save_payment_method()` and `charge_renewal()` are left at the ZestCart defaults, which means:

- Tabby is never offered as a subscription payment method;
- if the subscription is switched to Tabby another way, the renewal is not charged automatically and ZestCart falls back to emailing the customer a payment link.

That is a property of the provider, not a missing feature.

### How payment works

1. The shopper chooses Tabby at checkout.
2. ZestCart creates the order, and this add-on calls `POST /api/v2/checkout` to create a Tabby **session and payment** in one go, then sends the shopper to the hosted page Tabby returns.
3. The shopper approves a plan on Tabby's page — its own credit check, its own SMS confirmation. The store never sees card data.
4. Tabby sends the shopper back to the store. The return URL carries **no proof of anything**, so this add-on ignores it, calls `GET /api/v2/payments/{id}`, and acts on the status Tabby reports.
5. Tabby's webhook does the same thing for a shopper who closes the tab before coming back.

An order is only ever marked paid from Tabby's own answer to that `GET`, never from a query string or a webhook body.

### Setup

1. **Get your keys.** In your Tabby merchant dashboard, copy the **secret key** and the **merchant code**.
   - Test keys start with `sk_test_`. Live keys start with `sk_`.
   - The **public key** (`pk_test_…` / `pk_…`) goes in its own **Public key** field: it is only for the Tabby messages on the store (below). Pasting it in the secret key field is caught when you save, because a `pk_` key authenticates no server call.
2. **Pick your region.** In ZestCart: **Settings → Payments → Tabby → Region** (Saudi Arabia by default). This is where your Tabby merchant account lives, not where the store is hosted. Tabby has no single sandbox host: the **key** decides test or live, and the **region** decides the host. Calling the wrong host for a key answers `403` or `404`, so a KSA key must use the KSA host and a UAE key the UAE host.
3. **Switch the gateway on** and save.
4. **Register the webhook** (below).
5. The payments list shows a *Test* badge while an `sk_test_` key is saved.

#### Registering the webhook

Tabby has **no webhook signature** — there is no HMAC to verify. Authentication works the other way round: you choose a secret, tell Tabby about it when you register the webhook, and Tabby echoes it back on every call in a header you name. This add-on expects that header to be **`X-Auth-Key`**.

1. In ZestCart, put a long random string in **Settings → Payments → Tabby → Webhook secret** (32 characters is a good length). Keep it to hand.
2. Register the webhook with Tabby, using your **merchant code** in `X-Merchant-Code`:

   ```bash
   curl -X POST 'https://api.tabby.ai/api/v1/webhooks' \
     -H 'Authorization: Bearer sk_test_…' \
     -H 'X-Merchant-Code: your-merchant-code' \
     -H 'Content-Type: application/json' \
     -d '{
       "url": "https://your-store.com/wp-json/zestcart/v1/webhooks/tabby",
       "header": { "title": "X-Auth-Key", "value": "the-same-long-random-string" }
     }'
   ```

   Use `https://api.tabby.sa` instead if your region is Saudi Arabia.

   The webhook URL is always:

   ```
   https://your-store.com/wp-json/zestcart/v1/webhooks/tabby
   ```

3. Send a test payment through. Without the secret the endpoint still works, but it will accept any caller that names a real payment, so set it.

> **Webhooks do not travel between environments.** A webhook registered with a **test** key only ever receives **test** payments. When you go live you must register the webhook **again** with the live key (and the live merchant code if it differs) — otherwise real payments will never reach the store. The same is true of switching regions: one webhook registration per region.

The add-on re-fetches the payment before acting on a webhook anyway, and checks the payment is the one filed against the order, so a forged or replayed call cannot mark an order paid. The secret is the outer door; that check is the inner one.

### Tabby messages on the store (promo snippets)

Tabby asks merchants to show its own "4 interest-free payments" messages, and this add-on draws them with Tabby's scripts (`tabby-promo.js`, `tabby-card.js`):

- **Product page:** under the price, above Add to cart. It follows the selected variant's price.
- **Cart:** under the total. It follows quantity changes and coupons.
- **Checkout:** a Tabby card under the Tabby option, shown only while Tabby is chosen, with the order total.

They need the **public key** (Settings → Payments → Tabby → Public key, `pk_test_…` or `pk_…`). Only the public key and merchant code reach the browser; a secret key pasted there is refused. They show only when Tabby is enabled and the shopper's currency is SAR or AED, and **Tabby messages on the store** turns them off. Subscription and external products get none.

### The 20-minute session

A Tabby checkout session is valid for **20 minutes**. The payment turns `EXPIRED` roughly ten minutes after that, and it is terminal — nothing can revive it, and the shopper has to start the checkout again.

A rejected or expired payment is final, so the order is marked **failed** (its stock goes back) with a note saying why, and a shopper coming back from Tabby lands on the order's pay page with "Your payment didn't go through", where they can choose another way to pay. Nothing was taken.

### Capturing the money

An `AUTHORIZED` payment is a **reservation, not money**. The default here is **Capture as soon as Tabby approves**, which captures the full order total.

The reason is Tabby's own rule: **Tabby captures whatever is left by itself 21 days after authorisation.** Waiting means the money arrives on Tabby's schedule instead of the store's, and a partial capture leaves Tabby to collect the rest later. A store that really wants to capture by hand can choose **Only authorise — capture later from the Tabby dashboard**; each such order gets a note saying so.

Capture is idempotent: the `reference_id` sent to Tabby is derived from the order and the amount, not from the clock, so a retry — by the webhook after the return page has already run, say — is the same capture rather than a second one.

### Refunds

Refunds go through `POST /api/v2/payments/{id}/refunds` from the order screen, partial or in full, and several partial refunds can follow one payment. The amount is sent as a decimal string in major units, and the `reference_id` is built from the order id, the amount already refunded and this amount, so a retried refund returns the refund that already exists instead of refunding twice, while a second refund of the same amount gets its own id.

### Amounts

Tabby takes amounts as **decimal strings in major units** — `"100.00"` for 100 SAR, not `10000`. This is the opposite of the Moyasar add-on, which takes the minor units ZestCart stores. The conversion lives in `amount()` in the gateway and is deliberately not shared with Moyasar: a shared helper would mean one thing in one add-on and the opposite in the other, and a wrong guess charges one hundredth (or a hundred times) the right amount.

### Files

- `src/class-tabby-gateway.php`: the gateway — checkout, return, webhook, refund, capture.
- `src/bootstrap.php`: registers it with `zestcart_payment_gateways`.
- `src/class-tabby-promo.php` + `assets/promo.js`: the Tabby messages on product, cart and checkout pages.
- `zestcart.json`: the add-on manifest (version checks, permissions, crash protection).
- `src/manifest-strings.php`: the manifest text, listed for translation tools.

Requires ZestCart 0.1, PHP 8.1 and WordPress 6.7.

## Changelog

### 1.1.0

- New: Tabby's messages on your store, as Tabby asks merchants to show them: a "pay later" line under the price on product pages (it follows the variant picked), under the cart total, and a card under Tabby at checkout while Tabby is chosen. Turn them on in the Tabby settings with your public key. Changed: the payment option is now called "Pay later with Tabby", Tabby's approved name. Fixed: a shopper Tabby turns down on its own page now comes back to the pay page with "Your payment didn't go through" and the order is marked failed, instead of waiting on "We're confirming your payment". Translated into French, Spanish, Russian and Arabic.

### 1.0.1

- Works with ZestCart 0.1.16, which renames its database tables to {prefix}zestcart_…; table names now come from ZestCart (older ZestCart versions still work).

### 1.0.0

- First release.

## Support

Questions or a bug? Open an [issue](../../issues) or ask on [zestcart.io/support](https://zestcart.io/support/?utm_source=github&utm_medium=readme&utm_campaign=tabby-gateway). Guides for every feature are in the [ZestCart docs](https://zestcart.io/docs/?utm_source=github&utm_medium=readme&utm_campaign=tabby-gateway).

## More from ZestCart

- [ZestCart](https://github.com/zestcart/zestcart): the free e-commerce plugin for WordPress
- [Free and paid add-ons](https://zestcart.io/add-ons/?utm_source=github&utm_medium=readme&utm_campaign=tabby-gateway): payments, shipping, marketing, bookings, subscriptions and more
- [Themes](https://zestcart.io/themes/?utm_source=github&utm_medium=readme&utm_campaign=tabby-gateway): store themes built for ZestCart
- [ZestCart One](https://zestcart.io/one/?utm_source=github&utm_medium=readme&utm_campaign=tabby-gateway): a complete store and website on your own hosting, no WordPress needed

## Licence

GPL-2.0-or-later. See [LICENSE](LICENSE). © ZestCart, [zestcart.io](https://zestcart.io/?utm_source=github&utm_medium=readme&utm_campaign=tabby-gateway).
