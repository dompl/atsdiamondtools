# Trade Outreach System: scope v1.0 (27 November 2026)

Client: ATS Diamond Tools (Paul). Internal record. Machine copy: `private/ats-trade-outreach/scope-v1.0.json`. Visible page: staging `/plans/trade-outreach-7k2m9q/` (PIN gated). Anything not listed under a feature ID is a new feature.

## TO-01 Plugin shell, menu and permissions
_Plugin and access_

A WordPress plugin called ats-trade-outreach, installed on the ATS site. It adds a "Trade Outreach" entry to the existing ATS admin menu. The admin screens use the same light look as the other ATS admin tools: green wave header band, a Menu dropdown to move between screens, full width layout.

Settings and rules:
- Menu screens: Dashboard, Companies, Sequences, Mailboxes, Replies, Suppression, Reports, Settings
- Capability "ats_to_view" for shop managers and administrators (read only)
- Capability "ats_to_manage" for administrators only (change settings, mailboxes, sequences, start and pause)

Acceptance criteria:
- [ ] Plugin activates with no errors and creates all tables
- [ ] Shop manager can open every screen but cannot save any setting or press Start/Pause
- [ ] Administrator can do everything
- [ ] Menu look matches the ATS admin tools on desktop and phone
- [ ] Deactivating the plugin stops all sending immediately; data is kept

## TO-02 Settings page
_Plugin and access_

One settings page that holds every setting named in this document, grouped by feature, each with a short plain-English help line. Secrets (API keys, mailbox passwords) are stored encrypted and shown masked.

Settings and rules:
- Every setting listed under TO-03 to TO-30 appears here, with the default shown
- Reset-to-default link per group
- Secrets masked, with a Replace button

Acceptance criteria:
- [ ] Each setting saves and survives a page reload
- [ ] No setting is editable by a shop manager
- [ ] Secrets are never visible in page source, exports or logs
- [ ] Invalid values (for example a daily limit of -5) are rejected with a clear message

## TO-03 Companies House search
_Company sourcing_

Finds limited companies from the free Companies House API using filters, and stores them as candidates. Only registered companies are imported; sole traders and ordinary partnerships are never imported.

Settings and rules:
- API key (free from Companies House)
- SIC codes to include (default 23700, 08110, 43330), editable list
- Status: active only (fixed on)
- Company types allowed: ltd, plc, LLP (others excluded)
- Region or postcode-prefix filter (for example "SE, TN, BR" or England only)
- Minimum company age in months (default 12)
- Maximum companies per run (default 500)
- Run now button and weekly auto-run on/off

Acceptance criteria:
- [ ] A run for SIC 23700 returns only active ltd/plc/LLP companies
- [ ] Companies outside the region filter are not saved
- [ ] Each company stores number, name, SIC codes, registered address, postcode, incorporation date and the run it came from
- [ ] API rate limit respected; a limit error pauses the run and resumes next time without losing progress
- [ ] The run report shows found, added, skipped (duplicate), skipped (filter)

## TO-04 Google Places connection, spend cap and counter
_Company sourcing_

The connection to the Google Places API (business listings), with a monthly spend cap and a request counter. The searches themselves are defined in TO-32 and TO-33.

Settings and rules:
- Google Places API key
- Search list: keyword plus area pairs, editable
- Radius in miles per search
- Monthly spend cap in pounds; searches stop when the cap is reached
- Request counter for the month, shown on Settings and Dashboard
- Maximum results per search

Acceptance criteria:
- [ ] A saved keyword and area pair returns businesses with name, address, website and phone where Google provides them
- [ ] The month counter increases with every request and resets on the 1st
- [ ] When the cap is reached, searches stop and an admin notice and email are shown
- [ ] Businesses already held (same website domain or phone) are not added twice

## TO-05 CSV import and export, trade directories
_Company sourcing_

Any list can be added by CSV file, including the Stone Federation member list obtained by Paul or the team. The whole company list can also be exported.

Settings and rules:
- Import: column mapping screen (name, website, email, phone, address, postcode, company number, source label)
- Source label saved on every imported row
- Export: filters by status, source, sequence, date

Acceptance criteria:
- [ ] A 500 row CSV imports in one go with a summary of added, duplicate, invalid
- [ ] Rows with no usable name or website are listed in a downloadable "rejected" file
- [ ] Export opens correctly in Excel (UTF-8 with BOM)
- [ ] Imported rows go through TO-06 to TO-09 like any other source

