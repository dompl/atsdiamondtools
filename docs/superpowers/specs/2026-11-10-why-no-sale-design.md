# Why No Sale: abandonment tracking + Clarity

Date: 2026-11-10 · Owner: Dom · Status: approved design, awaiting spec review

## Purpose

ATS gets more visits than last year but fewer orders, and phones convert at 3.2% against 4.7% on computers
(Aug to Oct 2026). Dom needs to see where and why people who start buying don't finish, so fixes go where
they matter. Readers: Dom only (an admin report, not a client-facing one).

Success: within a week of going live Dom can answer "what stopped the last N abandoned checkouts" by device,
with real counts, and jump into Clarity recordings of the sessions that hit errors.

## Constraints

- Must respect the live cookie banner (`mu-plugins/ats-cookie-consent.php`, cookie `ats_consent`,
  `window.atsLoadDeferred` holds clarity.ms until analytics consent).
- WP Rocket page cache: anything per-visitor on cached pages runs in the browser.
- No personal data stored: no names, emails, IPs, addresses or typed field values.
- Classic checkout (not blocks). HPOS off. Table prefix `XMTBGX_`.
- Ships as a mu-plugin (no `gulp dist`). Staging first; prod only on Dom's go-ahead.

## Components

`mu-plugins/ats-why-no-sale.php` (loader) + `mu-plugins/ats-why-no-sale/`:

| File | Job |
|---|---|
| `class-store.php` | Table create/upgrade (dbDelta, version option), `insert()`, `purge_older_than(90)`, report queries |
| `class-server-events.php` | WooCommerce hooks that write server events |
| `class-rest.php` | `POST /wp-json/ats-wns/v1/e` beacon endpoint for browser events |
| `class-report.php` | Admin page WooCommerce → Why no sale, Clarity ID setting |
| `class-clarity.php` | Prints the Clarity loader through `atsLoadDeferred`; masks checkout |
| `wns.js` | Browser layer (checkout field + exit tracking), only after analytics consent |

Each class is usable on its own; `Store` is the only one touching the DB.

## Data

Table `{prefix}ats_wns_events`:

| Column | Notes |
|---|---|
| `id` bigint PK | |
| `created_at` datetime (UTC) | indexed |
| `sid` char(16) | first 16 hex of `hash_hmac('sha256', WC customer/session id, wp_salt())`; indexed |
| `device` enum phone/tablet/desktop | from user agent |
| `event` varchar(24) | see below; indexed |
| `detail` varchar(255) | error text / field name / path; emails replaced with `[email]`, digits runs ≥6 with `[n]` |
| `value` decimal(10,2) | basket subtotal ex-VAT at the time, nullable |
| `source` varchar(32) | google / google-ads / facebook / email / ai / direct / other, from sbjs/attribution cookie or referrer |
| `layer` enum server/browser | |

Retention: daily WP cron `ats_wns_purge` deletes rows older than 90 days.

Bots: skip when the user agent matches the common bot list (bot|crawl|spider|facebookexternalhit|meta-externalagent|HeadlessChrome|Lighthouse) or there is no WC session.

## Events

