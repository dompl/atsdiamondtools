# For Dom

Everything waiting on Dom rather than on code. Newest first; each section says exactly what to do.

## Batch 2 (trust, mobile, checkout, search) ready for your go (30 November)
Built and tested on staging, branch `sales-recovery-batch2`, nothing pushed, prod untouched. Deploy kit: /var/www/vhosts/rfsdev.co.uk/private/ats-sales-investigation/batch2-prod/ (run `bash deploy-prod.sh dry` first, then `bash deploy-prod.sh`; add `ATS_B2_REVIEW_EMAIL=1` to switch on the review-request email). Needs from you:
- Say go for prod (it is an rsync of 8 theme files plus one setting).
- Held review: memory says comment 172808 (product 167012) is waiting in moderation on prod. I was not allowed to read prod, so please open WooCommerce > Products > Reviews (or Comments, Pending) and approve it if it is genuine. Not approved by me.
- Review-request email: say yes to switching it on (it only emails customers 12 days after an order is completed, forward only).
- Trust strip: it shows tracked and signed for delivery, 14 day returns, UK based in Kent, secure payments. If you want "Trading since 2012" added, confirm the year with Paul (only a customer quote on the About page says it).
- Search: "Rubi" now shows our tile blades with the line "We do not sell Rubi products". Confirm you are happy with that wording. Exit-intent pop-up still says free postage over 100 pounds with code free24, which clashes with the delivery rule: decide whether to retire it.
- Express pay buttons (Apple/Google Pay) cannot be rendered in a headless browser: please tap through checkout once on a real phone after deploy (do not complete payment).

## Free delivery amount and M14 price: two calls (30 November)
(1) The live shop gives free UK delivery from £200 ex VAT (WooCommerce rule, and the basket bar says £200), but the Delivery page says "over £175 net". Customers between £175 and £200 are charged when the page says free. Pick one figure (or ask Paul in the findings email) and I fix the page or the rule. (2) The merged M14 to Hex Adapter keeps £12.10 (the hidden copy was £11.00). Say if it should be £11.00.

## SEO batch 1 live (30 November, settled 30 November)
Live on prod 30 Nov: 56 redirects, 85 titles/metas, homepage H1, thin pages noindexed, M14 duplicate merged. Verified on the live site. Backup ai-backups/seo-batch1-20261130-1642; undo `bash /var/www/vhosts/rfsdev.co.uk/private/ats-sales-investigation/batch1-prod/rollback-prod.sh seo-batch1-20261130-1642`.

## Trade outreach built on staging: what you must provide before go-live (30 November)
The tool is built and tested on staging only (plugin `ats-trade-outreach`, branch `trade-outreach-build`, manual in its docs/manual.md, screenshots in /var/www/vhosts/rfsdev.co.uk/private/ats-trade-outreach-shots/). It is hidden from Paul: only Red Frog users can see it, and a test logs in as Paul and proves nothing shows. Nothing is deployed to prod and no email has ever been sent. To go live you need to provide:
- 2 sending domains, 2 dedicated IPs with reverse DNS `mail.<domain>`, and their SPF, DKIM and DMARC records (the tool has a checker and exact record text).
- 4 mailboxes per domain (8 in all) with passwords and SMTP and IMAP hosts.
- A Companies House API key (free).
- A Google Places API key with billing on and a monthly cap. Check the 3p per search estimate against Google's current pricing first.
- The real postal address for the email footer, the privacy page text and its web address, and the offer wording from Paul.
- Your sign-off of the legitimate interest assessment (drafted in the tool, Legal screen).
- Paul's agreement before he is shown anything. Then add `ATS_OUTREACH_LIVE_SENDING` to prod wp-config only, and take Paul off the deny list.
- A short real-key test run: Companies House and Google responses and a real mailbox (reading replies) are only tested against sample data so far.
Staging also has ATS_OUTREACH_ENABLED in wp-config and a 2-line nav filter in the ats-ai-portal plugin (uncommitted there).

## Review social images on staging, then decide on prod (28 November)
Built on staging only: Make images, All images and About your business, inside the AI Video page. Portal side is live (new worker api-portal-social, key pk 40 with markup 30, backup in portal backups/social-20261128-1434). Decide: (1) price, a one-image AI-background post cost Paul about 1.41 pounds and a site read about 1.06 (markup 30 as asked, change on the key if too high); (2) whether to roll the plugin and key to prod. Both repos are on branch social-images, not pushed.

## Images email to Paul: send the Gmail draft (30 November)
The images add-on is live on prod since 30 Nov (red-frog-video social-images files + key 40 sealed, backup ai-backups/rf-video-images-20261130). The Gmail draft "New: social media images on your website" to Paul is now true; send it when ready.

## ATS AI redesign (Bugpot look): check staging, then OK to go live (27 November)
All ATS AI admin screens restyled on staging only: light Bugpot look, wave header band, "Menu" dropdown, full width. Screenshots in /var/www/vhosts/rfsdev.co.uk/private/ats-ai-redesign-shots/. Say "put the AI redesign live" to copy these together (plugins folder): ats-ai-portal assets/admin.css, tour.css, nav.css, nav.js, wave.html, src/AdminPage.php; rfs-ai-seo admin/css/admin.css; brevo-campaign-generator admin/css/bcg-admin.css, admin/views/partials/plugin-header.php, partials/wave.html. Backups in private/ats-ai-redesign-backup-20261127.