## TO-06 De-duplication and exclusions
_Cleaning the list_

Before anything is contacted, each company is checked so nobody is contacted twice and nobody who already buys from ATS, or who has opted out, is contacted.

Settings and rules:
- Duplicate key: Companies House number first, then website domain
- Existing customers: billing email domain and company name matched against WooCommerce orders (all time)
- Suppression list always applied (TO-22)
- Manual "never contact" tick per company

Acceptance criteria:
- [ ] Two records with the same company number or domain become one
- [ ] A company whose domain matches any WooCommerce billing email domain is marked "Existing customer" and excluded
- [ ] Free-mail domains (gmail.com, outlook.com and similar) are never used for a customer domain match
- [ ] A suppressed address or domain can never enter a sequence
- [ ] Each exclusion shows its reason on the company record

## TO-07 Website crawler
_Cleaning the list_

For each company with a website, fetches the home page and the contact and about pages and reads the email addresses published there.

Settings and rules:
- Pages fetched: home, plus links containing contact, about, get-in-touch, enquiries (maximum 4 pages per site)
- Respect robots.txt
- Delay between requests to the same site: at least 3 seconds
- Timeout per page: 10 seconds
- Identifying user agent with a contact URL
- Crawl concurrency (default 2 sites at once)
- Re-crawl a site no more than every 90 days

Acceptance criteria:
- [ ] A site that disallows crawling in robots.txt is skipped and marked "robots blocked"
- [ ] No site receives more than one request every 3 seconds
- [ ] Timeouts and errors are recorded, never retried more than twice
- [ ] Every address found stores the exact page URL it came from
- [ ] Addresses hidden in mailto links and plain text are found; images and PDFs are not read

## TO-08 Address rules (generic role addresses only)
_Cleaning the list_

Only shared business mailboxes are kept. Addresses that look like a named person are dropped, because the system targets companies, not individuals.

Settings and rules:
- Allowed prefixes (editable): info, sales, enquiries, enquiry, office, hello, contact, admin, orders, quotes, estimates, trade, support, team, mail
- Always dropped (editable): accounts, finance, hr, jobs, careers, recruitment, privacy, dpo, abuse, postmaster, webmaster, noreply, no-reply, press
- Personal-name addresses (for example john.smith@) are dropped
- If several allowed addresses exist for one company, the highest ranked is used (order of the allowed list)

Acceptance criteria:
- [ ] info@ and sales@ pass; john@ and j.smith@ are dropped
- [ ] accounts@ is dropped
- [ ] Dropped addresses are kept in the log with the reason but never contacted
- [ ] One company has at most one active contact address

## TO-09 Email verification
_Cleaning the list_

Each address is checked before sending so bounces stay low and the sending reputation is protected.

Settings and rules:
- Checks, in order: syntax, domain MX lookup, disposable domain list, catch-all detection, SMTP RCPT probe from the sending IP
- Probe rate limit per receiving domain (default 1 every 10 seconds)
- Statuses: valid, risky (catch-all or unclear answer), invalid
- Send risky addresses: off by default
- Re-verify an address older than 90 days before it is used

Acceptance criteria:
- [ ] A made-up address on a real domain is marked invalid
- [ ] A domain with no MX is marked invalid
- [ ] A catch-all domain is marked risky
- [ ] Only "valid" addresses can be added to a sequence unless the risky setting is switched on
- [ ] Probes come from the dedicated sending IP and stop for a domain that rate-limits or blocks them

## TO-10 Mailboxes
_Sending_

Eight mailboxes across two separate sending domains (four per domain), hosted on Paul's Plesk server (Postfix and Dovecot). Each domain sends from its own dedicated IP address. The plugin sends and reads mail through these mailboxes.

Settings and rules:
- Per mailbox: label, SMTP host, port, security, IMAP host, port, user, password (encrypted), from name, from address, signature (plain text), daily limit, warm-up schedule, on/off
- Test connection button (SMTP login and IMAP login)
- Status light: ok, paused by safeguard, off
- Each mailbox belongs to one of the two sending domains; the domain decides which dedicated IP it sends from
- Sending is spread round-robin across all healthy mailboxes on both domains
- Health and status are shown per mailbox and per domain

