# ATS AI Portal: generators on the API portal, OpenAI images, one top-up page

Date: 2026-10-16. Status: approved in chat (Dom), implementation via writing-plans.

## 1. Goal

Paul's WordPress admin runs three AI generators: the rfs-ai-seo content and
image tools and the Brevo email campaign generator. Today they hold their own
OpenAI and Gemini keys, keep two separate local credit ledgers, and each has
its own Stripe "buy credits" page. This work moves all of them onto Red Frog's
API portal gateway (api-portal.rfsdev.co.uk), switches image generation from
Gemini to OpenAI, gives each generator its own markup on the portal, and
replaces the two credit pages with one AI Credits page where Paul tops up a
single wallet by card.

Success: every AI call Paul makes goes through the gateway with a purpose
label, is charged at the agreed markup, draws down one wallet that starts at
£0, and can be topped up from one page. No provider keys, multipliers or
credit maths remain on the WordPress side.

Decisions already made:

- Markups: Images ×10, Email ×10, Content ×50.
- Old balances are not carried over. The wallet starts at £0.
- Top-ups: Stripe Checkout on Red Frog's Stripe account. Dom seals the Stripe
  keys himself with `wp ats secret set`.
- Brevo's email images move to OpenAI too. Gemini goes completely.
- Content generator keeps its separate pages; they gain controls (section 6).

## 2. Architecture

```
WP admin (Paul)
 ├─ rfs-ai-seo             content + images ─┐
 ├─ brevo-campaign-gen     email copy+images ─┼─► ats-ai-portal (new) ─► gateway ─► OpenAI
 └─ AI Credits page (ats-ai-portal) ◄─ Stripe Checkout (Red Frog) ─► POST /v1/topups
```

Three plugins, three git repos (each plugin directory is its own repo):

| Plugin | Version | Role |
|---|---|---|
| `ats-ai-portal` (new) | 1.0.0 | Gateway client, sealed secrets, wallet balance, AI Credits page, Stripe top-up |
| `rfs-ai-seo` | 2.0.0 | Content and image generators, calling OpenAI only through `ats-ai-portal` |
| `brevo-campaign-generator` | 1.6.0 | Email generator, calling OpenAI only through `ats-ai-portal` |

Both generator plugins check `class_exists(\RedFrogStudio\AtsAiPortal\Portal::class)`
on load and show an admin notice (and disable their generate buttons) when the
portal plugin is missing.

## 3. Portal side

Client 4 "ATS Diamond Tools" with three keys and one top-up token:

| Key name | Markup | Wallet | Used by |
|---|---|---|---|
| ATS Images | 10 | own wallet (the shared one) | rfs-ai-seo Image Generator |
| ATS Email | 10 | shares ATS Images | everything Brevo does: copy, hero image, product images |
| ATS Content | 50 | shares ATS Images | rfs-ai-seo descriptions, short descriptions, SEO meta, alt text, AI Trainer |

Max charge per request stays at the portal default. Markups exist only on the
portal; nothing on the WordPress side multiplies or caps a price.

Creation follows the portal's sealed-secret rule: a vite-node script calls
`createKey` / `createTopupToken`, the values are captured into shell variables,
shape-checked with a regex, and piped with `printf %s` into
`wp ats secret set <name>` on staging and production. They never appear in
chat, git, logs, wp-config.php or any plain file.

Request headers on every gateway call:

- `Authorization: Bearer <key for the feature>`
- `X-Purpose`: one of the values in section 4.3
- `X-Reference`: the product ID, campaign ID or job reference

