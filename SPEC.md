# SPEC: Performant Private Analytics

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-private-analytics` (free on WordPress.org: yes, not found on the plugin API 2026-12-25) |
| Status | approved 2026-12-25 |
| Category | site-health-performance |
| Last updated | 2026-12-28 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-private-analytics.md` (figures of 2026-12-25) |
| Prefix | `perfanalytics_` (options, hooks, tables); namespace `Performant\PrivateAnalytics`; REST `performant-private-analytics/v1` |

## 1. One-liner

See which pages people read and where they came from. No cookies, no IP addresses stored, nothing sent to anyone.

(117 characters.)

## 2. The problem and who has it

A site owner wants to know which pages are read and which sites send visitors, without adding a third-party tracker, a cookie banner or a heavy plugin. The analytics plugins they try either slow the site and fill the database, hold basic reports back, or count in ways they can't trust.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Site owner or blogger | See views per day, top pages, top referrers | Numbers on the screen after one visit; no setup; the site stays fast |
| Agency or developer | A private stats screen on client sites with no consent banner and no data leaving the site | No cookies, no personal data, tiny on the page, clean uninstall |
| Shop owner | Which pages and referrers bring traffic | The same, on a WooCommerce store, with page caching on |

## 3. Evidence: the pains we fix

Review titles read 2026-12-25 on the wordpress.org review lists (`?filter=1` and `?filter=2`) of the named plugins; details in the research file.

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | Slow site and database load: "Poor performance on large site", "Last update to version 5.4 made the site slow and causing 503 errors", "Slowed my website down", "Satura la base de datos y la CPU" | [WP Statistics reviews](https://wordpress.org/support/plugin/wp-statistics/reviews/?filter=1), [SlimStat reviews](https://wordpress.org/support/plugin/wp-slimstat/reviews/?filter=1), [Burst reviews](https://wordpress.org/support/plugin/burst-statistics/reviews/?filter=1) | 0 queries on the page; the count is buffered and flushed in batches; one row per day and page (F1, F8, §10) |
| P2 | Basics behind a paywall: "Premium feature to view pages by VIEW COUNT?", "Lacks too much on free version" | [WP Statistics reviews](https://wordpress.org/support/plugin/wp-statistics/reviews/?filter=2), [Burst reviews](https://wordpress.org/support/plugin/burst-statistics/reviews/?filter=2) | Views, top pages, top referrers, ranges and export are all in this plugin (F3, F5) |
| P3 | Wrong or missing numbers: "Not accurate at all!", "Confused! Numbers Do Not Add Up!", "Installed – tracked nothing" | [WP Statistics reviews](https://wordpress.org/support/plugin/wp-statistics/reviews/?filter=1), [Independent Analytics reviews](https://wordpress.org/support/plugin/independent-analytics/reviews/?filter=1), [SlimStat reviews](https://wordpress.org/support/plugin/wp-slimstat/reviews/?filter=1) | Counts work with page caching (the beacon); the screen says what is counted and what isn't; totals always equal the sum of rows; a status line shows when counting is stuck (F1, F4, F7) |
| P4 | Leaves a mess on uninstall: "Leaves junk upon uninstall", "Doesn't uninstall properly; destroyed site", "unable to uninstall" | [WP Statistics reviews](https://wordpress.org/support/plugin/wp-statistics/reviews/?filter=1), [Burst reviews](https://wordpress.org/support/plugin/burst-statistics/reviews/?filter=1), [Independent Analytics reviews](https://wordpress.org/support/plugin/independent-analytics/reviews/?filter=1) | Uninstall removes every table, option, event and file (F9) |
| P5 | Lost data after an update: "Used to be great, now all data is gone" | [Independent Analytics reviews](https://wordpress.org/support/plugin/independent-analytics/reviews/?filter=1) | Versioned migrations tested from every release; deactivate keeps data (§14) |

## 4. Competitors and our angle

Figures from the WordPress.org plugin API, 2026-12-25 (from the research file; not re-read for this spec).

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [WP Statistics](https://wordpress.org/plugins/wp-statistics/) | 500,000+ | 2026-12-13 | 4.1 (765) | Many reports | 20% of ratings 1–2★; slow on large sites; marketing campaigns and custom post type tracking are paid add-ons |
| [Burst Statistics](https://wordpress.org/plugins/burst-statistics/) | 200,000+ | 2026-12-22 | 4.9 (196) | Privacy wording, clean dashboard | UTM campaigns and country data in paid plans; a review reports database and CPU load |
| [Independent Analytics](https://wordpress.org/plugins/independent-analytics/) | 100,000+ | 2026-12-23 | 4.8 (169) | Detailed reports | Campaigns, outbound-link and download tracking, real-time in Pro |
| [Statify](https://wordpress.org/plugins/statify/) | 100,000+ | 2026-12-19 | 4.8 (51) | Small; stores date, source and target only; nothing gated | Views only, few reports |
| [Matomo Analytics](https://wordpress.org/plugins/matomo/) | 100,000+ | 2026-09-15 | 4.6 (178) | Full analytics suite | Large; much more than the basic job |
| [Koko Analytics](https://wordpress.org/plugins/koko-analytics/) | 70,000+ | 2026-12-21 | 5.0 (249) | Its page says under 1 KB added to pages, no cookies, a collection endpoint that bypasses WordPress | Deeper reporting in an optional Pro |
| [SlimStat](https://wordpress.org/plugins/wp-slimstat/) | 60,000+ | 2026-12-20 | 4.8 (816) | Detailed visit logs | Reviews report slowness and 503 errors |
| [Plausible Analytics](https://wordpress.org/plugins/plausible-analytics/) | 10,000+ | 2026-12-08 | 5.0 (29) | Plausible's script and stats in wp-admin | Data is kept on Plausible's servers, not the site |

**Our angle in one sentence:** the small, honest counter: views and referrers stored as one row per day on the site itself, nothing personal, nothing sent out, and no cost on the page beyond a script under 1 KB.

**Parity with the closest competitor's free version.** Closest in scope: Statify (views only, nothing gated) and Koko Analytics (small, no cookies). Rows below are only what the research file records from their pages on 2026-12-25; their full free feature lists were not re-read for this spec (§15, question 6).

| Their free version | Ours (v0.1 / later / not doing) | Where (§ or F-number) |
| --- | --- | --- |
| Statify: page views counted per day, with source (referrer) and target (page) | v0.1 | F1, F2 |
| Statify: stores only date, source and target; no personal data | v0.1 (we store less: referrer domain only, never the full referrer URL) | §6, §9 |
| Koko: no cookies | v0.1 | §6 rule 2 |
| Koko: under 1 KB added to pages | v0.1 (budget ≤ 1,024 bytes) | §10 |
| Koko: collection endpoint that bypasses WordPress | later: v0.1 uses a REST route (works on every host and on multisite) and measures its cost; a lighter endpoint only if the measurement asks for it | §9, §10, §15 question 1 |
| Unique visitors (several competitors) | not doing in v0.1: needs a hash of IP and user agent, which some readings of GDPR treat as personal data | §7 |
| Koko: collection endpoint that bypasses WordPress (same row as above, the later part) | not in v0.2: it needs a file placed outside the plugin, which changes install and uninstall; the measurement in §15 question 1 does not ask for it. Left to the owner's decision | §15 question 1 |
| 404 and search-result pages (the §7 line "not counted in v0.1") | **v0.2** | F11 |
| Multisite network roll-up (the §11 line "No network roll-up in v0.1") | **v0.2** | F12 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | private analytics |
| Tags (up to 5) | analytics, statistics, privacy, page views, google analytics alternative |
| Other phrases for the readme | privacy friendly analytics, wordpress analytics no cookies, cookieless analytics, referrers, top pages |

How these were chosen: from the leaders' own taglines and the research's seed searches. Search volumes were not measured.

## 6. Must never

On top of STANDARDS.md §1. The category norm (Statify, Koko) is the same or stricter, so none of these leaves the product worse than its users expect.

1. **Never store an IP address, user agent, full referrer URL, query string, or any per-visit row.** Only aggregate counts per day: page path with views; referrer domain with views. The user agent is read in memory for bot filtering and dropped.
2. **Never set a cookie** or write to `localStorage` or `sessionStorage`.
3. **Never send anything off the site.** The beacon posts only to the site's own address. No outside request of any kind (STANDARDS N4).
4. **Never add a database query to a public page** (the page that carries the beacon). The beacon's own request is budgeted separately (§10).
5. **Never load the beacon on wp-admin, the login page, feeds, REST or AJAX responses, previews, the customiser, or for logged-in users** (logged-in users can be counted only when the owner switches it on).
6. **Never let a table or the buffer grow without bound:** retention, hard row caps and a buffer cap (STANDARDS N8).
7. **Never say "GDPR compliant"** in the plugin, the readme or the screen. Say what it does: no cookies, no IP stored, nothing sent.
8. **Never count silently wrong:** when counting stops (buffer full, flush failing, table missing), the screen says so with the cause and fix (STANDARDS N10).
9. **Never call them "visitors" or "users".** The screen says "views" and "referrers".

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| Beacon on public pages, under 1 KB, inline, no cookies | yes |
| Views per page per day; views per referrer domain per day | yes |
| Bot filtering (user agent list in memory, `navigator.webdriver`) | yes |
| Screen: views per day (chart and table), top pages, top referrers, date range, totals, table size, counting status | yes |
| Export to CSV (pages and referrers, chosen range) | yes |
| Clear all data | yes |
| Retention setting with hard row caps | yes |
| Count logged-in users (off by default) | yes |
| Privacy policy suggestion text | yes |
| Copy diagnostics (CORE C8) | yes |
| Uninstall removes everything | yes |
| **v0.2:** Count 404 and search-result pages (off by default; own table, own lists) | **v0.2** |
| **v0.2:** Network roll-up screen for multisite (totals per site, read only) | **v0.2** |

The 0.1.0 release ships the **v0.2** rows as well (F11 and F12, each off or absent unless its setting is on or the site is multisite). The labels show which rows were planned for v0.2.

**Not doing (v1), and why:**
- Unique visitors, sessions, bounce rate, time on page: need per-visit or per-person data (§6 rule 1).
- Countries, devices, browsers: need the IP or user agent kept (§6 rule 1).
- Campaign (UTM) parameters, outbound-link and download tracking, e-commerce revenue: outside the basic job.
- Real-time view: the flush runs once a minute; the screen says when it last ran.
- A dashboard widget, admin-bar item or email report: design-guidance 6 and STANDARDS N13.
- Importing data from other analytics plugins.
- 404 and search-result pages: not counted in v0.1 (**v0.2:** F11, off by default).

## 8. User flows and acceptance criteria

1. **F1. A view is counted.** Visitor opens a public post → the beacon posts once → the next flush adds 1 to that day and page.
   - [ ] Given a published post at `/hello-world/` and a logged-out visitor, when the page loads, then exactly one POST goes to `/wp-json/performant-private-analytics/v1/hit` on the site's own host, and no request goes to any other host.
   - [ ] Given that POST, when the flush runs, then the row for (today in the site's time zone, `/hello-world/`) has `views` one higher, and no other table changed.
   - [ ] Given the page at `/hello-world/?email=a@b.test&utm_source=x#top`, then the stored path is `/hello-world/`: no query string, no fragment.
   - [ ] Given the page served from a page cache (no PHP run for the page), then the view is still counted.
   - [ ] Given the response, then no `Set-Cookie` header and no cookie, `localStorage` or `sessionStorage` entry is written by our code.
2. **F2. A referrer is counted.**
   - [ ] Given a visitor arrives from `https://news.example.test/story?id=5`, when the flush runs, then the referrer row for (today, `news.example.test`) has `views` one higher, and `/story` and `id=5` are stored nowhere.
   - [ ] Given the referrer is the site's own host, then no referrer row changes (an internal click).
   - [ ] Given no referrer, then the row for (today, `(direct)`) changes.
   - [ ] Given `www.news.example.test`, then it is stored as `news.example.test` (leading `www.` removed, lower-case).
3. **F3. Read the screen.** Dashboard → Analytics.
   - [ ] Given 30 days of data, when the owner opens the screen, then it shows total views for the range, a chart and a table of views per day, the top 20 pages and the top 20 referrers with views, each list with "Show more".
   - [ ] Given ranges "7 days", "30 days" (default), "90 days", "12 months" and a custom start and end, when one is chosen, then every number on the screen is for that range, and the total equals the sum of the per-day table.
   - [ ] Given no data yet, then an empty state says counting has started, that logged-in users are not counted, and that the first numbers appear within a few minutes.
   - [ ] Given a user without the view capability (default `manage_options`), then the menu item is hidden and the REST routes return 403.
   - [ ] Given the chart, then the same numbers are available as a table to keyboard and screen-reader users (WCAG 2.2 AA, STANDARDS §8.5).
4. **F4. Counting status.**
   - [ ] Given no flush is overdue (the buffer is empty, or the last flush ran less than 15 minutes ago), then the status line is green: "Counting. Last updated n minutes ago." (before the first flush with no views: "Counting. No views yet.").
   - [ ] Given no flush for more than 15 minutes while the buffer is not empty, then the status line is amber, names WP-Cron as the cause and links the fix guide.
   - [ ] Given the buffer reached its cap, then the status line is red: "Counting is paused: the buffer is full because updates have not run", with the fix; new hits are dropped, not stored.
   - [ ] Given the tables are missing or failed to create, then the status line is red with the cause and a "Repair tables" button.
5. **F5. Export.** Analytics → Export.
   - [ ] Given a range, when the owner presses "Export pages (CSV)" or "Export referrers (CSV)", then a CSV downloads with columns `date,path,views` or `date,referrer,views`, UTF-8, one header row, for that range only. Once the 404 and search-result counts have been on, "Export pages not found (CSV)" downloads `date,path,views` from the not-found table; the search count is in no export.
   - [ ] Given a request without the capability or without a valid nonce, then nothing is exported.
   - [ ] Given 1,000,000 page-day rows, then the export streams in batches without running out of memory (large fixture).
   - [ ] Given a read fails part way, then the file ends with a row `# Export incomplete: reading the analytics tables failed. Try again.` (its other cells empty), so an owner never takes a short file for a whole one.
6. **F6. Clear all data.**
   - [ ] Given the owner presses "Clear all data" and confirms, then all count rows and the buffer are empty; settings are kept.
   - [ ] Given they cancel, then nothing changes.
7. **F7. Bots and people not counted.**
   - [ ] Given a hit whose user agent matches the shipped bot list, then it is not counted and the user agent is stored nowhere.
   - [ ] Given `navigator.webdriver` is true, then the beacon does not send.
   - [ ] Given a logged-in editor views a post, then the beacon is not on the page (setting off); with "Count logged-in users" on, it is and the view counts.
   - [ ] Given a post preview, a feed, wp-admin, the login page, a 404 page or a search-results page, then the beacon is not on the page.
8. **F8. Settings and retention.** Analytics → Settings.
   - [ ] Given retention 24 months (default), when the daily cleanup runs, then rows older than 24 months are deleted, in batches of at most 500 rows.
   - [ ] Given the page-day table holds more than its cap (§9), when cleanup runs, then the oldest days are deleted until it is under the cap, and the screen notes that older data was removed to stay under the cap.
   - [ ] Given a retention value outside 1 to 120 months, then it is refused with a message and the old value stays.
9. **F9. Deactivate and uninstall.**
   - [ ] Given deactivation, then the beacon stops at once, the cron events are removed, and all data stays.
   - [ ] Given uninstall with "keep data" not ticked, then the leftover scan finds no option, table, transient, cron event, file or folder of ours.
   - [ ] Given uninstall with "keep data" ticked, then tables and settings stay; the buffer file and cron events are removed.
10. **F10. Bad input to the beacon.**
    - [ ] Given a POST with a path longer than 255 characters, a path not starting with `/`, a non-string field, or a body over 1 KB, then the response is 400 and nothing is stored.
    - [ ] Given a GET to the hit route, then it is refused (405 or 404) and nothing is stored.
    - [ ] Given 50,000 distinct paths already stored, when a hit for a new path arrives, then it is counted under `(other)`, not as a new path.

**v0.2 flows.** Everything above stays as written. Where F11 or F12 differs from a v0.1 line, it says so and applies only when its setting is on.

11. **F11. 404 and search pages (v0.2).** Settings → "Also count 404 and search-result pages" (`perfanalytics_count_other`, off by default). Replaces the "404 page or search-results page" clause of F7 only when on; every other F7 exclusion (admin, login, feeds, previews, logged-in) still holds.
    - [ ] Given the setting off, then F7 is unchanged: no beacon on a 404 or search page, and no new "Not found" or "Searches" rows are collected. Rows already stored stay and are still shown; the owner can delete them.
    - [ ] Given the setting on and a logged-out visitor opens `/no-such-page/?x=1#a`, then the beacon is printed with kind `nf` and the stored path is `/no-such-page/`: no query string, no fragment. The row goes to the not-found table, never to the page-day table.
    - [ ] Given a search-results page for `/?s=secret+term`, then the beacon sends kind `s` and no path; the row stored is (today, `(search)`) and the search term is stored nowhere, not even in memory beyond the request.
    - [ ] Given 5,000 distinct not-found paths already stored, when a new one arrives, then it counts under `(other)`.
    - [ ] Given the setting on and data present, then the Overview shows "Not found" (top 20 not-found paths with views, "Show more") and the search total beside the top lists, for the chosen range, with the same range rules as F3.
    - [ ] Given no not-found views in the range, then the list shows an empty state saying none were counted and that the setting must be on to count them.
    - [ ] Given the buffer file, the REST body or the response, then kind is a fixed value from the list `nf`, `s`; any other value gives 400 and nothing is stored (F10 rules apply unchanged).
    - [ ] Given the setting turned off again, then existing rows stay, are still shown and are still cleaned by retention and "Clear all data".
    - [ ] Given the not-found table is missing, then the status line is red with the cause and "Repair tables" (F4).
12. **F12. Network roll-up (v0.2).** Multisite only. Network Admin → Analytics.
    - [ ] Given a single-site install, then the network screen and its route do not exist.
    - [ ] Given a network of 3 sites and a chosen range, then a table lists each site with its total views for the range, and a total row equal to the sum of the rows.
    - [ ] Given a site with its tables missing or its plugin inactive, then its row says "not counting" with the cause, and the total leaves it out and says so.
    - [ ] Given a user who is not a super admin (capability `manage_network_options`, filter `perfanalytics_network_capability`), then the menu is hidden and the route returns 403.
    - [ ] Given a network of more than 100 sites, then the table is paged at 100 sites per page and each page runs one totals query per site on that page.
    - [ ] Given a site's name or URL, then it is escaped where shown. No page path or referrer of any site is shown on this screen (totals only), and nothing is stored by the screen.
    - [ ] Given the screen, then each site's row links to that site's own Analytics screen.

## 9. Design

**How a view is counted (the write path).** The issue that matters most is the cost per view under page cache and traffic. v0.1 **buffers**:

1. The page carries an inline script (≤ 1,024 bytes) printed in `wp_footer`. It reads no cookie and stores nothing. On load it sends `navigator.sendBeacon` (falling back to `fetch` with `keepalive`) to the site's own REST route with `{ "p": location.pathname, "r": referrer host or "" }`. The referrer is cut to its host in the browser and again on the server.
2. The REST handler validates the body (§8 F10), drops bots, reduces the referrer to a domain, and **appends one line** (UTC time, path, referrer domain) to a buffer file with an exclusive lock. It runs **no database query of its own**. It answers 204.
3. A WP-Cron event every minute **flushes**: it renames the buffer (so new hits go to a fresh file), sums lines per (site-time-zone day, path) and per (day, referrer domain) in memory, and writes them with `INSERT … ON DUPLICATE KEY UPDATE views = views + n` in chunks of at most 500 rows. Up to 100,000 lines per run; the rest wait for the next run.

Why buffering and not one `UPDATE` per view: an update per view puts a write on a hot row of every popular page at the moment the visitor arrives, which is where the reviews in P1 hurt. The buffer makes each view a file append and turns n views of one page into one write per minute. Beacon requests reach WordPress, so they also spawn WP-Cron on sites where cached pages never do.

The buffer lives in `wp_upload_dir()/performant-private-analytics/` with an `index.php`, deny rules, and a `.php` name whose first line is `<?php exit; ?>`, so it can't be read over the web. Its cap is 200,000 unflushed lines; past that, hits are dropped and F4 shows red.

**Components** (CORE C1 Bootstrap, C2 Settings, C3 Admin UI kit, C4 REST base, C5 Job runner, C6 Event log, C8 Copy diagnostics, C12 Lifecycle, C13 Privacy helpers are used, not listed again):

| # | Component | Responsibility | Depends on |
| --- | --- | --- | --- |
| 1 | `Beacon\Printer` | decides whether this page gets the beacon (§6 rule 5, F7) and prints it inline | Settings |
| 2 | `Beacon\Script` | the beacon source (≤ 1,024 bytes after minifying), kept in `assets/beacon.js` and inlined | none |
| 3 | `Collect\HitRoute` | the public `POST /hit` route: validate, filter, append | Validator, BotFilter, Buffer |
| 4 | `Collect\Validator` | path and referrer shape rules (§8 F10); strips query and fragment | none |
| 5 | `Collect\BotFilter` | matches the user agent against the shipped list; never stores it | none |
| 6 | `Collect\ReferrerNormaliser` | full referrer or host → domain, `www.` removed, own host dropped, `(direct)` | none |
| 7 | `Buffer\File` | append with lock, rotate, cap, line count | none |
| 8 | `Aggregate\Flusher` | the minute job: rotate, sum, upsert in chunks | Buffer, Store |
| 9 | `Store\Tables` | table schema, create and verify, upserts, range queries | WordPress `$wpdb` |
| 10 | `Store\Paths` | path → id, cap of 50,000 paths, `(other)` | Tables |
| 11 | `Retention\Cleaner` | daily: delete by age and by row cap, in batches | Tables, Settings |
| 12 | `Report\Query` | totals, per-day series, top pages, top referrers for a range | Tables |
| 13 | `Report\Routes` | read-only REST routes for the screen | Query |
| 14 | `Admin\AnalyticsScreen` | the Dashboard → Analytics screen: range, chart, tables, status | Routes, Status |
| 15 | `Admin\Status` | counting status (F4) from the last flush, buffer size and table check | Buffer, Tables |
| 16 | `Export\Csv` | streams the two CSVs in batches | Query |
| 17 | `Admin\Tools` | export, clear all, settings (retention, count logged-in) | Export, Tables, Settings |
| 18 | `Collect\Kind` | **v0.2.** The allowed hit kinds (`page` default, `nf`, `s`), the `(search)` label; refuses anything else | none |
| 19 | `Store\NotFound` | **v0.2.** The not-found table: path cap of 5,000, `(other)`, upserts, range queries | Tables |
| 20 | `Network\Roll` | **v0.2.** Totals per site for a range, by `switch_to_blog` and `Report\Query`; skips sites without tables | Query |
| 21 | `Network\Screen` | **v0.2.** Network Admin → Analytics: the per-site table, paging, capability | Roll |

v0.2 changes to existing components, nothing else: `Beacon\Printer` also prints on 404 and search pages when `perfanalytics_count_other` is on and sends the kind; `Beacon\Script` stays ≤ 1,024 bytes (the kind adds a few bytes; the test in §12 still gates it); `Collect\HitRoute` and `Validator` accept the optional field `k`; `Aggregate\Flusher` sums the new kinds into `Store\NotFound` and the `(search)` day row; `Retention\Cleaner`, `Report\Query`, `Admin\AnalyticsScreen`, `Admin\Status`, `Admin\Tools` (the setting, Clear) and `Export\Csv` (a third file `date,path,views` for not-found, only when the setting has ever been on) cover the new table.

**Tables** (created by dbDelta, verified on activation, STANDARDS §5.1):

| Table | Columns | Keys | Retention and cap |
| --- | --- | --- | --- |
| `{prefix}perfanalytics_paths` | `id` int unsigned auto, `path` varchar(255) | primary `id`; unique `path` | 50,000 rows; new paths beyond count as `(other)`; **v0.2:** `(search)` is reserved beside `(other)` and is not counted by the cap; paths no longer in any count row are deleted by the cleaner |
| `{prefix}perfanalytics_page_days` | `day` date, `path_id` int unsigned, `views` int unsigned | primary (`day`, `path_id`); index (`path_id`) | retention setting; cap 1,000,000 rows, oldest days deleted first |
| `{prefix}perfanalytics_referrer_days` | `day` date, `domain` varchar(191), `views` int unsigned | primary (`day`, `domain`) | retention setting; cap 500,000 rows, oldest days deleted first |
| **v0.2:** `{prefix}perfanalytics_notfound_days` | `day` date, `path_id` int unsigned, `views` int unsigned (paths come from the same `paths` table; a separate cap of 5,000 not-found paths applies, counted by use) | primary (`day`, `path_id`); index (`path_id`) | retention setting; cap 100,000 rows, oldest days deleted first |

The caps are our defaults, not measured: 1,000,000 page-day rows is about 1,370 pages viewed every day for two years. The large-fixture test (§12) confirms the screen stays inside its budget at the cap; if not, the cap goes down.

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Retention (months, 1 to 120), `perfanalytics_retention_months` | option, autoload off | 24 | yes |
| Count logged-in users, `perfanalytics_count_logged_in` | option, autoload **yes** (read on every public page; one boolean) | off | yes |
| Keep data on uninstall, `perfanalytics_keep_data` | option, autoload off | off | yes (it is the switch itself) |
| **v0.2:** Count 404 and search pages, `perfanalytics_count_other` | option, autoload **yes** (read on every public 404 and search page by the beacon check; one boolean) | off | yes |
| Last flush time, last error, dropped-hit count, oldest kept day after a cap trim (`perfanalytics_state`, one array: `last_flush`, `last_error`, `dropped`, `trimmed_before`) | option, autoload off | none | yes |
| Schema version (`perfanalytics_db_version`) | option, autoload **yes** (read on every wp-admin screen by the upgrade check; one short string, so other admin screens add no query) | the current version | yes |
| Paths, page-days, referrer-days | the three tables | empty | yes, unless "keep data" |
| Buffer files | `uploads/performant-private-analytics/` | none | yes, always |
| Cron events `perfanalytics_flush` (every minute, schedule `perfanalytics_minute`), `perfanalytics_cleanup` (daily) | WP-Cron | scheduled on activation | yes; also on deactivate |

- **REST:**
  - `POST /performant-private-analytics/v1/hit`: public by design (a counter on cached pages can't carry a valid nonce). The `permission_callback` is not `__return_true`: it allows the request only when the body passes the schema (§8 F10) and the method is POST. It writes only to the buffer. No response body.
  - `GET /performant-private-analytics/v1/report?from=&to=&section=` (totals, days, pages, referrers; `page` and `per_page` up to 100): capability (filter `perfanalytics_view_capability`, default `manage_options`), nonce.
  - `POST /performant-private-analytics/v1/clear` and `POST /settings`: `manage_options`, nonce.
  - Export: an admin-post action with `manage_options` and a nonce (a file download).
  - **v0.2:** `POST /hit` accepts one more optional field, `k` (`nf` or `s`); a body without it is a page view, as in v0.1. `GET /report` gains `section=notfound`. `GET /performant-private-analytics/v1/network?from=&to=&page=` exists on multisite only: `manage_network_options` (filter `perfanalytics_network_capability`), nonce. `POST /settings` accepts `count_other`.
- **Hooks for developers:** filters `perfanalytics_view_capability`, `perfanalytics_bot_patterns` (add patterns), `perfanalytics_should_print_beacon` (return false to skip a page); action `perfanalytics_flushed` (rows written).
- **Admin UI:** one submenu, Dashboard → Analytics (STANDARDS N2), with tabs Overview, Tools (export, clear, copy diagnostics) and Settings. Overview opens with the status line (STANDARDS §8.1). The chart is a server-rendered SVG bar chart with the data table beside it, no chart library. Empty, loading and error states on every list. Assets load only on this screen.

**Component → flows map:**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Beacon/*` | F1, F7 | logged-out visitor; editor (setting off and on) |
| `src/Collect/HitRoute`, `Validator` | F1, F10 | logged-out visitor |
| `src/Collect/BotFilter` | F7 | logged-out visitor (bot user agent) |
| `src/Collect/ReferrerNormaliser` | F2 | logged-out visitor |
| `src/Buffer/File` | F1, F4 | none (cron) |
| `src/Aggregate/Flusher` | F1, F2, F4 | none (cron) |
| `src/Store/*` | F1, F2, F4, F10 | none (cron); administrator (repair) |
| `src/Retention/Cleaner` | F8 | none (cron); administrator |
| `src/Report/*` | F3 | administrator; editor (403) |
| `src/Admin/AnalyticsScreen`, `Status` | F3, F4 | administrator; editor (no menu) |
| `src/Export/Csv` | F5 | administrator; subscriber (refused) |
| `src/Admin/Tools` | F5, F6, F8 | administrator |
| `src/Admin/Diagnostics` | CORE C8 | administrator |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Public page with the beacon (active vs inactive) | +0 queries (PR gate); our bytes: one inline script, ≤ 1,024 bytes uncompressed, and no file requested from our plugin; time recorded, judged nightly. The usual "0 bytes of our code" does not apply on public pages, because the beacon is the feature there; it applies on every other front-end response (feeds, REST, login) | QUALITY.md §5 perf job on the 5 front-end URLs; a test counting the inline script's bytes |
| The beacon request (`POST /hit`) | 0 queries of ours (only WordPress's own bootstrap); 1 file append; responds 204. WordPress's bootstrap cost on the fixture is recorded nightly (queries and ms) and reported, not gated | a test with a query counter around the handler; the nightly perf job |
| The flush job | ≤ 100,000 buffer lines per run, ≤ 20 s; writes in chunks of ≤ 500 rows | a test with a 100,000-line buffer on the large fixture |
| The cleanup job | batches of ≤ 500 rows, ≤ 20 s, resumable | large-fixture test |
| Our admin screen (30-day range) | ≤ 8 queries and every query using an index, on the large fixture (1,000,000 page-day rows) | query count and `EXPLAIN` in a test |
| **v0.2:** Public 404 and search page with the setting on | +0 queries (the setting is autoloaded); the same script, still ≤ 1,024 bytes | the `frontend-zero` job with a 404 and a search URL added |
| **v0.2:** Our admin screen (30-day range) with the not-found list | ≤ 9 queries, every one using an index, on the large fixture plus 100,000 not-found rows | query count and `EXPLAIN` in a test |
| **v0.2:** Network screen | one totals query per site on the page (≤ 100), none unindexed; no page-day row is read, only sums | a test on a 100-site fixture |

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors and matrix.
- Page caching (WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, and host caches): the beacon is inline, so cached pages carry it; the REST route sends `Cache-Control: no-store` and is a POST, which caches don't store. The conflict run checks a cached page still counts.
- Script optimisers that delay or combine JavaScript: the inline script has an id and `data-no-optimize`/`data-cfasync="false"` style markers where the optimiser documents them; the conflict run checks that a delayed beacon still sends once.
- Security plugins that block REST for logged-out users: the screen's status line shows "no hits received" and names the cause; the fix guide explains the allow rule.
- Consent plugins: nothing to consent to (no cookies, no personal data); the beacon is not blocked by default by any of them, which the conflict run checks.
- Multisite: per site. Each site has its own tables, buffer (in its own uploads folder) and screen. Network activation creates tables per site and on `wp_initialize_site`; `wp_uninitialize_site` removes them (STANDARDS §5.5). Network roll-up: F12 (in the 0.1.0 release).
- Block editor, classic editor, shortcodes, widgets: none used; the beacon is theme-independent and needs `wp_footer`. Themes that don't call `wp_footer` get no beacon; the status line says "no hits received".
- WooCommerce: product, shop and cart pages are counted like any page; checkout and account pages are counted by path only. HPOS and block checkout declared compatible (no order data touched).

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, F1, §10 | perf job `frontend-zero` (active vs inactive) and `BeaconBytesTest` | +0 queries on the 5 URLs; inline script ≤ 1,024 bytes; no plugin asset requested |
| P1, §10 | PHPUnit `HitRouteQueryTest` | the handler runs 0 queries and appends one line |
| F1 | Playwright `count.spec` (main flow, row 111) | a logged-out view of a post adds 1 after a flush; one POST, to the own host only |
| F1, F2, §6 rules 1–3 | PHPUnit `ValidatorTest`, `ReferrerNormaliserTest`; a dump of every table and the buffer after hits with query strings, emails and full referrers | no query string, fragment, full referrer, IP or user agent stored anywhere |
| F1, §6 rule 2 | Playwright `count.spec` | no cookie, `localStorage` or `sessionStorage` entry after the page loads |
| P1, F1 | PHPUnit `FlusherTest` | n lines give the right sums; lines from two days split by the site's time zone; a second run doesn't double-count; 100,000-line cap per run |
| P3, F4 | PHPUnit `StatusTest` | green, amber and red states from flush time, buffer cap and missing tables |
| P2, F3 | Playwright `screen.spec` (main flow) and PHPUnit `ReportQueryTest` | ranges change every number; total equals the sum of days; 403 without capability |
| F5 | PHPUnit `CsvExportTest` | columns and range right; refused without nonce or capability; large fixture streams |
| F6 | PHPUnit `ClearTest` | rows and buffer empty, settings kept |
| F7 | PHPUnit `BotFilterTest`, `PrinterTest` | bot hits dropped; no beacon on admin, login, feeds, previews, 404, search, logged-in (setting off) |
| F8, §6 rule 6 | PHPUnit `CleanerTest` on the large fixture | age and cap deletes in batches of ≤ 500 |
| F10 | PHPUnit `HitRouteTest` | bad shapes 400; GET refused; path cap gives `(other)` |
| P4, P5, F9, §14 | upgrade suite and leftover scan | nothing remains after uninstall; keep-data keeps tables and settings only |
| §11 | nightly conflict run with page-cache plugins | a cached page still counts once |
| F11 | PHPUnit `KindTest`, `PrinterOtherTest`, `NotFoundStoreTest` | setting off: no beacon on 404 or search; on: right kind; bad kind 400; path cap gives `(other)`; no search term or query stored anywhere (a dump of tables and buffer) |
| F11, §6 rules 1–3 | Playwright `other.spec` (main flow) | a 404 view adds 1 to the not-found list after a flush; one POST, own host, no cookie |
| F11, F4 | PHPUnit `StatusTest` (extended) | red with "Repair tables" when the not-found table is missing |
| F12 | PHPUnit multisite `NetworkRollTest` | total equals the sum of rows; a site with missing tables is named and left out; 403 for a site admin; single site has no route |
| F12, §10 | multisite budget test (100 sites) | one indexed totals query per site |

Edge cases to test:  a path with non-ASCII characters (stored as sent, percent-encoded form normalised once); a trailing slash and none (`/a` and `/a/` are different paths, as WordPress serves them); the site in a subdirectory; a day boundary in a time zone with daylight saving; two flushes at once (a lock: the second exits); a buffer file deleted mid-run; the uploads folder not writable (red status, nothing fatal); a very long referrer host; an IDN referrer; 0 views in a range; multisite `switch_to_blog`; a page served to a bot that runs JavaScript. **v0.2:** a 404 for a URL holding an email address (only the path is kept, as for any path); a 404 inside a site subdirectory; a search with an empty term; switching the setting off and on while the buffer holds `nf` lines; a network site deleted while the roll-up runs.

## 13. Privacy, security and outside connections

- **External requests: none.** The beacon posts to the site's own address only. No telemetry. The plugin counts the site owner's own visitors on the owner's own site and reports nothing to anyone. Readme "External services": none.
- **Personal data: none stored, by design.** Stored: day, page path without query string, referrer domain, counts. Never an IP address, user agent, cookie, full URL, query string or user id. The user agent is read in memory for bot filtering and discarded. So no exporter or eraser is registered; the privacy policy suggestion text (`wp_add_privacy_policy_content`) says what is counted, that no cookies are set and no IP address is stored, and that nothing is sent off the site.
- **The public hit route:** it accepts anonymous POSTs by design, so counts can be inflated by anyone who scripts requests, as with every page-view counter that works with page caching. Its harm is bounded: schema-checked input, a 1 KB body limit, the 50,000-path cap, the buffer cap, and no query. It can never read data, and it writes only to the buffer.
- **Everything else:** capability and nonce on every admin route and form; output escaped; paths and domains are escaped where shown and in CSV cells (a leading `=`, `+`, `-` or `@` is prefixed with `'` to stop spreadsheet formulas).

## 14. Install, upgrade, deactivate, uninstall

- **Install:** creates and verifies the four tables (failure shows red on our screen, never a fatal), creates the uploads folder with its guards, schedules the two cron events. Counting starts at once; no setup screen.
- **Upgrade:** versioned, idempotent migrations, tested from every released version (STANDARDS §5.2).
- **Deactivate:** the beacon stops at once; cron events are removed; data and the unflushed buffer are kept (the buffer is flushed on reactivation).
- **Uninstall:** removes the four tables, every option, the cron events and the uploads folder, unless "keep data" is ticked (then tables and settings stay, the buffer and events go). The options are the six in `Lifecycle::OPTIONS`; the cron events are `perfanalytics_flush` and `perfanalytics_cleanup`.

## 15. Open questions

1. **The beacon request's full cost.** Measure WordPress's bootstrap queries and time for `POST /hit` on the fixture and record it. If it is heavy, a lighter endpoint is a later issue. *Resolved in #13: measured with WP-CLI on the dev stack (a cold `rest_do_request`, not a full HTTP request): WordPress's own bootstrap ran 12 queries before the route, dispatch 3 queries (core's, none of ours: `HitRouteQueryTest` asserts 0 of ours in the test suite) and 0.9 ms. Cost is acceptable for v0.1; a lighter endpoint stays a later issue.*
2. **Bot list.** Choose the shipped user-agent patterns and their source with a GPL-compatible licence, refreshed with releases (never downloaded at runtime). *Resolved in #11: the patterns are written for this plugin (no copied list, so no licence to track), held in `Collect\BotFilter`, and changed only with a release. An empty user agent counts as a bot.*
3. **Script optimiser markers.** Which attributes keep the major optimisers from delaying or combining the inline script (§11). *Partly resolved in #21: the tag carries `data-cfasync="false"`, sourced from Cloudflare's Rocket Loader documentation. Not yet confirmed from the vendor's documentation: `data-no-defer` and `data-no-minify` (WP Rocket; its docs could not be read in the sandbox). Removed: `data-no-optimize` (LiteSpeed Cache) and `data-noptimize` (Autoptimize), because the FAQ pages read name neither attribute. Open until the WP Rocket markers are checked and the LiteSpeed and Autoptimize behaviour is confirmed.*
4. **sendBeacon content type.** Whether `sendBeacon` with a JSON body is read by the REST server on all hosts, or the body is sent as form data. *Resolved in #9: a `Blob` typed `application/json`, which the REST server parses as JSON.*
5. **Flush when WP-Cron is off** (`DISABLE_WP_CRON` without a real cron): whether the hit route should flush when the buffer is older than 15 minutes. *Developer, measured against §10.* *Resolved in #36: the hit route does not flush (§10 budget); the amber status names WP-Cron and links its guide.*
6. **The closest competitors' full free feature lists** (Statify, Koko) were not re-read for this spec; the §4 parity table holds only what the research recorded. *Reviewer, before approval.*

## 16. Sources

All read 2026-12-25; details in factory `research/performant-private-analytics.md`.
- WordPress.org plugin pages and `api.wordpress.org/plugins/info/1.2/` data for the eight plugins in §4.
- Review lists `wordpress.org/support/plugin/<slug>/reviews/?filter=1` and `?filter=2` for WP Statistics, SlimStat, Burst Statistics and Independent Analytics.
- Slug check: `performant-private-analytics` not found on the plugin API.
- WordPress functions named above (`wp_add_privacy_policy_content`, `wp_upload_dir`, dbDelta, WP-Cron, REST `permission_callback`): developer.wordpress.org, not re-read for this draft.

## 17. v0.2: decisions left to the owner

Not written into this spec; each needs a decision first. Recommendation in brackets.
- A lighter collection endpoint (a file outside the plugin): changes install and uninstall; the §15 measurement does not ask for it. [Not now.]
- Unique visitors: needs a hash of IP and user agent, which is new personal data (§6 rule 1). [Never.]
- Pro candidates named in the roadmap: not in this repo; they stay where they are.