Acceptance criteria:
- [ ] Test connection reports SMTP and IMAP success or the exact failure
- [ ] A mailbox switched off, paused or unhealthy sends nothing and is skipped in the rotation
- [ ] Up to 8 mailboxes across 2 domains can be added; a ninth mailbox or a third domain is refused
- [ ] Every email shows the mailbox signature and the postal address
- [ ] Mail from each domain leaves from that domain's own dedicated IP, checked by the received headers of a test message
- [ ] Passwords cannot be read back from the admin

## TO-11 Warm-up schedule
_Sending_

A new sending domain starts small and grows. Each mailbox follows a schedule so the volume increases gradually.

Settings and rules:
- Start per mailbox per day: 5 to 10 (default 8)
- Increase: about 5 per day each week
- Target per mailbox per day: 30 to 50 (default 40)
- Overall target about 6,700 emails a month across all 8 mailboxes after warm-up
- Warm-up on/off per mailbox and a start date

Acceptance criteria:
- [ ] Day 1 limit equals the start value; the limit rises weekly until the target and then stays
- [ ] The day's limit shown on the Mailboxes screen is always the lower of schedule and manual limit
- [ ] Changing the target does not reset progress
- [ ] Monthly total on the Dashboard is within 10 percent of the schedule when no safeguard has paused sending

## TO-12 DNS and deliverability setup checklist
_Deliverability_

A guided checklist inside the plugin that checks the live DNS and shows green or red for each item. Setup is completed once for each of the two sending domains and each domain's dedicated IP.

Settings and rules:
- Per domain: SPF record including that domain's dedicated IP
- DKIM key 2048-bit for each domain
- DMARC record for each domain, starting at p=none and moved to p=quarantine after the first clean month
- Reverse DNS (PTR) of each dedicated IP set to mail.<that domain>
- MX records for each sending domain
- A simple holding web page on each sending domain naming ATS Diamond Tools, with the postal address and a link to the main site
- Google Postmaster Tools registered for each sending domain
- Microsoft SNDS registered for each dedicated IP

Acceptance criteria:
- [ ] Each item is checked live by DNS lookup and shows pass or fail with the value found
- [ ] The checklist cannot be marked complete while any DNS item fails
- [ ] A test message to a mail-testing address passes SPF, DKIM and DMARC
- [ ] Forward and reverse DNS of the IP match
- [ ] The holding page loads over HTTPS

## TO-13 Blacklist monitoring
_Deliverability_

Checks every day whether the sending IP or domain appears on the main blacklists.

Settings and rules:
- Lists checked: Spamhaus ZEN, SpamCop, Barracuda
- Check time (default 06:00)
- Alert email recipients

Acceptance criteria:
- [ ] A listing creates an alert email within 15 minutes of the check and an admin notice
- [ ] A listing automatically pauses sending (TO-23)
- [ ] The last 30 daily results are visible on the Dashboard
- [ ] A test mode can simulate a listing for handover testing

## TO-14 Sequences and steps
_Sequences_

An email sequence is step 1 plus up to two follow-ups. Delays between steps are counted in working days. Emails are plain text only: no images, no tracking pixels, and at most one link.

Settings and rules:
- Sequence name, active on/off, assigned mailboxes
- Steps: 1 to 3, each with subject, body, delay in working days after the previous step (default 4 and 6)
- Plain text only; images and HTML are not accepted
- Maximum one link per email
- Required footer: sender name, business name, postal address, opt-out line (added automatically)

Acceptance criteria:
- [ ] Saving a step with an image, HTML or two links is rejected
- [ ] The opt-out line and postal address are on every email and cannot be deleted by the editor
- [ ] Step 2 and 3 are only sent if there was no reply, bounce or opt-out
- [ ] Delays skip weekends and bank holidays
- [ ] Companies can be added to a sequence by filter (source, region, status valid) in batches

## TO-15 Merge fields and variants
_Sequences_

Each email is personal to the company and varies a little, so no two emails are identical.

Settings and rules:
- Merge fields: {company}, {town}, {first_name_if_known}
- If a merge field is empty a fallback is used (for example "your team")
- Variants: wording options in curly brackets within a step, one picked at random per send
- Welcome offer text supplied by Paul, held in one setting and merged as {offer}