Response headers used: `X-Balance-GBP` (wallet after the call), `X-Charged-GBP`
(this call's charge). A 402 means out of credit.

## 4. `ats-ai-portal` plugin

A port of `wicked-ai-portal` (Wicked Coatings), namespace
`RedFrogStudio\AtsAiPortal`, WP-CLI prefix `ats`, option prefix
`ats_ai_portal_`. Ported unchanged where it already does the job; the Wicked
names are swapped for ATS names.

### 4.1 `Portal` (gateway client)

- `base()`: gateway URL (`https://api-portal.rfsdev.co.uk`), filterable.
- `openai_url(string $path)`: `base() . '/openai/v1/' . $path`.
- `key(string $feature)` for `images`, `email`, `content`; `has_key()`.
- `headers(string $feature, string $purpose, string $reference = '')`: the three
  request headers above. Purpose is clipped to 64 characters.
- `observe(array|WP_Error $response)`: stores `X-Balance-GBP` in the option
  `ats_ai_portal_balance` (with a timestamp) and returns the charged amount.
- `refusal(int $status, $body)`: maps 402 to `WP_Error('ats_portal_out_of_credit')`
  whose message links to the AI Credits page; other gateway errors keep their
  OpenAI-shaped message.
- `balance()`: the cached figure; `account()`: `GET /v1/account` (balance,
  activity, topups), cached for 60 seconds.
- `topup(float $credit, string $reference, float $paid, string $note)`:
  `POST /v1/topups` with the top-up token, `key` = the Images key id (the 12
  characters after `rfs_`). Failures are queued in `ats_ai_portal_topup_queue`
  and retried by a 10-minute WP-Cron event (`send_job` / `flush` / `deliver`
  as in Wicked). The gateway is idempotent on `reference`, so retries are safe.

### 4.2 `Secrets`, `SecretCli`, `PortalCli`, `Log`

Same scheme as Wicked: secrets encrypted at rest in a single option using a
key derived from the site's salts; `wp ats secret set|has|delete <name>`
reads the value from sealed stdin and never echoes it. Names:
`gateway_key_images`, `gateway_key_email`, `gateway_key_content`,
`portal_topup_token`, `stripe_secret`, `stripe_webhook`.
`wp ats portal account|balance|flush` for smoke tests. `Log` writes to the
WooCommerce log source `ats-ai-portal` (no secrets, no prompts).

### 4.3 Purpose values

| Purpose | Key | Where |
|---|---|---|
| `ats:image:product` | images | rfs-ai-seo Image Generator (single and bulk) |
| `ats:content:description` | content | long description (meta box and bulk) |
| `ats:content:short-description` | content | short description (meta box and bulk) |
| `ats:content:meta` | content | SEO title and meta description |
| `ats:content:alt-text` | content | alt text generator |
| `ats:content:trainer` | content | AI Trainer |
| `ats:email:copy` | email | Brevo subject lines, body, product blurbs |
| `ats:email:hero-image` | email | Brevo main email image |
| `ats:email:product-image` | email | Brevo product image |

### 4.4 Credits bar

`do_action('ats_ai_portal_credits_bar')` renders a slim bar: current balance,
"Top up" link to the AI Credits page, and a "Test mode" badge when the Stripe
key is a test key. Both generator plugins call it at the top of every
generator page and in the product meta box. A site-wide dismissible admin
notice appears when the balance is under £5.

## 5. AI Credits page and Stripe top-up

Top-level admin menu "AI Credits" (slug `ats-ai-credits`, dashicon
`tickets-alt`), capability `manage_options` (filterable).

Page contents, top to bottom: balance (large), tier cards, recent activity
(last 25 gateway charges: date, purpose in plain English, reference, charged),
top-ups (date, paid, credited, status).

Tiers (pay → credited): £10 → £10.00, £25 → £26.25 (5% bonus), £100 → £115.00
(15% bonus). Held in a `TIERS` constant, same shape as Wicked.

Flow (Wicked's `StripeTopUp` and `AdminPage`, raw Stripe HTTP, no SDK):

1. Tier button posts to `admin-post.php?action=ats_ai_topup` with a nonce.
2. `create_checkout()` creates a Checkout Session on Red Frog's account:
   mode `payment`, one GBP line item, `client_reference_id` =
   `ats-<home host>-<uuid>`, metadata `tier`, `credit_gbp`, `site`;
   `success_url` returns to the page with `ats_stripe=success&session_id=
   {CHECKOUT_SESSION_ID}`, `cancel_url` with `ats_stripe=cancel`. The session
   id is stored in `ats_ai_portal_topups` (last 50) as `pending`.
3. On return, `confirm()` fetches the session; when `payment_status` is
   `paid` it calls `Portal::topup(credit, session_id, paid, 'Stripe top-up')`
   and marks the record `delivered` (or `queued` if the gateway was down).
4. `check_pending()` on each page load re-checks pending sessions younger
   than 24 hours, so an abandoned return still credits.
5. Webhook `checkout.session.completed` at REST route
   `ats-ai-portal/v1/stripe`, signature checked with `stripe_webhook`, runs
   the same confirm path. Dom creates the endpoint in the Stripe dashboard and
   seals the signing secret.

Test mode is detected from the `sk_test_` prefix. Stripe emails Paul the
receipt; WordPress does not generate invoices.

## 6. Generator changes

### 6.1 rfs-ai-seo 2.0.0

- `class-openai-client.php`: base URL from `Portal::openai_url()`, headers from
  `Portal::headers('content', $purpose, $product_id)`; every caller passes its
  purpose. Text models stay `gpt-4o` and `gpt-4o-mini`.
- `class-image-generator.php`: Gemini replaced by `gpt-image-1` on
  `/openai/v1/images/edits` (multipart: product photo as `image[]`, prompt,
  `size`, `quality`), purpose `ats:image:product`, feature `images`. The
  returned base64 PNG goes through the existing upload, attach and
  set-as-product-image path. Prompt building is unchanged apart from removing
  Gemini-specific wording.
- Settings page: API key fields and the Gemini model list are removed. Image
  settings become quality (`low`/`medium`/`high`, default `medium`) and size
  (`1024x1024`, `1536x1024`, `1024x1536`, default square). A new "Content
  defaults" section holds the fields from section 6.3.
- Removed: `class-credits-manager.php`, `class-stripe-client.php`,
  `credits-page.php`, the Buy Credits menu item, `check_spending_cap()`,
  the `ats_gx_topup` handler, all reads of `RFS_AI_SEO_OPEN_AI_KEY`,
  `RFS_AI_SEO_GEMINI_KEY`, `RFS_AI_SEO_GPT_MULTIPLIER`,
  `RFS_AI_SEO_GEMINI_MULTIPLIER`, `RFS_AI_SEO_MULTIPLYER`, `RFS_AI_SEO_CAP`,
  `RFS_AI_SEO_TOPUP_SECRET`.
- `class-usage-logger.php` stays. `calculate_cost()` is replaced by the
  charge the gateway returned (`X-Charged-GBP`), so Usage Statistics shows
  real money. Dashboard credit widgets read `Portal::balance()`.
- Upgrade routine on version change: delete `rfs_ai_seo_credits_*`,
  `rfs_ai_seo_image_model`, `rfs_ai_seo_gemini_*` and Stripe options.
- AJAX responses for bulk jobs include `charged_gbp` and `balance_gbp`.

### 6.2 brevo-campaign-generator 1.6.0

- `class-bcg-openai.php`: gateway URL and `Portal::headers('email',
  'ats:email:copy', $campaign_id)`.
- `class-bcg-gemini.php` replaced by `class-bcg-images.php` with the same two
  public methods, `generate_main_email_image()` and `generate_product_image()`,
  on `gpt-image-1` `/openai/v1/images/generations` with purposes
  `ats:email:hero-image` and `ats:email:product-image`. `BCG_AI_Manager`'s
  constructor takes `?BCG_Images` where it took `?BCG_Gemini`.
- Removed: `class-bcg-credits.php`, `class-bcg-stripe.php`,
  `class-bcg-credits-table.php` (table creation only; existing tables are left
  in place and dropped by `uninstall.php`), `page-credits.php`,
  `bcg-stripe.js`, the Credits menu item, `credit-widget.php` (replaced by the
  credits bar), and the `bcg_openai_api_key`, `bcg_gemini_*`, `bcg_credit_*`,
  `bcg_stripe_*` settings and their JS.
- `get_credit_cost()` and `has_sufficient_credits()` go. `get_credit_balance()`
  returns the wallet figure in pounds; every "N credits" label becomes
  "£x.xx". A 402 from the gateway stops the campaign step with the portal's
  out-of-credit message.
- Upgrade routine on version change deletes the removed options.

### 6.3 Content generator controls (pages stay separate)

Settings → "Content defaults": tone (`professional` / `friendly` /
`technical`, default professional), long description target length in words
(default 150), short description length in sentences (default 2), company
name and business context (existing), "include a features list" toggle
(default on).

Description and Short Description bulk pages gain, above the existing
category filter and search: the credits bar; tone and length overrides
(prefilled from defaults); a "skip products that already have content"
toggle (default on); an estimate line "about £x per product, based on your
last 20" once there is history. Each row shows its charge as it completes
and a running total sits next to the Stop button. On 402 the run stops and
the status line shows the out-of-credit message with a Top up button.

Product meta box (description and short description): tone, length and
focus keywords (prefilled from the Yoast focus keyword when present). Generated
text lands in the existing preview panel as editable text with Apply and
Discard, and the current Restore (previous content) stays.

Prompt builders accept the new inputs: `build_description_prompt()` and
`build_short_description_prompt()` take tone, length, keywords and the
features toggle alongside the product data.

## 7. Error handling

- Gateway unreachable or 5xx: generators report "AI service unavailable, try
  again" and bulk runs pause on the current row (resume button), nothing is
  charged.
- 402: out-of-credit message with link; bulk stops cleanly.
- 400 from OpenAI (bad image, policy refusal): shown per product, run
  continues.
- Stripe paid but gateway down: top-up queued, retried every 10 minutes,
  shown as "processing" on the page; nothing is lost because the portal is
  idempotent on the session id.
- Missing secrets: the credits bar says "Not connected" and generate buttons
  are disabled, with the CLI command named in the admin notice.

## 8. Rollout

1. Create the portal client, keys and token; seal into staging and production.
2. Build and activate `ats-ai-portal` on staging; Dom seals the Stripe test
   key, then the live key, with `! wp ats secret set stripe_secret`.
3. Deploy rfs-ai-seo 2.0.0 and brevo-campaign-generator 1.6.0 on staging;
   remove the old constants from staging wp-config.php.
4. Production: rsync the three plugins, activate `ats-ai-portal`, remove the
   old constants, only after Dom's go-ahead. Backups of the replaced plugin
   folders go in `ai-backups/ai-portal-20261016/` on prod.
5. Delete the Gemini key from Google AI Studio and the old OpenAI key from
   the OpenAI dashboard once production is confirmed working.

## 9. Testing

- `php -l` on every changed file; `node --check` on changed JS.
- `wp ats portal account` on staging shows client 4 with £0.
- First generate attempt returns the 402 path and the Top up link (natural
  zero-balance test).
- Stripe test-mode top-up end to end: page → Checkout → return → portal shows
  the credit → balance updates; webhook delivery checked in the Stripe
  dashboard; a replayed webhook is reported as duplicate, not double-credited.
- One real call per purpose on staging (description, short description,
  meta, alt text, trainer, product image, email copy, hero image, product
  image); the portal activity log shows each under the right key and markup
  and `X-Charged-GBP` matches the row shown in WordPress.
- Bulk description run of 3 products with "skip existing" on and off.
- Brevo: generate a full campaign on staging, confirm both image types land
  in the media library and the preview, send a test via the Brevo API.
- Deactivate `ats-ai-portal` on staging: both generators show the notice and
  disable their buttons; reactivate.