Server layer (every visitor, uses WooCommerce's own session, which is strictly necessary; no new cookies):

| event | hook | detail |
|---|---|---|
| `cart_add` | `woocommerce_add_to_cart` | product name |
| `checkout_view` | `template_redirect` when `is_checkout()` and not order-received, once per session per hour | |
| `checkout_error` | `woocommerce_add_error` filter, only during `wc-ajax=checkout` | the notice text (stripped of HTML) |
| `payment_failed` | `woocommerce_order_status_failed` | gateway id + last order note, trimmed |
| `order_placed` | `woocommerce_checkout_order_processed` | order total ex-VAT in `value` |

Browser layer (`wns.js`, runs only when `ats_consent` grants analytics; loaded on all front-end pages but
sends only for sessions with a basket, detected by the `woocommerce_items_in_cart` cookie):

| event | when | detail |
|---|---|---|
| `field_last` | `pagehide` on checkout without submitting | name attribute of the last focused field + seconds on page |
| `client_error` | a `.woocommerce-error`, `.woocommerce-NoticeGroup` or Stripe error element appears | its text |
| `exit_page` | `pagehide` on any page except checkout, when the basket is not empty | path only, no query string |

Sent with `navigator.sendBeacon` as JSON. The endpoint accepts only these three event names, caps
`detail` at 255 chars, derives `sid` and `device` server-side (never trusts the client), and rate-limits
to 30 events per sid per 10 minutes via a transient.

## Report

WooCommerce → Why no sale (`manage_woocommerce`). Range 7 / 30 / 90 days.

1. Funnel by device: sessions with `cart_add` → `checkout_view` → tried to pay (any `checkout_error`,
   `payment_failed` or `order_placed`) → `order_placed`. Counts and step-to-step %.
2. Top checkout errors (server + client), grouped by text, split by device.
3. Last field before leaving checkout (count, median seconds).
4. Top exit pages for basket-holders.
5. Abandoned baskets: sessions with `cart_add` and no `order_placed` within 48h. Value, products,
   device, source, furthest step, last error.
6. Footnote: browser rows only cover visitors who accepted analytics cookies (shows the share).

## Clarity

- Setting "Clarity project ID" on the report page (option `ats_wns_clarity_id`), empty = off.
- Loader printed in `wp_footer` via `window.atsLoadDeferred('https://www.clarity.ms/tag/<id>')`, so the
  banner holds it until analytics consent (existing rule in the consent plugin).
- Checkout and account forms get `data-clarity-mask="true"` so typed values are never recorded.
- On a client or server checkout error, `clarity('set','ats_checkout_error', <short text>)` tags the session.
- Paul's privacy/cookie policy needs a line about Clarity before the ID is entered (flag to Dom).

## Error handling

- Every hook wrapped so a tracking failure never blocks checkout (try/catch, silent, `error_log` once).
- If the table is missing, `Store::insert` creates it once then retries; otherwise drops the event.
- `wns.js` wrapped in try/catch; no dependency on jQuery.

## Testing (staging)

Playwright at 390px and 1280px:
1. Consent declined: add to basket, open checkout, submit with missing fields, leave. Expect server rows
   (`cart_add`, `checkout_view`, `checkout_error`), no browser rows, no clarity.ms request.
2. Consent accepted: same flow. Expect `field_last` + `client_error`, and the Clarity script requested
   once an ID is set (test ID).
3. Bot user agent: no rows.
4. Report page renders with the seeded rows; abandoned basket list shows the test sessions.
5. Purge: rows older than 90 days removed by the cron callback.
6. A normal test order still completes and writes `order_placed`.

## Out of scope

Paul-facing report, email digests, session replay of our own, A/B testing, changes to GA4.

## Build notes (2026-11-10, staging)

Changes from the design above, made during the build:

- **Beacon endpoint** is `?wc-ajax=ats_wns` (`WC_AJAX::get_endpoint`, hook `wc_ajax_ats_wns`) rather than a REST route, so the WooCommerce session (and therefore the sid) is loaded. Returns 204; 30 beacons per sid per 10 minutes.
- **Leaving the page** is detected on `pagehide` *and* `visibilitychange → hidden` (iPhone Safari often skips `pagehide`), once per page. A tab switch can therefore log a `field_last`/`exit_page` for someone who later orders; the report excludes any sid with `order_placed`.
- **`field_last.value`** holds seconds on the checkout page.
- **`client_error`** is only logged for payment-box messages (card fields). WooCommerce notices are already logged server-side as `checkout_error`; on the page they only tag the Clarity recording (`ats_checkout_error`).
- **`payment_failed.detail`** is the gateway id plus the newest order note that is not WooCommerce housekeeping (status changed, email, stock).
- **Abandoned baskets** = sids with a `cart_add`, no `order_placed`, and no activity for 1 hour (not 48h), latest 100.
- **Clarity ID** is saved on the report page (option `ats_wns_clarity_id`); saving purges the WP Rocket cache.
- **Testing headless Chromium**: keepalive beacons sent while a page unloads carry the browser's real UA (`HeadlessChrome`), which the bot filter drops. Launch with `--user-agent=…` to test.

Tested on staging at 390px and 1280px: consent declined (server rows only, no clarity.ms), accepted (browser rows, Clarity loads), Googlebot UA (no rows), checkout validation errors, order placed once across processing→completed, payment failed with gateway note, 90-day purge, report render.