Acceptance criteria:
- [ ] An email with an empty {town} never shows the raw field name
- [ ] Variants rotate; over 100 sends each variant is used at least once
- [ ] {first_name_if_known} is empty for all generic-address companies by default and falls back cleanly
- [ ] Preview shows the exact text that would be sent for a chosen company

## TO-16 Preview and test send
_Sequences_

Before a sequence goes live, the team and Paul can see and receive the emails.

Settings and rules:
- Preview with a chosen real company
- Test send to up to 3 addresses
- Test sends use the real mailbox but are not counted against limits and are logged as tests

Acceptance criteria:
- [ ] A test send arrives with the correct from name, signature and footer
- [ ] A sequence cannot be started until at least one test send has been made
- [ ] Test sends never create a company send record

## TO-17 Scheduler
_Sending_

Decides what is sent, when and from which mailbox. Driven by WordPress cron, which is triggered by a real server cron job every minute so it does not depend on site visits.

Settings and rules:
- Sending window: Monday to Friday, 08:30 to 17:00 UK time (editable)
- Random gap between sends: 60 to 300 seconds (editable)
- Per-mailbox daily limit and a global daily cap
- UK bank holidays skipped (list updated yearly, editable)
- Server cron command documented in the plugin
- Master Start/Pause switch

Acceptance criteria:
- [ ] No email is sent outside the window, at weekends or on a bank holiday
- [ ] Daily limits are never exceeded, including across a restart
- [ ] Gaps between sends from one mailbox are never shorter than the minimum
- [ ] The master Pause stops the next send within one minute
- [ ] Clock changes (GMT and BST) are handled correctly

## TO-18 Reply collection
_Replies_

Reads each mailbox every 10 minutes and links every incoming message to the company and send it belongs to.

Settings and rules:
- Poll interval: 10 minutes
- Matching: In-Reply-To and References headers first, then sender address
- Messages are kept in the mailbox and marked as read once processed
- Unmatched messages go to an "Unmatched" tab

Acceptance criteria:
- [ ] A reply to a sent email appears in Replies within 15 minutes, linked to the right company
- [ ] A reply stops any further steps for that company
- [ ] Unmatched mail is visible and can be linked by hand
- [ ] Failed IMAP logins raise an alert

## TO-19 Reply classification and interested list
_Replies_

Each reply is sorted by simple rules, and a person can always correct it. Interested replies are collected into one short list for Paul.

Settings and rules:
- Classes: interested, not interested, out of office, bounce, unsubscribe
- Rule lists per class, editable (for example "stop", "remove me", "not interested", "out of office", "delivery failed")
- Manual override per reply
- Interested list: company, contact address, reply text, date, one-click "Mark contacted", free-text notes

Acceptance criteria:
- [ ] Bounce messages are recognised from delivery status notices and the address is marked invalid
- [ ] Out of office replies do not stop the sequence and are not counted as replies
- [ ] Unsubscribe wording triggers TO-21 immediately
- [ ] Changing a class by hand updates the counts at once
- [ ] "Mark contacted" records who and when

## TO-20 Notification to Paul
_Replies_

An email to Paul for each interested reply, so nothing is missed.

Settings and rules:
- Recipient addresses (default Paul)
- Send immediately, or one daily digest at 09:00
- Email contains company, reply text and a link to the reply

Acceptance criteria:
- [ ] An interested reply produces one notification within 15 minutes
- [ ] No notification for other classes
- [ ] Switching to digest mode batches them into one email at 09:00

## TO-21 Opt-out handling
_Opt-out_

Anyone who says no is removed at once, in any of three ways.

Settings and rules:
- Reply with "no thanks" style wording, detected by TO-19
- One-click unsubscribe link in the footer, on a page on the sending domain
- List-Unsubscribe and List-Unsubscribe-Post headers on every email
- Confirmation page wording supplied by Paul

Acceptance criteria:
- [ ] The unsubscribe link works without login and without a second click
- [ ] The address and its domain are suppressed within one minute
- [ ] No further email is sent to a suppressed address, even if it is queued
- [ ] The headers are present on every sent email, checked on a test message

## TO-22 Suppression list
_Opt-out_

One list of addresses and domains that must never be emailed, shared with the rest of the ATS site.

Settings and rules:
- Fed by: opt-outs, hard bounces, spam complaints, manual add, CSV import
- Shared with the existing site option ats_rrw_unsub (both directions, so a person who unsubscribed from site emails is never contacted here)
- Pushed to the Brevo blacklist
- Search, add and remove (removal needs an administrator and a note)