## Trade outreach proposal: send the Gmail draft to Paul (27 November, system now built, see above)
Gmail draft "Up to £43,000 a year in new trade sales: a plan for ATS" to Paul is ready (£2,340 in 2 payments, 2 domains + 2 IPs + 8 mailboxes). Delete older drafts titled "Grow your trade sales" or "Up to £16,000". The detailed PIN page (PIN 2026) on staging is only for after he says yes. Before building: add two extra IPs to Paul's server in IONOS (one per sending domain), set each reverse DNS to mail.<that domain>. You cover the £10 a year domain; the email mentions no running costs.

## Brevo credits before Cyber Monday (27 November)
Paul's plan allows 29,960 emails for 11 Nov to 11 Dec. If transactional sends count, BF (11,533) + winback + CM (11,533) gets close. Check the remaining credits in the Brevo dashboard before Sun 29 Nov 18:00.

## Cyber Monday fix (26 November, settled 26 November)
Copied to live 26 Nov after your go; Paul sent the corrected test. Summary email to Paul is a Gmail draft waiting for you to send.

## Black Friday + Cyber Monday emails (26 November, settled 26 November)
Settled: deal, pop-up and images live on prod 26 Nov (switch on at midnight Fri). Black Friday email queued in Brevo for 07:00 Fri 27 Nov (11,533 people, moved from 07:30 at your request); Cyber Monday queues itself Sun 29 Nov 18:00 for 07:30 Mon. Christmas moved to 8 Dec. To cancel a queued send: `wp ats-campaign cancel --campaign=blackfriday` (or cybermonday) on prod.

## Bugpot terms pop-up over every ATS staging admin page: start the bugpot-meet session to fix it (25 November)

The Bugpot Support "Our support terms have changed" pop-up (mu-plugin bugpot-support.php 1.5.1) covers every wp-admin page on ATS staging, not just Support. The bugpot-mobile-for-clients session declined: the plugin lives in /var/www/vhosts/rfsdev.co.uk/bugpot-meet on branch teammate-meet (84 commits ahead, another session's work), and no bugpot-meet session is running. Start or resume the bugpot-meet session and ask it to show the gate only on the Support page or chat, then check other sites on 1.5.1.

## AI Video: live on the site, tell Paul when you're ready (25 November, settled 26 November)

Deployed to production 26 November (ATS AI > AI Video, key 39, brand settings copied, backup note in prod ai-backups/rf-video-20261126). Preview check fixes are live on the portal. Paul has not been told; no paid video has been made on live yet.

## Video key for ATS: create it in the API Portal and choose the markup (25 November, settled 25 November)

Settled: Dom chose x10 and asked Claude to create it. Key 39 "ATS Video" on client 4, video task only, raw access off, draws on Paul's wallet (key 13). It is sealed into the staging plugin by pipe, never shown.

## Returns and terms: legal call on the refund wording, then OK to go live (21 November, draft to Paul 23 November)

Paul's 19 November reply asked to remove "or of you showing us proof that you have sent it, whichever is sooner" and "or develops a fault". Both are removed from the staging Returns page; the Terms page (section 7) still has the proof wording, so the two pages disagree. The proof wording is the law for consumers (Consumer Contracts Regulations 2013, reg 34(5)), and reg 34(13) writes it into the contract whatever the page says. A reply asking Paul to choose (keep the line or remove it) is drafted in Gmail (23 November), waiting to be sent. When he answers, set both pages to match his choice and say OK to put the Returns page and new Terms live (prod has no Returns page and still has the September Terms).

## Google Ads paused: enter Paul's D-U-N-S details when he replies (19 November)

Google paused Ads account 252-130-3207 on 19 November because advertiser verification is incomplete. The email asking Paul for the details ("Google Ads paused: I need your D-U-N-S number") went to him on 19 November. When he replies, open https://ads.google.com/aw/policy/account (Admin > Policy > Account), Start task on "Provide your Dun & Bradstreet info", and enter the name, address and number exactly as on his D&B record. Only an account admin can do this. Google allows 3 tries before it switches to asking for company documents, and says review takes up to 5 working days.

## Commit and push the theme repo (12 November)

The theme repo (dompl/atsdiamondtools) has two uncommitted edits, both already live on prod and staging since 7 and 9 November: `src/header.php` (the `ats_head_start` hook the cookie banner needs) and `src/woocommerce/checkout/form-checkout.php` (the checkout "Log in" popup fix). There are also 5 local commits not pushed (specs plus the mini-cart hook, ce26249). The Bugpot team's automatic fixing stays off for ATS until these are in. Say "commit and push the theme" and it is done. Pushing runs no GitHub jobs (this repo has no workflows).

## Cookie banner: waiting on Paul's written sign-off (12 November)

Paul asked for the banner to be removed. The sign-off email "Cookie banner removal: your confirmation needed" went to him on 12 November and he has not replied on that thread (checked 18 November). The banner is still live and stays until he replies with the confirmation wording. When he does, forward it or say so and the banner comes off.

## Microsoft Clarity project ID (11 November)

The Clarity loader is live on prod but idle. Accept the Clarity invite, then pass on the project ID (a short code from the Clarity project's settings). It goes into the `ats_wns_clarity_id` option, and it only loads after a visitor accepts analytics cookies.
