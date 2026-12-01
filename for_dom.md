# For Dom

Everything waiting on Dom rather than on code. Newest first; each section says exactly what to do.

## Ask Paul to have bounced emails resent (1 December)
Paul's "inbox full" was really bounces: frogserver greylisting (5 min, server-wide) was turning away senders that retry from changing IPs (Coremail supplier "Re: December Order" 30 Nov, SendGrid, 75 rejections on 1 Dec). Turned OFF for atsdiamondtools.co.uk only, 1 Dec 15:00 (`plesk bin grey_listing --update-domain atsdiamondtools.co.uk -status off`; undo with `-status on`). Mailbox itself is 4.3 of 25 GB. Tell Paul to ask anyone whose email came back to resend. Mail certificate (expired Feb 2024) replaced 1 Dec 15:03 with a Let's Encrypt wildcard (*.atsdiamondtools.co.uk, DNS check via frogserver, auto-renews), verified on 465/587/993.

## Tell Paul about the privacy policy change (1 December)
Added "Our own visit statistics" to the Privacy Statement & Cookie Notice on live and staging (for the visitor journeys tracker): what is recorded, nothing typed or screen, kept 90 days on ATS's site only, may link to an order, consent and the Cookie settings link, cookie ats_jid (30 min) and session storage ats_jq. Backup ai-backups/privacy-journeys-20261201. Tell Paul what changed and why when you're ready.

## Visitor journeys tracker: go for production? (30 November, settled 1 December)
Deployed by Dom 1 Dec 08:13 (backup ai-backups/journeys-20261201-0813). Verified: plugin 1.1.0, 4 tables, script on pages, weekly report cron Mon 7 Dec 07:00. Undo: journey-prod/rollback-prod.sh.
Built and tested on staging: WooCommerce > Visitor journeys (timeline of each visit that did not buy, the likely reason, funnel by device and source, this week vs last, weekly reports, CSV). No screen recording; only visitors who accept analytics cookies. Monday 07:00 summary emails you (live site only).
- To go live: `bash /var/www/vhosts/rfsdev.co.uk/private/ats-sales-investigation/journey-prod/deploy-prod.sh dry`, then the same without `dry`. It backs up the current mu-plugin, copies 1.1.0, creates the tables, clears WP Rocket. Rollback: `bash rollback-prod.sh journeys-<stamp>` (name printed at the end).
- Code is on branch `journey-tracker` (not merged). It adds a `mu-plugins/` folder to the theme repo: do not merge it before checking `gulp dist` would not copy that folder into the theme.
- Staging has 9 test visits tagged `jt-...-r1` and test order 198236 (cancelled, in the bin). Fine to leave.

## Facebook plan, TikTok videos and the £25 Google Ads ask (30 November)
In the same Gmail draft to Paul (now 10 sections). Nothing changed on ads; these wait on Paul's reply, then you:
- **Google Ads:** if Paul replies "yes", raise "ATS Shopping - Proven Sellers" to £25/day. Check return weekly; step back to £17 if under £4 per £1.
- **Facebook ads:** Paul picks £3/day retargeting (past visitors only) or pause. Prospecting off either way. You change it in Ads Manager.
- **Plan page:** https://atsdiamondtools.rfsdev.co.uk/plans/facebook-plan-r8v3kw/ (PIN in the email draft; staging, noindex, cookie 30 days). 56 daily posts 1 Dec-25 Jan + 112 images, advice tab, 8 TikTok/Reels videos, zips. Assets served gated from private/ats-fb-plan/out. Cost £0 (HTML renders, no AI images, Paul's wallet untouched).
- **Prod copy (optional):** kit + steps in private/ats-fb-plan/prod-kit/README.md. Not deployed.
- **TikTok:** Paul opens the account himself; when he sends the username, add the TikTok link to the footer.
- UTM: facebook/social/fb-plan-w1..w8, tiktok/social/tiktok-v1..v8. Read in GA4 Traffic acquisition.

## Findings email to Paul: send the Gmail draft (30 November)
Gmail draft "Your website: the last two weeks, what's live and what's next" (replaces the 8 days one) to Paul: findings, everything live, Black Friday numbers, Google Ads, what to expect and when, what's next, his questions (FREE24 pop-up, trading-since year) and recommendations (Google Business Profile, small-order postage). Read it and send.

## Batches 2 and 3 live (30 November, settled 30 November)
You ran both at 20:32 and 20:33. Verified live: trust strip, Rubi line "Looking for Rubi? Try our own range" (Paul's wording), 4 new categories, guides, blog page, address fields shown, review email active. M14 stays £12.10 (Paul). Backups ai-backups/seo-batch2-20261130-2032 and seo-batch3-20261130-2033; undo with each kit's rollback-prod.sh. Still to do: tap through checkout once on a phone (do not pay) to check Apple Pay and Google Pay.

## Code pushed (30 November, settled 30 November)
Theme master pushed to GitHub (batch 2, header/checkout fixes, specs). ats-ai-portal, rfs-ai-seo and brevo redesign branches pushed, not merged. red-frog-video, ats-trade-outreach and the API portal have no GitHub remote, so they are committed locally only. Google Ads D-U-N-S item removed: ads back on since 24 Nov at £17 a day.

## Social images live and Paul told (28 November, settled 30 November)
Live on prod 30 Nov (backup ai-backups/rf-video-images-20261130); the images email went to Paul 30 Nov and he replied. Price per image is set on key 40 in the portal if it needs changing.

## Free delivery amount (30 November, settled 30 November)
Dom: free delivery is £200 ex VAT. Delivery page (prod + staging) and the images profile now say £200; the shop rule was already £200. Backup prod ai-backups/delivery-200-20261130. The "£175 or £200?" draft to Paul was binned.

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

## Cookie banner: waiting on Paul's written sign-off (12 November)

Paul asked for the banner to be removed. The sign-off email "Cookie banner removal: your confirmation needed" went to him on 12 November and he has not replied on that thread (checked 18 November). The banner is still live and stays until he replies with the confirmation wording. When he does, forward it or say so and the banner comes off.

## Microsoft Clarity project ID (11 November)

The Clarity loader is live on prod but idle. Accept the Clarity invite, then pass on the project ID (a short code from the Clarity project's settings). It goes into the `ats_wns_clarity_id` option, and it only loads after a visitor accepts analytics cookies.