Acceptance criteria:
- [ ] An address in ats_rrw_unsub is treated as suppressed here
- [ ] A new opt-out here appears in ats_rrw_unsub and in Brevo within 15 minutes
- [ ] Removing an entry records user, date and reason
- [ ] The suppression list is checked on every send, not only when queued

## TO-23 Automatic pause
_Safeguards_

The system protects the sending reputation by stopping itself.

Settings and rules:
- Pause a mailbox when its bounce rate is above 3% over the last 100 sends, and pause the whole domain when its combined rate is above 3%
- Health and auto-pause are tracked per domain: one domain pausing never stops the other domain
- A spam complaint pauses the domain it came from
- A blacklist listing pauses the domain whose IP or domain is listed
- Resume needs an administrator to press Resume after reading the reason

Acceptance criteria:
- [ ] A simulated 4 bounces in 100 pauses that mailbox
- [ ] A complaint pauses only the affected domain and emails an alert
- [ ] A blacklist hit on one IP pauses that domain only; the other domain keeps sending
- [ ] A paused item shows the reason, time and the figures that triggered it
- [ ] Nothing resumes by itself

## TO-24 Daily health email
_Safeguards_

A short email each morning showing that everything is healthy.

Settings and rules:
- Send time (default 07:30)
- Contents: sent yesterday, bounce rate, complaints, blacklist status, DNS check status, mailbox status, warm-up day, month spend on Google Places

Acceptance criteria:
- [ ] The email arrives every day including when nothing was sent
- [ ] A red flag line appears for any problem
- [ ] A missing email is itself visible: the Dashboard shows "last health email sent at"

## TO-25 Results tracking
_Results_

Shows what the contacted companies go on to buy, so the value of the system is clear.

Settings and rules:
- Match window: orders within 12 months of first contact
- Match by billing email domain, then by company name similarity (shown for confirmation)
- Manual link or unlink of an order to a company
- Revenue shown as order totals as in the shop

Acceptance criteria:
- [ ] A new order from a contacted company within 12 months appears against it within one hour
- [ ] Free-mail domains are never matched automatically
- [ ] Uncertain name matches are held for confirmation and not counted until confirmed
- [ ] Totals on the Dashboard equal the sum of matched orders

## TO-26 Dashboard
_Results_

One screen for the whole picture.

Settings and rules:
- Counters: companies found, verified, contacted, sent, delivered, bounced, replied, interested, opted out
- Orders and revenue from contacted companies
- Per mailbox and per sequence breakdown
- Date range filter, mailbox warm-up day, safeguard status, blacklist status
- Google Places request counter and month spend

Acceptance criteria:
- [ ] Every counter can be traced to a list of the underlying records
- [ ] Counts agree with the Reports export for the same date range
- [ ] Page loads in under 3 seconds with 10,000 companies

## TO-27 Reports and monthly summary
_Results_

Downloadable data and a monthly email summary.

Settings and rules:
- CSV export of companies, sends, replies, results, suppression
- Monthly summary email on the 1st at 08:00 to chosen recipients
- Summary in plain language: sent, replies, interested, orders and revenue, next month's volume

Acceptance criteria:
- [ ] Each CSV opens in Excel and matches the on-screen counts
- [ ] The monthly email arrives on the 1st and covers the previous calendar month
- [ ] Recipients can be changed in Settings

## TO-28 UK PECR and data protection
_Compliance_

The system is built to contact companies only and to be open about who is writing.

Settings and rules:
- Corporate subscribers only: limited companies, plcs and LLPs (TO-03); sole traders and partnerships excluded
- Generic role addresses only (TO-08)
- Every email carries sender name, ATS Diamond Tools company name, postal address and an opt-out line
- A written legitimate interest assessment held in the plugin (editable text, shown on the Settings page)
- Privacy notice line in every first email linking to the page on the sending domain, text supplied by Paul
- Reason and source stored for every contact

Acceptance criteria:
- [ ] A random sample of 20 sent emails all show identity, address and opt-out
- [ ] No contact exists without a source and a reason
- [ ] The privacy page on the sending domain loads and names the data held and how to opt out
- [ ] The legitimate interest note is present and dated

## TO-29 Data retention
_Compliance_

Old, unresponsive contacts are removed automatically.

Settings and rules:
- Retention: 24 months after last contact for companies that never replied (editable)
- Contacts who replied or bought are kept while the relationship continues
- Suppression entries are kept so they can never be re-added
- Monthly retention job with a log of what was removed

Acceptance criteria:
- [ ] A test record dated 25 months ago with no reply is removed by the job
- [ ] A suppressed address is still blocked after its company record is deleted
- [ ] The job log lists counts removed

## TO-30 Server setup
_Server_

The server work that makes sending possible.

Settings and rules:
- Two separate sending domains registered in the name of ATS, set up by the team
- Two additional IP addresses (one per domain) added to Paul's server by his hosting company
- Postfix configured so each domain sends only from its own dedicated IP, for the eight mailboxes only
- Dovecot mailboxes created for the eight addresses (four per domain)
- Real server cron calling WordPress cron every minute
- Backups of the plugin tables included in the existing server backups

Acceptance criteria:
- [ ] Mail from each domain's four mailboxes leaves from that domain's own IP and mail from the main domain is unaffected
- [ ] The main website, its shop emails and existing mailboxes continue to send and receive normally throughout
- [ ] A test message to Gmail and to Outlook reaches the inbox and passes authentication
- [ ] Rebooting the server does not stop the sending services or the cron

## TO-31 Activity log
_Server_

A readable log so any send, skip or pause can be explained later.

Settings and rules:
- Events: imported, verified, queued, sent, delivered, bounced, replied, classified, suppressed, paused, resumed, setting changed
- Each event has time, record, user (or system) and detail
- Log kept 24 months

Acceptance criteria:
- [ ] Any sent email can be traced from company to send to reply
- [ ] Setting changes show who changed what and when
- [ ] The log screen can be filtered by event type and company

## TO-32 Google business listings search (central, repeatable, UK-wide)
_Company sourcing_

The main source of companies. Searches Google business listings (Places API) by trade and area across the whole UK, returning business name, address, website and phone. Searches are repeatable: they run on a schedule and each run adds only businesses not already held. The website is then passed to the crawler (TO-07), which reads the email address.

Settings and rules:
- Run now button and scheduled auto-run (default weekly, on/off)
- Maximum new businesses per run
- Result stored with: place id, name, address, postcode, website, domain, phone, trade keyword, grid area, run id
- Businesses with no website are kept with phone only and are not emailed
- Search progress is remembered so each run continues across the UK grid without repeating itself until a full cycle is finished

Acceptance criteria:
- [ ] A run for one trade keyword and one grid area returns businesses with website and phone where Google provides them
- [ ] A second run adds only businesses not already held (same place id, website domain or phone)
- [ ] Runs stop when the monthly spend cap in TO-04 is reached and continue the next month
- [ ] Every stored business shows the keyword, area and run that found it
- [ ] Websites of new businesses are queued for the crawler automatically

## TO-33 Trade keyword lists and UK area grid
_Company sourcing_

Settings that decide what Google is asked. Keywords are grouped by trade, and the UK is divided into an editable grid of areas so every part of the country is covered in turn.

Settings and rules:
- Per-trade keyword lists, editable, each with on/off. Defaults: stonemasons, granite and quartz worktop fabricators, kitchen fitters, tilers, builders and groundworkers, landscapers, memorial masons, construction firms (anyone using diamond blades)
- UK area grid covering England, Scotland, Wales and Northern Ireland (default: every UK postcode area, including BT for Northern Ireland): list of towns or postcodes with a radius in miles per area, editable, with on/off per area
- Priority order for trades and areas
- Google monthly spend cap in pounds (also shown in TO-04)

Acceptance criteria:
- [ ] Adding a keyword or an area includes it in the next run without any other change
- [ ] Switching a trade or area off excludes it from the next run
- [ ] The grid default covers every UK region
- [ ] The Settings page shows the number of keyword and area combinations and the estimated requests for one full cycle

## TO-34 Companies House cross-check of Google results
_Cleaning the list_

Each business found through Google is looked up on Companies House by name and address. Only limited companies, plcs and LLPs are kept; sole traders and partnerships are excluded, in line with the corporate-only rule in TO-28.

Settings and rules:
- Match on company name and postcode, with a confidence score
- Matched: company number, status and type are stored; active ltd, plc and LLP only
- Unmatched or non-limited businesses: marked "Not a company" and never emailed
- Uncertain matches go to a short review list for confirmation
- Companies House rate limit respected

Acceptance criteria:
- [ ] A plumber trading as a sole trader is marked "Not a company" and excluded
- [ ] An active ltd company matched by name and postcode gets its company number stored
- [ ] Dissolved or dormant companies are excluded
- [ ] Uncertain matches are not emailed until confirmed
- [ ] Each business shows the match result and reason

## TO-35 Monthly new companies feed
_Company sourcing_

Every month the system fetches companies newly incorporated in the target SIC codes from Companies House, so the pool grows without anyone doing anything. New companies then go through the same clean-up and verification as every other source.

Settings and rules:
- Runs on the 2nd of each month (editable) and also available as Run now
- SIC codes to include (default 23700, 08110, 43330 plus any added in Settings)
- Region filter, as in TO-03
- Maximum new companies per month
- Website found by Google lookup (TO-32) where the company has one

Acceptance criteria:
- [ ] A run adds only companies incorporated since the last run
- [ ] Companies already held are not added twice
- [ ] Each new company stores the source "monthly feed" and the month
- [ ] The run report shows found, added, skipped, and companies awaiting a website

## TO-36 Re-contact of non-responders
_Sequences_

Companies that received the full sequence and never replied can be contacted once more after a gap. Anyone who opted out, bounced or complained is never contacted.

Settings and rules:
- Re-contact on/off (default on)
- Gap before re-contact in months (default 6, editable)
- Maximum re-contacts per company: 1 (fixed)
- A separate re-contact sequence, written and approved like any other
- Never re-contacted: opt-outs, bounces, complaints, existing customers, anyone who replied

Acceptance criteria:
- [ ] A company with no reply 6 months after its last step is queued once for the re-contact sequence
- [ ] No company is ever re-contacted twice
- [ ] A company in the suppression list is never queued
- [ ] Changing the gap setting applies to companies not yet queued
- [ ] The re-contact count is shown on the company record

## Data tables
- `to_companies`: id, companies_house_no, name, website, domain, phone, address, postcode, region, sic_codes, source, status (candidate, verified, in_sequence, replied, customer, excluded), exclusion_reason, existing_customer, first_contacted_at, last_contacted_at, created_at
- `to_contacts`: id, company_id, email, role_prefix, source_url, verify_status (valid, risky, invalid), verified_at, catch_all, dropped_reason, created_at
- `to_mailboxes`: id, label, from_name, from_address, smtp_host, smtp_port, imap_host, imap_port, user, password_enc, signature, daily_limit, warmup_start, warmup_target, warmup_started_at, state (on, off, paused), paused_reason, paused_at
- `to_sequences`: id, name, active, mailbox_ids, created_at
- `to_steps`: id, sequence_id, position (1 to 3), subject, body, delay_working_days
- `to_sends`: id, company_id, contact_id, sequence_id, step_id, mailbox_id, message_id, variant_used, scheduled_for, sent_at, status (queued, sent, delivered, bounced, failed), is_test
- `to_replies`: id, send_id, company_id, mailbox_id, message_id, received_at, body, class (interested, not_interested, out_of_office, bounce, unsubscribe, unmatched), class_by (rule, user), contacted_at, contacted_by, notes
- `to_suppression`: id, type (email, domain), value, reason (opt_out, bounce, complaint, manual, import), added_at, added_by, removed_at, removed_by, removal_note
- `to_events`: id, event_type, company_id, send_id, mailbox_id, user_id, detail, created_at
- `to_orders_link`: id, company_id, order_id, matched_by (domain, name, manual), confirmed, order_total, order_date
- `to_runs`: id, source (companies_house, google_places, csv), params, found, added, skipped_duplicate, skipped_filter, started_at, finished_at

## Acceptance tests
- T-01 Install and uninstall (TO-01, TO-02): Activate plugin, check tables and menu, deactivate, confirm sending stops and data stays.
- T-02 Sourcing (TO-03, TO-04, TO-05, TO-32, TO-33, TO-34, TO-35): Run Companies House for SIC 23700 in one region; run Google listings for two trades in two areas twice (second run adds nothing already held); cross-check results against Companies House; run the monthly feed; import a 50 row CSV. Counts match the run reports and the spend counter.
- T-03 Clean list (TO-06, TO-07, TO-08, TO-09): Seed 10 known test companies (2 existing customers, 2 duplicates, 2 with personal-name addresses, 2 invalid, 2 good). Only the 2 good ones reach "valid".
- T-04 Mailboxes and DNS (TO-10, TO-12, TO-30): Connection test passes for all 8 mailboxes; DNS checklist all green; mail-tester score 9 or above; headers show the correct dedicated IP for each domain. Simulate a pause on one domain and confirm the other keeps sending.
- T-05 Sequence and preview (TO-14, TO-15, TO-16): Build a 3 step sequence, preview with a real company, test send to Dom and Paul, confirm footer, address and unsubscribe link.
- T-06 Scheduler (TO-11, TO-17): Run a 2 hour live window with a limit of 5; confirm gaps, limits, window and no weekend sending (clock simulated for weekend).
- T-07 Replies (TO-18, TO-19, TO-20): Send a test email to a test company and reply with each of: interested, not interested, out of office, bounce, unsubscribe. Classes and the notification are correct.
- T-08 Opt-out (TO-21, TO-22): Use the unsubscribe link and a "no thanks" reply; confirm suppression, Brevo push, ats_rrw_unsub sync and no further queued sends.
- T-09 Safeguards (TO-13, TO-23, TO-24): Simulate bounces, a complaint and a blacklist listing; confirm pauses, alerts, and the daily health email.
- T-10 Results (TO-25, TO-26, TO-27): Create a test order from a contacted company domain; confirm it is matched and shown; export CSVs and compare to the dashboard.
- T-11 Compliance and re-contact (TO-28, TO-29, TO-31, TO-36): Re-contact a test company after the gap and confirm an opt-out is never queued. Check 20 sample emails, the privacy page, retention job on a dated test record and the activity log trace.
- T-12 Existing site unaffected (TO-30): Place a test order and send a test shop email; confirm the main site, shop emails and mailboxes are normal and fast.

## Handover checklist
- [ ] All 36 features pass their acceptance criteria and T-01 to T-12 are signed off
- [ ] DNS checklist all green and DMARC at p=none, with a diary note to move to p=quarantine after one clean month
- [ ] Google Postmaster Tools and Microsoft SNDS registered and access given to Paul
- [ ] Companies House, Google Places and Brevo keys entered and stored encrypted
- [ ] Eight mailboxes (four on each of two domains) created, tested and warm-up started
- [ ] Paul has approved the final email copy, welcome offer and privacy page wording
- [ ] Server cron running and documented; backups include the plugin tables
- [ ] Paul has a login with view access, and a short plain-English guide to the Dashboard and the interested list
- [ ] Handover note listing every setting and its default value

## Assumptions
- Paul supplies the welcome offer wording, the privacy page text and the unsubscribe confirmation text.
- Paul approves the email copy for every step before the first send.
- Paul's hosting company adds two IP addresses (one per sending domain) to his server and sets their reverse DNS.
- The two sending domains are registered in ATS's name and ATS controls their DNS, or the team is given access to edit it.
- Paul's server has capacity for eight more mailboxes and the sending software, using his existing server.
- The Companies House API key is free and is requested by the team on ATS's behalf.
- A Google Places API key with billing enabled is supplied on ATS's Google account, and the monthly spend cap in TO-04 is set by Paul.
- Reply handling, calls and quotes to interested companies are done by Paul and his team.
- Estimated results are industry averages for business cold email. They are estimates and not a guarantee of any figure.
- The system contacts UK limited companies only, using two sending domains, eight mailboxes and one welcome offer at a time. Sourcing is ongoing, with new companies added every month.
- The Stone Federation list is added by CSV where Paul or the team can obtain it.
- Delivery means the system is installed, set up, tested and sending has been started in its warm-up schedule within 10 days of the start date.

## Not included in version 1.0 (internal only, never shown on the page)
- LinkedIn outreach
- SMS messages
- Phone dialler or call scripts
- Integration with any CRM
- Computer-written emails (all copy is written and approved by people)
- More than one brand
- A/B testing beyond the wording variants in TO-15
- More than 8 mailboxes or more than 2 sending domains
- Paid data providers or purchased lists
- HTML or image emails, open or click tracking
- Personal-name (non-role) addresses or sole traders and partnerships
- Replying to prospects automatically
