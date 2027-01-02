# SPEC: Performant Redirects
<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-redirects` (free on WordPress.org: yes, checked 2026-12-25; the plugin URL redirects to search) |
| Status | approved 2026-12-25 |
| Category | search-growth |
| Last updated | 2026-12-31 (regular expressions to v0.3, F13, #148; earlier: parity read of Redirection 5.10.1, §4 and §15 item 1; release gate: §9, §13 and §14 matched to the code on main, 2026-12-28) |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-redirects.md` |
| Prefix | `perfredir_` (options, hooks, table); REST `performant-redirects/v1`; namespace `Performant\Redirects`; constant `PERFREDIR_VERSION` |

## 1. One-liner

Send one address to another, and see the 404s visitors hit. Adds no database query to a page that loads normally.

## 2. The problem and who has it

Anyone who renames, moves or deletes pages, or migrates a site, has old addresses that now answer "not found". Search engines and visitors lose the page, and the owner loses traffic. The well-known redirect plugins do the job, but their low-star reviews describe redirects that stop working, a broken homepage, rules that cannot be removed, and a log clean-up that stalls the server.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Site owner after a migration or redesign | "Old addresses must land on the new pages" | Works the first time; the site is not slower; they can see what is still missing |
| Editor who renamed a page | "Don't let the old link die" | One short form; the 404 list tells them which addresses matter |
| Agency | "Load a few hundred rules from a spreadsheet; change them from the command line" | CSV in and out; reports bad rows instead of breaking; never locks them out |

## 3. Evidence: the pains we fix

Review titles read from the wordpress.org review lists on 2026-12-25 (examples, not counts of themes). Each becomes a test in §12.

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | "Constantly stops working"; "Redirects stopped working" | https://wordpress.org/support/plugin/eps-301-redirects/reviews/ ; https://wordpress.org/support/plugin/simple-301-redirects/reviews/ | Rules live in one table with one indexed lookup; a rule that is saved works on the next request (§8 F1). Page caches that answer before PHP runs are named on the screen (§11) |
| P2 | "Kills my homepage with error"; "Update Broke my website"; "WordPress database error" | https://wordpress.org/support/plugin/eps-301-redirects/reviews/ ; https://wordpress.org/support/plugin/redirection/reviews/ | The homepage and wp-admin cannot be a source (§6); loops are refused on save (F3); a `wp-config.php` switch turns every rule off (F7) |
| P3 | "Tried to delete, but it blocks being deleted"; "Can't remove plugin" | https://wordpress.org/support/plugin/redirection/reviews/ ; https://wordpress.org/support/plugin/eps-301-redirects/reviews/ | Every rule can be deleted from the screen, the command line and by uninstall (§14) |
| P4 | "CAUTION – purging log can stall you server" | https://wordpress.org/support/plugin/404-to-301/reviews/ | The log has a row cap and is pruned in small batches (F5) |
| P5 | "Wildcard didn't work"; "Doesnt work for half my links" | https://wordpress.org/support/plugin/simple-301-redirects/reviews/ ; https://wordpress.org/support/plugin/redirection/reviews/ | One stated matching rule (§9 Matching) and tests for case, trailing slash and non-Latin paths (F2) |
| P6 | "In Hebrew it doesn't work!"; "Doesnt work with WPML" | https://wordpress.org/support/plugin/eps-301-redirects/reviews/ | Percent-encoded and Unicode paths match the same rule; language prefixes are part of the typed path (F2) |
| P7 | "For your PRIVACY Don't Update to the Latest Version" | https://wordpress.org/support/plugin/404-to-301/reviews/ | The log keeps no IP address, no cookie and no user agent (§6, §13) |
| P8 | "Redirecting to Wrong Site"; "Malicious Redirects" | https://wordpress.org/support/plugin/simple-301-redirects/reviews/ | A target is only ever an address the owner typed; request text never chooses the host (§6, F2) |

## 4. Competitors and our angle

Public facts, WordPress.org plugin API, checked 2026-12-25. Installs are bucketed lower bounds.

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| Redirection (`redirection`) | 2,000,000+ | 2026-09-19 | 88/100 (706 ratings) | Its readme says there is no premium version, so everything is free | 93 of 706 ratings are 1–2★ (13%); review titles about breakage and rules that block deletion |
| WP 301 Redirects (`eps-301-redirects`) | 300,000+ | 2026-12-09 | 94 (580) | Not read in detail | Its description lists wildcard and regular-expression matching and the complete 404 log as Pro |
| Simple 301 Redirects (`simple-301-redirects`) | 100,000+ | 2026-12-09 | 78 (161) | Small | 42 of 161 ratings are 1–2★ (26%) |
| 404 to 301 (`404-to-301`) | 100,000+ | 2026-09-30 | 94 (323) | Logs and redirects 404s | Review titles about log purge stalling a server and privacy |
| Redirection (`redirect-redirection`, a different plugin) | 100,000+ | 2026-11-12 | 100 (424) | Rated well | Not read in detail |
| Safe Redirect Manager (`safe-redirect-manager`) | 40,000+ | 2026-12-15 | 94 (78) | Small, for developers | Not read in detail |

**Our angle in one sentence:** the redirect plugin that is cheap to run and safe to leave on: nothing added to a normal page, no loop or lockout, no personal data in the log, and wildcard matching and the 404 log free.

**Parity with the closest competitor's free version.** The closest and largest is Redirection (`redirection`). **Read on 2026-12-30 from `redirection` 5.10.1**: its wordpress.org page, its readme, and its source for the status codes, WP-CLI commands, import and export formats and hit counts (§15, item 1). The build is free: its readme says there is no premium version. Where the build does something the research did not state, the row below says so; "not checked" is gone from this table.

| Their free version | Ours (v0.1 / later / not doing) | Where |
| --- | --- | --- |
| Redirect one address to another; its readme says any URL, including one a live page answers (the readme's claim, not tested here) | v0.1 | F1 (live pages: §7, not doing) |
| Status codes: redirects 301, 302, 303, 304, 307, 308; error answers 400, 401, 403, 404, 410, 418, 451, 500–504 | v0.1: 301, 302, 307, 410; v0.3 adds 303, 308 | F1 |
| 404 log, with grouping and bulk redirect from the log | v0.1, grouped by address with counts | F4 (bulk: later, see below) |
| Import and export: CSV, JSON, Apache `.htaccess`, Nginx rewrite rules, RSS of the log; imports from the plugins its readme lists | v0.1: CSV | F6 |
| WP-CLI: `wp redirection` with plugin, setting, import, export and database subcommands | v0.1 | F8 |
| Wildcard and regular-expression matching: full regular expressions in the free build (readme) | Wildcard v0.1; regular expressions **v0.3**, limited syntax (F13) | F2, F13 |
| Hit counts per rule: a count kept on each redirect; tracking is on by default | **v0.2** | F10 |
| Redirect by login state, referrer, user agent, language, server | not doing | §7 |
| Conditions: cookie, HTTP header, IP address, user capability, custom filter, 404 page type | not doing: each adds a check to every request, or a way to lock someone out | §6.1, §7 |
| Log of every redirect (not only 404s) with visitor IP, browser and geographic information | not doing: the log holds no IP or user agent | §6.7, §7 |
| Add HTTP headers to one rule or to the whole site | not doing: a whole-site header runs our code on every normal request | §6.1 |
| Automatic redirect when a post's address changes (a setting in the build) | **v0.2** | F12 |
| Matching on a query string such as `?m=1`, exact, ignored or passed through to the target | **v0.2** | F11 |
| Redirect codes 303 and 308 | v0.3: 303 and 308 are kinds too, default still 301; §6.11 limits us to GET and HEAD, so 308 gains nothing over 301 | §6.11, §7 |
| Answers 304 and 400, 401, 403, 418, 451, 500–504 | not doing: §7 lists 410 only; an error answer on a rule can take a page down (§3, P2) | §3, §7 |
| Export as JSON, to copy redirects between sites | v0.3: `{"plugin","version":1,"rules":[{source,target,kind,match}]}`, through the CSV check and batches (F6) | §7 |
| Export the log (CSV, JSON) | v0.3: CSV, the log's fields in §6.7 (the `GET /log` route already gives JSON) | F4, §6.7 |
| RSS feed of the log | not doing: a feed would publish the log to anyone who has its address | §6.7 |
| Import from other redirect plugins | v0.3: Redirection (read only, through the F6 check); WP 301 Redirects and Simple 301 Redirects; and Safe Redirect Manager, each with its own importer and tests; later: the rest of §4's plugins | F6 |
| Write rules to `.htaccess`; export Nginx rewrite rules | not doing: no server files | §6.10, §7 |
| Bulk redirect of logged 404s | v0.3: tick rows, "Redirect to…" one target; each rule still passes the loop and chain checks | F4, §6.3, §6.4 |
| Migrate old permalinks by pattern (many rules at once) | v0.3: one pattern rule (F13); readme FAQ | F13 |
| Permissions per user for the screen | not doing (Mike, 2027-01-01): `manage_options` on every screen, route and action; add a `perfredir_capability` filter only if users ask | §6.5 |

A compatibility claim in the readme (Search Regex, which bulk-edits redirects) is not a feature of the build and has no row.

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | redirects |
| Tags (up to 5) | redirect, 301, 404, redirects, 404 log |
| Other phrases for the readme | 301 redirect, 302 redirect, redirect old URL, fix 404 errors, wildcard redirect, redirect after migration |

How these were chosen: the words people type in the competitors' titles and reviews (research file). Search volume was not measured. The name follows `NAMING.md`: the head phrase, short; "404 log" goes in the short description and tags.

## 6. Must never

Each has a test in §12, in addition to STANDARDS.md §1.

1. **Never add a database query, or run our code beyond one hook registration, on a request WordPress answers normally.** Rules are looked up only when WordPress has decided the answer is 404 (§9, §10).
2. **Never redirect `wp-admin`, `wp-login.php`, `wp-cron.php`, `xmlrpc.php`, the REST API (`/wp-json/`), `admin-ajax.php`, or the site's front page.** Everything under `/wp-admin` and the REST prefix is protected too (so is `admin-ajax.php`, which sits under `/wp-admin`); the front page protects only its own address, so a child page of a static front page can be redirected. A rule with one of these as its source is refused on save, import and in the command line, with the reason. The check is also made when the request runs, so a rule written to the table by other means does nothing there.
3. **Never save a loop.** A rule whose target leads back to its source, directly or through other rules, is refused with the chain shown (F3).
4. **Never hide a chain.** A rule whose target is the source of another rule is saved but marked "Chain: A → B → C" with a one-click "point to the end" (F3). At run time one rule is applied per request, never several, so a chain costs the visitor one extra step and never loops.
5. **Never keep a rule the owner cannot remove.** Every rule can be deleted from the screen, the command line and uninstall; a disabled-by-constant plugin still lets the owner open the screen and delete (F7).
6. **Never let the request choose where it goes.** The target's scheme and host come from the rule. A wildcard's matched remainder is added only after the target's path, with leading slashes, `\`, control characters and any scheme removed. A target on another host is allowed only when the owner typed it in full.
7. **Never store an IP address, cookie, user agent, user name or the query string of a request.** The log holds the address path, the referrer's host, a count, first seen and last seen (§9, §13).
8. **Never send anything outside the site.** No outside request, no telemetry.
9. **Never let the log grow without limit or clear itself in a way that stalls the site.** Row cap and batch clean-up (F5).
10. **Never write to `.htaccess`, `nginx` configuration or any file.**
11. **Never redirect a request that is not `GET` or `HEAD`.** A `POST` to a missing address gets the normal 404.

Checked against the category (§4): the leaders redirect existing pages too, and §7 says plainly that v0.1 does not (a rule runs only where WordPress would answer 404). That limit comes from rule 1 and is the reason for the zero-query promise; the screen warns when a rule's source address belongs to a live page (F1).

## 7. Scope

All of it free. The free tier does the basic job completely.

| Capability | In v0.1 |
| --- | --- |
| Redirect one address to another with 301, 302, 307 (303 and 308 from v0.3); "gone" with 410 | yes |
| Exact match, case-insensitive, trailing slash ignored, percent-encoded and Unicode paths equal | yes |
| Wildcard match: a source ending in `*`, with `*` in the target standing for the matched remainder | yes |
| Loop refused on save; chain shown | yes |
| 404 log: address, referrer host, count, first and last seen; "Redirect this" and "Ignore" from a row | yes |
| Log size cap, retention, batch clean-up, ignore list | yes |
| CSV import (with a check before anything is saved) and export | yes |
| WP-CLI | yes |
| Turn-everything-off constant | yes |
| Notice on our screen when an SEO plugin also redirects; a pre-filled "add a redirect" address other plugins can link to | yes |
| Regular expressions | no: v0.3, F13 |
| Redirect an address that WordPress would answer with a page | no |
| Hit counts per rule | no |
| Matching on the query string | no |
| Automatic redirect when a post's address changes | no |

### v0.2 scope (second version)

Written from the rows above marked later. All free. Each line is **v0.2**; v0.1 above is unchanged. Facts about other plugins are only those already in §4.

| Capability | In v0.2 |
| --- | --- |
| **v0.2** Hit counts per rule: a count and a last-hit date on each rule, off by default (F10) | yes |
| **v0.2** Matching on the query string: a rule whose source includes `?name=value` pairs (F11) | yes |
| **v0.2** Automatic redirect when a published post's or page's address changes, off by default (F12) | yes |
| **v0.2** Regular expressions | no: v0.3, F13 (Mike, 2026-12-31, issue #148) |
| **v0.2** Redirect an address that WordPress would answer with a page (Design B above) | no: an autoloaded list breaks the +0 bytes gate; decided not now (Mike, 2026-12-30, issue #141) |

Why these three are safe: none sends data off the site, none adds a dependency, none stores a person's data (a count and a date on a rule the owner owns; a rule made from an address the owner changed). A request's query string is read to match but still never stored (Must never 7). Hit counts are the one new write on a redirect, so they are off by default and the write is a single statement (§10).

**Regular expressions are in the free plugin as v0.3 (F13), with a limited syntax.** Mike decided on 2026-12-31 (issue #148): "If performance impact is only on 404 pages I'm OK with that. If it's possible could we limit "bad" regex that would be inefficient? … maybe some way to limit what operators are allowed? IF it takes us more work and increases maintenance requirements, I'm fine to keep it in pro. But since regex is built into most languages, I don't think we should build a "feature" around it and then charge more for it." This replaces the 2026-12-30 decision (#140) to keep them in Pro. The cost lands only on 404s (Must never 1 is unchanged), and the limits are a save-time check plus one PCRE verb, so maintenance stays small; the Pro fallback Mike allowed is not taken. A pattern runs only after the exact, query-string and wildcard lookups missed. The limits (F13): a refused list of operators, a length limit, a count limit, a match-time limit (the `(*LIMIT_MATCH=10000)` verb in front of each pattern; no `ini_set()`, which would change PHP for the whole site: lead, 2027-01-01, issue #159) and a compile test on save. One rule per request, so chains through patterns never loop.

**Why a rule runs only on 404s (the reason the speed promise holds).** The choice was between two designs:
- *A: check on 404 only.* Zero cost on a normal page. Cost on a 404: one indexed lookup (§10). The limit: an address that still shows a page cannot be redirected away.
- *B: an autoloaded list of all sources, checked on every request.* Works for live pages, but adds memory to every request and breaks the "+0 bytes" gate as the list grows (STANDARDS §4.3 allows under 2 KB autoloaded).

v0.1 takes A. A source that belongs to a live page is shown a warning on save: "WordPress already has a page here, so this rule will not run. Trash or unpublish the page first, or redirect it in your page editor." Design B, size-capped, is a possible later row if people ask (decided not now, issue #141).

**Not doing (v1), and why:**
- Redirect rules by login state, user agent, language, referrer or server: each adds a check to every request or a way to lock someone out.
- `.htaccess` and server-level rules: writing server files is risk (Must never 10).
- Hit counts: a write on every redirect; later, if asked.
- A 404 log of full URLs with query strings, IP or user agent: Must never 7.

## 8. User flows and acceptance criteria

1. **F1 Add a redirect:** Redirects screen → Add: source address, target, kind (301 default, 302, 307, 303, 308 from v0.3, 410) → Save.
   - [ ] Given source `/old-page` and target `/new-page`, kind 301, when saved and `/old-page` is requested while WordPress would answer 404, then the response is `301` with `Location: <home>/new-page`.
   - [ ] Given kind 410, when the source is requested, then the status is 410, the target field is not required, and the theme's not-found template is shown.
   - [ ] Given a source that is a full URL on this site, when saved, then only the path is kept.
   - [ ] Given a source that is empty, only `/`, or has a scheme and another host, when saved, then it is refused with a reason.
   - [ ] Given a source that is a live published page, when saved, then the rule is saved and a warning says it will not run while the page exists.
   - [ ] Given the 10,000th rule exists (the cap, §9), when another is added, then it is refused with the reason and a link to the export.
   - [ ] Given a user without `manage_options`, when they call the REST route or open the screen, then 403 and no data.
   - [ ] Given a rule is saved, when the next request arrives, then it applies (no cache to wait for).
2. **F2 Matching:**
   - [ ] Given rule `/Old-Page` → `/new`, when `/old-page/` is requested, then it matches (case and trailing slash ignored).
   - [ ] Given a rule with source `/café` and a request for `/caf%C3%A9`, then it matches; likewise for a Hebrew path.
   - [ ] **Wildcard:** given `/blog/*` → `/news/*`, when `/blog/2020/a-post` is requested, then the response is `Location: <home>/news/2020/a-post`.
   - [ ] Given both an exact rule `/blog/special` and the wildcard `/blog/*`, when `/blog/special` is requested, then the exact rule wins; between two wildcards the longer prefix wins.
   - [ ] Given a wildcard target on another host, `https://example.org/*`, when `/blog/%2F%2Fevil.com` is requested, then the `Location` host is `example.org` (Must never 6).
   - [ ] Given `/blog/*` and a request for `/blog` (no remainder), then it matches with an empty remainder.
   - [ ] Given a query string on the request, when a rule matches, then the query string is appended to the target unless the target already has one.
   - [ ] Given a subdirectory install (`/shop/`), when `/shop/old` is requested, then the rule `/old` matches.
   - [ ] Given a `POST` to a matching source, then the normal 404 is returned (Must never 11).
3. **F3 Loops and chains:** on save, import and CLI.
   - [ ] **Loop:** given rule A `/a` → `/b`, when B `/b` → `/a` is saved, then it is refused and the message shows `/b → /a → /b`.
   - [ ] **Loop through a wildcard:** given `/x/*` → `/x/y/*`, when saved, then it is refused as a loop.
   - [ ] Given `/a` → `/a`, when saved, then it is refused.
   - [ ] **Chain:** given `/a` → `/b` and `/b` → `/c`, when the second is saved, then both save, the list shows "Chain" on `/a`, and "Point `/a` to `/c`" changes `/a`'s target in one click.
   - [ ] Given a chain exists, when `/a` is requested, then the response is a single redirect to `/b`, not to `/c`.
   - [ ] Given a chain longer than 10 steps during the check, then the check stops and reports "too long to follow" and refuses the save.
4. **F4 The 404 log:** Redirects → 404 log: a table sorted by hits; search; "Redirect this" (opens F1 pre-filled), "Ignore", "Delete"; bulk delete; bulk "Redirect to…".
   - [ ] **Bulk redirect:** given ticked rows and one target and kind (any kind F1 offers: 301, 302, 303, 307, 308; 410 with no target), then each row becomes an exact rule through the F1 and F3 checks and leaves the log; a refused row (protected address, loop) stays and is listed with its reason; no row ticked or an empty target (not 410) saves nothing; the rule cap stops the rest.
   - [ ] Given a request to `/missing?x=secret` that answers 404, then one row exists for `/missing` (no query string), count 1, referrer host if there is a referrer, first and last seen now.
   - [ ] Given the same address again, then the same row has count 2 and a new last seen (one upsert, not a new row).
   - [ ] Given a referrer `https://example.org/some/page?id=7`, then only `example.org` is stored.
   - [ ] Given any logged request, then no IP, cookie, user agent or user is stored (the table has no such column; a test reads the schema and a row).
   - [ ] Given a request to `/missing.jpg` or another default-ignored extension, to a `POST`, or to a path on the ignore list, then no row is written.
   - [ ] Given an address a rule redirects, then it is not logged. Given WordPress's own guess redirects it (an old post slug), then it is not logged.
   - [ ] **Export (v0.3):** given log rows, when "Download log (CSV)" is pressed, then a file `performant-redirects-404-log-YYYY-MM-DD.csv` downloads with the header `address,referrer_host,hits,first_seen,last_seen`, rows by hits (most first), dates in the site's time zone; a host starting with `=`, `+`, `-` or `@` is prefixed with `'`. An empty log shows no button; an editor gets 403.
   - [ ] Given a log row, when "Redirect this" is chosen, then F1 opens with the source filled in, and when saved the row is removed.
   - [ ] Given the log is empty, then the screen says what the log is and that nothing is logged yet. Given a user without `manage_options`, then no access.
5. **F5 Log size and clean-up:** setting "Keep log for": 7, 30 (default) or 90 days; "Maximum addresses logged": fixed at 2,000 in v0.1 (not a setting).
   - [ ] **Full log:** given 2,000 rows, when a new address 404s, then no row is added, existing rows still count up, the screen says "Log full: new addresses are not recorded" with a "Clear log" and a link to the settings, and the request costs no more queries than a normal 404 (§10).
   - [ ] Given rows last seen more than the retention days ago, when the daily job runs, then they are deleted in batches of at most 500 per run step, and the job resumes until none are left (CORE C5).
   - [ ] Given "Clear log", then all rows go in batches and the screen shows progress; the page request never runs a delete over more than 500 rows.
   - [ ] Given a 404 from a bot at high rate, then each request does one upsert at most.
6. **F6 Import and export:** Tools tab.
   - [ ] **Export:** given 3 rules, then a CSV with the header `source,target,kind,match` (kind: 301, 302, 303, 307, 308, 410; match: exact or wildcard) downloads, and a cell starting with `=`, `+`, `-` or `@` is prefixed with `'` so a spreadsheet does not run it.
   - [ ] **Import check:** given a CSV with 5 good rows, 1 loop, 1 protected source and 1 duplicate source, when uploaded, then a report lists each bad row with its line number and reason and nothing is saved until "Import 5 valid rows" is pressed.
   - [ ] Given a duplicate source, then the existing rule is kept and the row is skipped, unless "replace existing" is ticked.
   - [ ] Given 5,000 rows, then import runs in batches of 500 with progress (CORE C5) and can be cancelled; the cap in F1 applies.
   - [ ] Given a file over 2 MB or not text, then it is refused with the reason before parsing.
   - [ ] Given an exported file, when imported on an empty site, then the rules are identical (round trip).
   - [ ] **JSON:** the export has a format choice (CSV default, JSON). The JSON file is `{"plugin":"performant-redirects","version":1,"rules":[{"source","target","kind","match"}]}` by id, with no counts or dates. Import takes either, told apart by a first character `{`, through the same check and batches. Invalid JSON, no `rules` list or a `version` other than 1 is refused with the reason; a bad rule is reported as `rule n`. `export --format=json` does the same in WP-CLI.
   - [ ] **Import from Redirection:** when `{prefix}redirection_items` exists (checked only on the Tools tab or the command, never on a front-end request), the Tools tab shows an "Import from Redirection" box and `wp performant-redirects import --from=redirection [--dry-run] [--replace]` does the same. Rows are read by id in pages of 500; nothing in Redirection's tables is changed. Only enabled `url` actions with `url` match and a code in the kinds F1 offers (301, 302, 303, 307, 308, 410) import; `regex = 1` becomes a pattern rule through F13's check; any other row is reported "skipped: not supported (…)" and a bad one with its reason, labelled "Redirection id n". The rows go through the same check, duplicates, batches and caps as a CSV. A table with no importable row says "No redirects to import from Redirection."; with no table the command exits 1 with "Redirection's table was not found."
   - [ ] **Import from WP 301 Redirects:** read on 2027-01-01 from `eps-301-redirects` 2.85 (wordpress.org, read once, nothing copied). It keeps its rules in `{prefix}redirects` (`id`, `url_from`, `url_to`, `status`, `type`, `count`); wildcards and regular expressions are its Pro features, so the free table has neither. Detected by that table existing (only on the Tools tab or the command, never on a front-end request); the Tools box and `import --from=wp-301-redirects [--dry-run] [--replace]` work like the Redirection import, read only, in pages of 500 by id. A `type = url` row with status 301, 302 or 307 (empty means 301, its default) imports as an exact rule (a source ending in `*` is read by the check as a wildcard); `status = inactive`, `type = post` (a post id, not an address) and status 404 are reported "skipped: not supported (…)", labelled "WP 301 Redirects id n". A table with no importable row says "No redirects to import from WP 301 Redirects."; with no table the command exits 1 with "WP 301 Redirects's redirects were not found."
   - [ ] **Import from Simple 301 Redirects:** read on 2027-01-01 from `simple-301-redirects` 2.1.2 (wordpress.org, read once, nothing copied). It keeps its rules in the option `301_redirects` (an array of request => destination; every rule is a 301, it has no ids, codes, disabled state or regular expressions) and reads a `*` as a wildcard only while the option `301_redirects_wildcard` is `"true"`. Detected by the option existing as an array (only on the Tools tab or the command, never on a front-end request); the Tools box and `import --from=simple-301-redirects [--dry-run] [--replace]` work like the Redirection import, read only, in stored order. Every rule imports as a 301 exact rule, or a wildcard rule when its source ends in a single `*` and the wildcard switch is on; a `*` with the switch off (the plugin reads it as a letter) or anywhere else is reported "skipped: not supported (wildcard)", labelled "Simple 301 Redirects id n" (n is the row number). An option with no importable rule says "No redirects to import from Simple 301 Redirects."; with no option the command exits 1 with "Simple 301 Redirects's redirects were not found."
   - [ ] **Import from Safe Redirect Manager:** read on 2027-01-01 from `safe-redirect-manager` 2.3.0 (wordpress.org, read once, nothing copied). It keeps its rules as posts of the type `redirect_rule`, with post meta `_redirect_rule_from`, `_redirect_rule_to`, `_redirect_rule_status_code` and `_redirect_rule_from_regex`; only `publish` posts redirect, a source ending in `*` is a wildcard, and a missing or invalid code falls back to 302 (its default), so it is never read as 301. Detected by a `redirect_rule` post existing (only on the Tools tab or the command, never on a front-end request, and without loading its code); the Tools box and `import --from=safe-redirect-manager [--dry-run] [--replace]` work like the Redirection import, read only, in pages of 500 by post id. A published rule with a code in `RuleStore::KINDS` (301, 302, 303, 307, 410) imports as an exact rule, a wildcard rule when its source ends in `*`, or a pattern rule through F13's check when its regular-expression flag is set; a draft or other unpublished rule, a code we do not offer or none, and a non-regex source with a `?` or a `*` elsewhere are reported "skipped: not supported (…)", labelled "Safe Redirect Manager id n" (the post id). No importable rule says "No redirects to import from Safe Redirect Manager."; with none present the command exits 1 with "Safe Redirect Manager's redirects were not found."
7. **F7 Locked out or something is wrong:** `define( 'PERFORMANT_REDIRECTS_DISABLE', true );` in `wp-config.php`.
   - [ ] Given the constant is true, when any address with a rule is requested, then no rule runs and no log row is written; the Redirects screen shows "All rules are switched off by `wp-config.php`" and still lists, edits and deletes rules.
   - [ ] Given a rule list that makes the site unusable, then the owner can delete rules with `wp performant-redirects delete`, with the screen, or by deactivating the plugin (which keeps data), and a deactivated plugin redirects nothing.
8. **F8 WP-CLI:** `wp performant-redirects list|add|delete|import|export|log|log clear|prune`.
   - [ ] Given `add /a /b --kind=301`, then the same checks as F1 and F3 apply and a refusal exits non-zero with the message.
   - [ ] Given `import file.csv --dry-run`, then the report of F6 prints and nothing is saved.
   - [ ] Given `log --limit=20 --format=json`, then the top 20 addresses by hits print; `log clear` and `prune` do batch deletes with a progress bar.
   - [ ] Given import of a file larger than the admin limit, then it works (only the rule cap applies).
9. **F9 Other plugins:**
   - [ ] Given Broken Link Checker (or any plugin) links to `admin.php?page=performant-redirects&add_source=/old&add_target=/new`, when a signed-in administrator opens it, then the add form opens pre-filled and escaped, and nothing is saved until Save is pressed; with a user who lacks the capability, 403.
   - [ ] Given an SEO plugin's redirect module is active (detected; §15 item 2), then our screen shows one line, "Another plugin also redirects on this site (name)", and nothing else changes; given both have a rule for one address, the one that runs first wins and the other never runs.

10. **F10 Hit counts (v0.2):** Settings → "Count how often each rule is used" (off by default). The Rules list gets two columns, "Used" and "Last used", sortable.
   - [ ] Given the setting is off, when a rule redirects, then no write is made and the columns show "Not counting" (never a zero that looks like data).
   - [ ] Given the setting is on and a rule redirects a `GET`, then that rule's count rises by 1 and its last used date is now, in one `UPDATE` statement (no read first, so two bots at once both count).
   - [ ] Given a `HEAD` request, a 410 rule or a request refused by Must never 2, then no count changes for `HEAD` and the 410 counts like any other hit (a 410 is a use of the rule).
   - [ ] Given a rule is edited, when only its target or kind changes, then its count and last used date are kept; when its source changes, then they start again at 0 and "Never" in the same `UPDATE`. If the count's `UPDATE` fails, the redirect is still sent.
   - [ ] Given a rule that has never been used while counting is on, then "Used" shows 0 and "Last used" shows "Never"; with a filter "Never used", the owner can find rules to remove.
   - [ ] Given the owner edits a rule's target, then its count is kept; given the source changes, then the count resets to 0.
   - [ ] Given "Reset counts" (Rules → bulk action, or `wp performant-redirects hits reset`), then all counts go to 0 in batches of at most 500 (CORE C5).
   - [ ] Given CSV export, then counts are not exported (the header stays `source,target,kind,match`); import never sets a count.
   - [ ] Given a user without `manage_options`, then the count columns and the reset route return 403 and no data.
11. **F11 Query string matching (v0.2):** the source field accepts `?name=value` after the path, for example `/index.php?p=12` or `/page?m=1`; the match type shown is "Exact, with query".
   - [ ] Given source `/page?m=1` → `/page`, when `/page?m=1` is requested, then the response is a redirect to `<home>/page`; given `/page` alone or `/page?m=2`, then it does not match this rule.
   - [ ] Given the pairs are matched as a set, when the request is `/page?b=2&a=1` and the rule is `/page?a=1&b=2`, then it matches (order ignored; names and values compared after decoding; names case-sensitive, values case-sensitive).
   - [ ] Given a request with extra pairs, `/page?m=1&utm_source=x`, then it matches `/page?m=1` and the request's pairs, matched or extra, are not carried to the target: a query rule's `Location` holds the target's own query only (exact and wildcard rules keep F2). A name repeated in the request (`?a=1&a=2`) is left out of its pairs, so only a rule not using it can match; among query rules with the same number of pairs, the lower id wins.
   - [ ] Given both an exact rule `/page` and a query rule `/page?m=1`, when `/page?m=1` is requested, then the query rule wins; when `/page` is requested, then the plain rule wins. A rule with more pairs beats one with fewer.
   - [ ] Given the request's query string is matched, then it is never stored: the log row for the 404 still holds only the path (Must never 7), and the stored source of a rule is only what the owner typed.
   - [ ] Given a source with more than 5 pairs, a name or value over 100 characters, a bare `?`, an empty name, or an array name such as `a[]=1`, when saved, then it is refused with the reason.
   - [ ] Given a request with a query string, then the one lookup becomes `WHERE lookup_key IN (…12 keys…) OR query_path_key = %s` (12 keys plus one indexed path match, still one query), the second part only when the request has a query string; `Matcher` then picks, among the query rules for that path, the one whose pairs are all in the request, most pairs first.
   - [ ] Given rule `/a?x=1` → `/b` and rule `/b` → `/a?x=1`, when the second is saved, then it is refused as a loop (F3 follows the query form).
   - [ ] Given import with a query source, then it is checked like any row; given the export, then the source is written with its query and round-trips.
   - [ ] Given a request whose query matches a rule but the path is a live page, then nothing happens (Design A applies; the F1 warning appears on save).
12. **F12 Redirect when an address changes (v0.2):** Settings → "When a published post or page changes its address, add a redirect from the old address" (off by default). Rules made this way are labelled "Added automatically" in the list.
   - [ ] Given the setting is on and a published page's slug changes from `/about` to `/about-us`, when the page is saved, then a 301 rule `/about` → `/about-us` exists, labelled automatic.
   - [ ] Given a post's parent, date-based permalink or category base changes its address, then the same rule is made, from the address before the save to the address after it (read with `get_permalink` before and after, path only).
   - [ ] Given a post that is a draft, pending, private or password-protected, or whose address did not change, or a trashed post, then no rule is made.
   - [ ] Given the old address is protected (Must never 2), the front page, or the new rule would be a loop, then no rule is made and the Rules screen shows one line "1 address change was not redirected: <reason>" until dismissed. Nothing blocks the save of the post.
   - [ ] Given a rule with that source already exists (by the owner or automatic), then it is kept and no new rule is made.
   - [ ] Given an automatic rule whose source equals the post's new address (the owner changed it back), then that automatic rule is deleted so no loop forms; a rule the owner typed is never deleted.
   - [ ] Given a post is trashed or deleted, then its automatic rules stay (the owner can delete them; Must never 5).
   - [ ] Given the 10,000-rule cap is reached, then no rule is made and the screen says so with a link to the export.
   - [ ] Given a front-end request, then the watcher is not registered (§10); given a save through the editor (a REST request), the classic editor (admin), quick edit or WP-CLI `wp post update`, then it runs.
   - [ ] Given a user without `manage_options` saves a post (an editor), then the rule is still made (the editor changed the address; the setting is the owner's), and the Rules screen stays closed to the editor.
13. **F13 Regular expressions (v0.3):** the add and edit form gains a "Match" choice: "Exact or wildcard" (decided from the source, as now) or "Regular expression". A pattern rule is stored with `match = 'regex'`, its `source` holding the pattern as typed, and shows a "Pattern" tag in the list.
   - [ ] Given a request WordPress answers normally, then no pattern is read or run (Must never 1).
   - [ ] Given a request answered 404, GET or HEAD, then the order is: exact, query string, wildcard, then patterns by `id` ascending; the first rule that matches is the one rule for the request (Must never 4). A `POST` is never redirected (Must never 11). Protected addresses (Must never 2) are checked at run time as for every rule.
   - [ ] Given a pattern, then it is wrapped as `#^(?:pattern)$#iu` and matched against the normalized path (§9 Matching), so it always matches the whole path; `/blog/(.*)` matches `/blog/a/b` but `/blog` alone only if the pattern allows it.
   - [ ] Given a pattern using literal characters, `.`, classes `[...]`, `^`, `$`, groups `( )` and `(?: )`, `|`, and `?`, `*`, `+` or `{m,n}` with n at most 100, then it is accepted.
   - [ ] Given a backreference (`\1` to `\9`, `\k`, `\g`), then save, import and WP-CLI refuse it, naming the reason.
   - [ ] Given lookahead or lookbehind (`(?=`, `(?!`, `(?<=`, `(?<!`), then it is refused with the reason.
   - [ ] Given any other `(?` form except `(?:`, including possessive and atomic forms and inline flags, then it is refused with the reason.
   - [ ] Given a quantified group that holds a quantifier (`(a+)+`, `(.*)*`, `(\w+\s?)*`), then it is refused as the catastrophic-backtracking shape.
   - [ ] Given `{m,n}` with n over 100, then it is refused.
   - [ ] Given a pattern of more than 200 characters, then it is refused with the reason.
   - [ ] Given 100 pattern rules, when a 101st is added, then it is refused with the reason.
   - [ ] Given a pattern, when it is saved, then it is compiled once (`preg_match` against an empty string); a pattern that does not compile is refused with PHP's error text.
   - [ ] Given the pattern list runs, then each pattern runs with `(*LIMIT_MATCH=10000)` in front of it and no PHP setting changes; a pattern that stops on that limit, or on any PCRE error, counts as no match for that request, is skipped and its id noted once (`Pattern::skipped()`), with no notice or warning.
   - [ ] Given a target with `$1` to `$9`, then each is replaced by the captured group, cleaned as a wildcard's remainder is (Must never 6: leading slashes, `\`, control characters and any scheme removed); the target's scheme and host come from the rule.
   - [ ] Given a pattern rule whose target, with `$n` left as typed, matches its own pattern, then it is refused as a loop (Must never 3). Chains through patterns are not drawn on the screen; one rule per request means they never loop.
   - [ ] Given CSV export and import, then the match type is the new last column `match` (value `regex`); an old file without the column imports as today.
   - [ ] Given WP-CLI `add --regex`, then the rule is saved as a pattern under the same checks.
   - [ ] Given the pattern list is read, then it is one query, ``WHERE `match` = 'regex' ORDER BY id LIMIT 100``, made only when the first lookup missed.

## 9. Design

- **Components** (one class each):
  1. `Bootstrap`: constants, autoloader, requirement check (CORE C1).
  2. `Normalizer`: turns a path or URL into the one stored form (decode, lowercase, no trailing slash, strip install folder, drop query).
  3. `RuleStore`: the rules table: add, update, delete, count, the one lookup, the 10,000-rule cap.
  4. `Matcher`: builds the lookup keys for a request (the exact key and one key per parent path for wildcards) and picks the winner.
  5. `Target`: builds the final address from rule and remainder; keeps the host from the rule (Must never 6).
  6. `Guard`: protected sources, loop and chain detection, the "live page" warning. It follows chains through `RuleIndex`, an in-memory map of rules by lookup key and by target path, so a check does not scan every rule (a 5,000-row import against 10,000 rules).
  7. `RequestHandler`: the two hooks, the kill switch, the method check, sends the redirect or the 410.
  8. `NotFoundLog`: the upsert, ignore list, cap, referrer host.
  9. `LogPruner`: retention and "Clear log" as batched jobs (CORE C5).
  10. `CsvPorter`: export, import check, batched import. `JsonReader` turns a JSON rules file into the rows the check judges and writes the JSON export.
  10a. `RedirectionImporter`: reads Redirection's rules table into the F6 check, read only. `Wp301RedirectsImporter`: the same for WP 301 Redirects's table. `Simple301Importer`: the same for Simple 301 Redirects's option. `SafeRedirectManagerImporter`: the same for Safe Redirect Manager's `redirect_rule` posts.
  10b. `ImportSources`: the one list of plugins we import from (slug → importer class; each has `available()`, `check()`, `label()`, `missing_message()`). The command, the Tools tab and the REST route read it; a new importer is one class and one line.
  11. `RulesScreen`: list table, add and edit form, settings, Tools tab (CORE C3). The Rules tab's list table is `RulesTable` (a `WP_List_Table`, so the screen file stays under 300 lines). The Tools tab is `ToolsTab` and the Settings tab is `SettingsTab`, for the same reason.
  12. `LogScreen`: the 404 table and its actions. The 404 log tab is `LogScreen`, its list table `LogTable`.
  13. `RestApi`: the routes (CORE C4). The log routes live in `RestApiLog`, the hit-reset route in `RestApiHits` and the import and export routes in `RestApiImport`, registered by `RestApi` (the file stays under 300 lines).
  14. `Cli`: the WP-CLI commands.
  15. `Companions`: detect another redirect module; the pre-fill address.
  16. `Lifecycle` and `Privacy`: create and verify the table, migrations, uninstall, privacy-policy text (CORE C12, C13). The Copy diagnostics fields (Site Health → Info; the Settings-tab box shows the same text), counts and states only (CORE C8), are built by `Diagnostics`, so the `Lifecycle` file stays under 300 lines. The `CREATE TABLE` statements and the check that a migration's columns exist are in `Schema`, called by `Lifecycle`, for the same reason.
- **Hooks used:** `template_redirect` at priority 5 for rules, and at priority 11 for the log (after WordPress's own old-slug and canonical guesses at 10, so a request they redirect is neither redirected twice nor logged). Both run only when `is_404()` is true and the request is `GET` or `HEAD`, and not for admin, login, cron, REST or Ajax requests. Nothing else is hooked on the front end.
- **Matching.** The request path is normalised by `Normalizer`: URL-decoded once, lower-cased (multibyte), trailing slash removed, the folder of a subdirectory install removed, query string removed and kept aside. The lookup key is a hash of `(match, path)`. One query: `SELECT … WHERE lookup_key IN (hash(exact, path), hash(wildcard, /a/b/c), hash(wildcard, /a/b), hash(wildcard, /a), hash(wildcard, /) …)`, at most 12 keys: the exact key, the wildcard keys of the deepest 10 parent folders (the path itself included; prefixes are stored without the trailing slash), and always the wildcard key of `/`. A wildcard on a folder more than 10 levels above a deep path is not looked up; the root `/*` always is. Exact beats wildcard; the longest prefix wins.
- **Data.**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Rules: id, `lookup_key` (char 40, unique), `source` (varchar 1000), `match` (exact, wildcard or query), `target` (varchar 2000), `kind` (301, 302, 307, 303, 308, 410), `created`, `hits` (int, starts at 0), `last_hit` (datetime, null until used), `origin` (`manual` or `auto`, the latter for a rule AddressWatcher made), `query_path_key` (char 40, set on query rules only: the path without its query) | table `{prefix}perfredir_rules`, unique index on `lookup_key`, index on `query_path_key`, index ``match_id`` on (`match`, id) (v0.3, schema '4') | empty | yes, unless "keep data" |
| 404 log: id, `address_key` (char 40, unique), `address` (varchar 255, path only), `referrer_host` (varchar 191, the latest), `hits` (int), `first_seen`, `last_seen` | table `{prefix}perfredir_log`, unique index on `address_key`, index on `last_seen` and on `hits` | empty | yes, unless "keep data" |
| Settings: retention days (7, 30, 90), ignore list (extensions and paths), keep data on uninstall, redirect on address change (`redirect_on_change`), count hits (`count_hits`) | one option `perfredir_settings`, autoload `no` | 30 days; images, scripts, styles, fonts, `favicon.ico`, `robots.txt`, `apple-touch-icon*`; keep data, redirect on address change and count hits all off | yes, unless "keep data" |
| Skipped address changes: at most 20 changes AddressWatcher could not redirect, shown on the Rules screen until dismissed | option `perfredir_skipped_changes`, autoload `no` | empty | yes, unless "keep data" |
| Short-lived notices and results: `perfredir_notice_{user}` (120 s), `perfredir_check_{user}` (CSV check, 300 s), `perfredir_import_*` (import progress), `perfredir_prune_lock` (60 s lock) | transients | not kept beyond their time | yes, unless "keep data" (they also expire) |
| Schema version | option `perfredir_db_version`, autoload `no`, read only on activation and on our own screen's `admin_init` (no other admin screen gets a query) | not set | yes |
| Log row count | option `perfredir_log_rows`, autoload `no` | 0 | yes |
| Prune job | one scheduled event, daily (`perfredir_prune`) | on while the log has rows | yes |
| "Clear log" job | scheduled single steps (`perfredir_clear_log`), in batches of 500 | only while a clear is running | yes |

  Autoloaded data added: none (STANDARDS §4.3).
- **REST** (`performant-redirects/v1`; all `manage_options` and a REST nonce): `GET/POST /rules`, `PUT/DELETE /rules/{id}`, `POST /rules/{id}/flatten` (point a chain to its end), `GET /log`, `DELETE /log` and `DELETE /log/{id}`, `POST /log/{id}/ignore`, `POST /import/check`, `POST /import/source/{source}` (check another plugin's rules, read only; unknown source 400, not installed 404; `POST /import/redirection` is the same for Redirection), `POST /import` (the next 500 checked rows, by token; repeat until `next_offset` is null), `DELETE /import/{token}` (cancel), `GET /export`. Responses use CORE C4's error shape.
- **Developer hooks:** filter `perfredir_is_protected_path( bool $protected, string $path )`; filter `perfredir_log_enabled( bool )`; filter `perfredir_ignore_path( bool, string $path )`; action `perfredir_rule_matched( array $rule, string $path )` (no personal data passed).
- **Admin UI:** one submenu under Tools, "Redirects", with tabs Rules, 404 log, Tools (import, export), Settings. Native list tables (50 per page). Empty states: Rules ("No redirects yet. Add one, or import a CSV."), log (F4). Error states show the cause and fix. A short note names the page-cache limit (§11).
- **Component → flows map** (QUALITY.md §8, item 6):

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Normalizer`, `src/Matcher`, `src/Target` | F1, F2 | administrator; visitor (logged out) |
| `src/RuleStore`, `src/Guard` | F1, F3, F6 | administrator |
| `src/RequestHandler` | F1, F2, F4, F7 | visitor, administrator |
| `src/NotFoundLog`, `src/LogPruner` | F4, F5 | visitor, administrator |
| `src/CsvPorter` | F6 | administrator |
| `src/RulesScreen`, `src/LogScreen`, `src/RestApi` | F1, F3, F4, F6, F9 | administrator; editor (denied) |
| `src/Cli` | F8, F3, F6 | WP-CLI |
| **v0.3** `src/Pattern` | F13 | administrator |
| `src/Companions` | F9 | administrator |
| `src/Lifecycle`, `src/Schema`, `src/Privacy`, `src/Diagnostics` | §14, F7 | administrator |

- **v0.2 components** (one class each, continuing the list above; **v0.2**):
  17. `QueryKey`: reads the query string of the request and of a rule's source, sorts the pairs, and builds a query rule's `lookup_key` and its `query_path_key` (the hash of the path alone) for F11. Used by `RequestHandler` (`request_pairs`), `Matcher` (`stored_pairs`), and `RuleStore` and `Guard` (`encode`); no new rule.
  18. `HitCounter`: the single `UPDATE … SET hits = hits + 1, last_hit = …` after a rule is applied, only if the setting is on; the reset in batches (F10).
  19. `AddressWatcher`: remembers a post's address before a save and, after it, asks `Guard` and `RuleStore` to add the automatic rule (F12). Registered only where §10 says.
  20. **v0.3** `Pattern`: the F13 syntax check, compile test and match. The save-time check is `Pattern::check( string $pattern ): true|WP_Error`, with error codes `perfredir_pattern_{empty,length,backreference,lookaround,group,nested,repeat,compile}`.
  21. **v0.3** `PatternList`: the pattern rules query and their count: `count()` and `rows()` (``SELECT … WHERE `match` = 'regex' ORDER BY id LIMIT 100``), and the 100-pattern cap on save.
- **v0.2 data** (**v0.2**). Two columns and one setting, no new table and nothing outside the database:

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Rules: `hits` (int, default 0), `last_hit` (datetime, null), `origin` (`manual` or `auto`, default `manual`) | added to table `{prefix}perfredir_rules` by a versioned migration (`dbDelta`; existing rows keep their values and get the defaults) | 0, null, `manual` | yes, with the table |
| Rules: `match` gains the value `query` (exact path plus query pairs; the `lookup_key` hashes the path and the sorted pairs); new column `query_path_key` (char 40, NULL for non-query rules, plain index) holds the hash of the path alone, added in a second versioned step (DB_VERSION 3) | the existing `match` column; `query_path_key` | none | yes, with the table |
| **v0.3** Rules: `match` gains the value `regex` (the pattern is in `source`); an upgrade (the next schema number) adds ``KEY match_id (`match`, id)`` | the existing `match` column (`varchar(8)`, so `regex` fits) | none | yes, with the table |
| Settings: count hits, redirect when an address changes (`redirect_on_change`) | the existing option `perfredir_settings` (two more keys) | both off | yes, unless "keep data" |
| Address changes that made no rule: `{reason, old, new, time}`, newest first, at most 20 (`reason` is `front_page`, `protected`, `loop`, `cap`, `invalid` or `error`) | option `perfredir_skipped_changes`, autoload no | none | yes, with the other options; cleared on dismiss |

  Autoloaded data added: none. The schema version in `perfredir_db_version` rises by one; the migration is tested from the v0.1 schema (STANDARDS §5.2). **v0.2** adds one option to uninstall, `perfredir_skipped_changes`; the tables and settings option it uses are the ones §14 already removes.
- **v0.2 REST** (same rules as above): `GET /rules` accepts `orderby=hits|last_hit` and `origin` (`auto` or `manual`; anything else is 400) and each rule shows its `origin`; `DELETE /rules/skipped` dismisses the not-redirected line (manage_options); `POST /rules/hits/reset` (batch; repeat until `next_offset` is null); settings use the existing settings route. Query rules and automatic rules use the existing rule routes.
- **v0.2 hooks:** `AddressWatcher` hooks `pre_post_update` (the old `get_permalink` path, read before the row changes, as a parent or category change is not visible in the old post object alone) and `post_updated` (the new path, then the rule), and is registered only when `is_admin()` is true, the request path starts with the REST prefix, `WP_CLI` is defined, or cron is running; never on another front-end request. `HitCounter` adds no hook (it is called from `RequestHandler`). New developer filter `perfredir_watch_post( bool $watch, WP_Post $post )` and action `perfredir_auto_rule_added( array $rule )` (no personal data passed).
- **v0.2 component → flows map:**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/QueryKey` | F11 | visitor; administrator |
| `src/HitCounter` | F10 | visitor (the write); administrator (the columns) |
| `src/AddressWatcher` | F12 | editor, administrator, WP-CLI |
| `src/Cli` (hits reset), `src/RulesScreen`, `src/RestApi` | F10, F11, F12 | administrator; editor (denied) |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page that loads normally (active vs inactive) | +0 queries, 0 bytes of our output, 0 bytes autoloaded; only two hook registrations | QUALITY.md §5 PR gate |
| A request answered 404, no rule matches | ≤ 3 added queries: 1 rule lookup, 1 log upsert (one statement that also checks the cap); no remote call | a test counting queries on a 404 |
| A request that a rule redirects | 1 added query (the lookup), no write | a test counting queries |
| 404 request, log full | no new row; existing rows still count up; ≤ 3 added queries, the same as an unmatched 404 (F5) | a test with 2,000 rows |
| Rule lookup time on the large fixture (10,000 rules, 2,000 log rows) | recorded; judged nightly (row 109): the target is under 5 ms for the lookup | nightly large-fixture run |
| **v0.2** Front-end page that loads normally, with the v0.2 settings on | still +0 queries, 0 bytes of our output, 0 bytes autoloaded, only the same two hook registrations; `AddressWatcher` is not registered | a test counting hooks and queries on a front-end request |
| **v0.2** A request answered 404 with a query string, no rule matches | still ≤ 3 added queries; the one lookup has at most 12 keys plus one indexed `query_path_key` match | query-count test |
| **v0.2** A request that a rule redirects, counting on | 2 added queries: the lookup and one `UPDATE` (none when counting is off, none for `HEAD`) | query-count test |
| **v0.2** Saving a post with the watcher on | ≤ 3 added queries, on admin or REST only (a lookup, a guard check, one insert) | query-count test on a post save |
| **v0.3** A request answered 404, no rule matches, patterns exist | still ≤ 3 added queries: the lookup, the pattern list (`LIMIT 100`), the log upsert; a 404 that a pattern redirects adds 2 | query-count test |
| **v0.3** A pattern list of 100 at the match limit | recorded; judged nightly (row 109): the target is under 50 ms | nightly large-fixture run |
| **v0.2** Hit reset | batches of ≤ 500 rows, ≤ 20 seconds each | job test |
| Our admin screens | ≤ 12 queries per screen on the large fixture; the log and rule lists paginate at 50 | QUALITY.md §5 |
| Background work | prune and clear in batches of ≤ 500 rows, ≤ 20 seconds each (STANDARDS §4.4); import batches of 500 | job test |

## 11. Compatibility

- WordPress 6.8, PHP 8.0 and the matrix in `research/PRODUCTION_PROFILE.md`.
- **Page caches and CDNs** answer before PHP runs: a rule added after a page was cached may not apply until that cache is cleared; a 404 that a cache serves is not logged. The Rules screen says this. Browsers keep a 301 for a long time: deleting a 301 rule does not remove it from a visitor's browser; the screen says this next to the delete action.
- **Alongside:** other redirect plugins and SEO plugins' redirect modules (F9); WPML and Polylang (language prefixes are part of the path); caching plugins; Broken Link Checker (§13 and F9).
- **Multisite:** active per site, with its own tables and settings (created on `wp_initialize_site`, removed on `wp_uninitialize_site`, STANDARDS §5.5). Network-activation allowed; there is no network-wide rule list in v0.1. A subdirectory or subdomain network is matched by the site's own path.
- Block editor, classic editor, shortcodes and widgets: not used. WooCommerce: nothing to do with its data; product and category addresses are ordinary addresses.

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| Must never 1, §10 | integration, `tests/integration/QueryBudgetTest` | a normal page and a front page add 0 queries; a matched 404 adds 1; an unmatched 404 adds at most 3 |
| P1, F1 | integration, `RequestHandlerTest` | status and `Location` right for 301, 302, 303, 307, 308; 410 with no target; POST untouched |
| P5, P6, F2 | unit, `NormalizerTest`, `MatcherTest` | case, trailing slash, percent-encoding, Unicode, subdirectory, longest prefix, exact beats wildcard |
| P8, F2 | unit, `TargetTest` | the host stays the rule's for remainders `//evil.com`, `\\evil.com`, `%2F%2Fevil.com`, `http://x`, newline |
| P2, Must never 2 | unit, `GuardTest` | every protected path refused on save, import and CLI, and ignored at run time |
| P2, F3 | unit, `GuardTest` | direct loop, indirect loop, wildcard loop, self loop refused; a chain saved and flagged; a chain of 11 refused |
| F3 | integration | a chain redirects once, to the next address |
| P7, F4 | integration + schema test | one upsert; query string dropped; referrer host only; no IP, cookie or user-agent column; nothing in `$_COOKIE` is read |
| F4 | integration | ignored extensions, POST, redirected addresses and WordPress's own guesses are not logged |
| P4, F5 | integration | full log at 2,000: no new row, counts rise, at most 3 added queries (§10); prune in batches of 500 and resumes; clear in batches |
| F6 | unit + integration | export header and formula escaping; check report with line numbers; round trip; 2 MB refusal; 5,000 rows in batches |
| P3, F7 | integration | constant switches off rules and log; the screen still deletes; deactivation redirects nothing |
| F8 | WP-CLI integration | each command, exit codes, `--dry-run` |
| F9 | integration + one Playwright spec | the pre-fill address, escaped, capability-checked; the notice beside an SEO plugin's redirect |
| §13 | integration | the plugin makes no outside request on a page, a cron run or any admin action (STANDARDS §9.1) |
| §14 | upgrade + uninstall test | leftover scan finds nothing after uninstall; "keep data" keeps both tables |
| Multisite | integration on multisite | each site has its own rules and log; a new site gets tables; a deleted site loses them |
| **v0.2** F10 | integration, `HitCounterTest` | off: no write; on: count +1 in one statement; HEAD not counted; reset in batches; counts not exported; 403 for others |
| **v0.2** F11, P5 | unit, `QueryKeyTest`, `MatcherTest` | order ignored, extra pairs dropped, more pairs wins, over-limit sources refused, no query string stored in the log |
| **v0.2** F11, F3 | unit, `GuardTest` | a loop through query rules refused; import and export round trip |
| **v0.2** F12 | integration, `AddressWatcherTest` | slug, parent and permalink-structure changes make a rule; drafts, unchanged addresses, protected addresses, duplicates and the cap do not; changing back removes only an automatic rule |
| **v0.2** Must never 1, §10 | integration, `QueryBudgetTest` | the watcher is not registered on the front end; counting adds one write only on a redirect |
| **v0.2** Upgrade | upgrade test | the migration from the v0.1 schema keeps every rule and adds the columns with their defaults |
| **v0.2** Multisite | integration on multisite | counts and automatic rules belong to their own site |
| **v0.3** F13, P5 | unit, `PatternTest` | the whole-path anchor, order, `$n` cleaning, a PCRE error is no match, the match limit reached without changing a PHP setting; each refused form (backreference, lookaround, other `(?`, nested quantifier, n over 100, 200 characters, the 101st rule, a pattern that does not compile) with its reason |
| **v0.3** F13, F3 | unit, `GuardTest` | a pattern rule whose target matches its own pattern is refused; import, export and `--regex` round trip |
| **v0.3** Must never 1, §10 | integration, `QueryBudgetTest` | a normal page adds 0 queries and reads no pattern; an unmatched 404 with patterns adds at most 3; a pattern-redirected 404 adds 2; the 100-pattern budget test |
| **v0.3** Upgrade | upgrade test | the migration adds `match_id` and keeps every rule |
| P5, P6 (a claim on screen is true) | e2e, `tests/e2e/accuracy.spec.ts` | the rule count, Used and Last used, the Never used view, the diagnostics counts, the deleted-addresses message, the import counts and the redirect limit equal their source (the table, the settings or the seeded file) |

Edge cases to test: empty log; empty rule list; a source with a space, a plus sign, an ampersand or a trailing dot; a very long path (over 255 characters is stored cut, and the cut address is never redirected from); a target with its own query string; a rule whose source is later made a page; a request with a referrer that is not a URL; WPML-style `/fr/old`; a rule list of 10,000; concurrency of two bots hitting one new address (upsert is atomic); the user with `edit_posts` but not `manage_options`. **v0.2:** a query string with `+`, `%20`, an empty value (`?a=`) or a repeated name (`?a=1&a=2`); a count under two requests at once; a post whose address changes twice in one request; a page moved under a parent that is later deleted.

## 13. Privacy, security and outside connections

- **Outside requests: none.** No feature makes one. The readme's "External services" section says so.
- **Personal data.** The 404 log stores a requested path, which a visitor chose and which may, rarely, contain personal text (for example an email address typed into a link). So: query strings are never stored; paths are cut at 255 characters; the log keeps no IP, cookie, user agent or user; the retention default is 30 days; "Clear log" is always on the screen. Because an address cannot be tied to a person, there is no exporter or eraser entry; the privacy-policy suggestion text (`wp_add_privacy_policy_content`) states what the log holds, that entries are deleted after the retention set on the Settings tab (30 days by default) and how to clear it. The text is a fixed string: it names the default of 30 days and says the period can be changed on the Settings tab. It reads no setting, so it costs no query on any admin screen (§10). The referrer host is the site that linked to a page (host only). The log's CSV export (F4) holds the same five fields and no others.
- **Capability and nonce.** `manage_options` for every screen and route (the command line runs as the server user); REST uses the REST nonce; forms use `wp_nonce_field`. The pre-fill address is a GET that changes nothing. All output is escaped (`esc_url`, `esc_html`, `esc_attr`); every input is sanitised (the stored target is validated with `wp_http_validate_url` or as a path on this site). Redirects are sent with `wp_redirect` and the owner-typed host, never `wp_safe_redirect` with request-chosen text (Must never 6); the `x_redirect_by` header names the plugin.
- **Abuse.** The log write is the cost an attacker can make us pay; the cap and the single upsert bound it (§10).

## 14. Install, upgrade, deactivate, uninstall

- **Install:** creates both tables with `dbDelta` and verifies them; a failure shows on our screen, never as a fatal. No notice outside our screens (design-guidance 6).
- **Upgrade:** versioned, idempotent migrations tested from each released version (STANDARDS §5.2). **v0.3** adds the key ``match_id (`match`, id)`` to the rules table.
- **Deactivate:** stops the prune event; redirects nothing; keeps all data.
- **Uninstall:** removes both tables, the options, the transients and the scheduled events, on every site of a network (100 sites at a time). A site where "keep data" is ticked keeps its tables, options and transients; only its events go. Nothing is written outside the database, so nothing else remains.

## 15. Open questions

1. **Parity read (developer, before building):** read Redirection's wordpress.org page and the free plugin, and update the §4 parity table where it differs (status codes, import formats, WP-CLI, hit counts).
   **Answered (#145):** read on 2026-12-30 from `redirection` 5.10.1 (stable tag; the page shows version 5.10.1, tested up to 7.1.5, PHP 7.4 or higher, 2+ million installs). Read: the page's feature text and readme, and in the plugin's source the status-code list, the WP-CLI commands, the import and export formats and the hit count. The zip was downloaded once to a scratch directory outside the repo, read, and deleted; nothing from it is copied or committed. §4's table now carries the build's facts. Free-feature rows that are not in v0.1 are later or not doing; the one free/Pro question (regular expressions) was answered by Mike on 2026-12-31 (#148): free, v0.3, F13.
2. **Detecting another redirect module (developer):** how to detect the redirect modules of the larger SEO plugins without reading their data; the plugin's code or documented constants decide. If one cannot be detected reliably, show nothing for it (F9).
   **Answered (#146):** by a class or a constant only, never by reading the other plugin's data. `Companions::KNOWN` in `src/Companions.php` lists `Redirection` (constant `REDIRECTION_VERSION`), `Safe Redirect Manager` (class `SRM_Safe_Redirect_Manager`) and `Simple 301 Redirects` (class `Simple301Redirects`). Classes are checked with `class_exists( …, false )`, so nothing is autoloaded, and constants with `defined()`. Modules that cannot be told from code are left out, as the comment there lists. Cited: `CompanionsTest::test_a_detected_symbol_is_named_and_the_line_shows`, `test_a_defined_constant_is_named_and_the_line_shows`, `test_no_symbol_no_line`. Open: the three symbols are not yet checked against those plugins' releases; the code's comment places that in the release gate's conflict suite (QUALITY §9).
3. **Measure the numbers (developer):** the 2,000-row log cap, the 10,000-rule cap and the 5 ms lookup target are starting values; confirm them on the large fixture and record the result in the first PR. Change a number only with the measurement.
   **Answered (#146):** the numbers as built: the log keeps at most 2,000 rows (`NotFoundLog::MAX_ROWS`), the rule list holds at most 10,000 rules (`RuleStore::MAX_RULES`), and the lookup target is 5 ms. Measured on 2026-12-30 with one `bin/check --full` run on the PR head: `LargeRuleListTest::test_lookup_time_is_recorded` on the 10,000-rule fixture printed a median of 0.223 ms (single site) and 0.222 ms (multisite), well under 5 ms. No number changes. Cited: `LargeRuleListTest`, and `NotFoundLogTest::test_full_log_adds_no_row_but_counts_up` for the log cap.
4. **Referrer host with an IP address or a very long host (developer):** store as received, cut at 191 characters; confirm that nothing identifying remains.
   **Answered (#146):** only the referrer's host is kept, taken with `wp_parse_url()` and cut at `NotFoundLog::HOST_LENGTH` (191) characters; an IP-address host is kept as written and a missing or unparsable referrer keeps the stored host. Nothing else from the referrer is stored, and the request's own address is never read. Cited: `NotFoundLogTest::test_referrer_host_only_and_kept_when_missing`, `test_an_ip_address_referrer_host_is_stored_as_received`, `test_a_very_long_referrer_host_is_cut_at_191_characters`, and `test_row_holds_no_personal_data`.
5. **Which hook the 410 page uses (developer):** confirm that WordPress and the major themes keep status 410 when they render the not-found template; if a theme resets it, send the header again at the last moment.
   **Answered (#146):** `RequestHandler` sends `status_header( 410 )` and adds a `status_header` filter that turns a 404 header sent later by the theme back into `410 Gone`, so the 410 survives a theme's not-found template. Cited: `RequestHandlerTest::test_410_sends_gone_and_no_location`, `test_410_survives_a_theme_resetting_the_status_to_404`, and `test_plain_404_is_left_alone_when_no_410_rule_applies`. Open: the test uses a stand-in theme callback; it does not check each major theme's template here.
6. **v0.2: the `match` column (developer):** confirm the column is a string, so the value `query` needs no schema change; if it is a fixed set, say so in the first v0.2 PR.
   **Answered (#146):** the `match` column is `varchar(8) NOT NULL` (`src/Schema.php`), a string, so `query` (5 characters) needs no schema change. Nothing in the schema limits it to a fixed set. Cited: `QueryKeyTest` and `RequestHandlerTest::test_a_query_rule_redirects_only_its_own_query_and_drops_extra_pairs`.
7. **v0.2: detecting a REST or CLI save early enough (developer):** confirm that the REST prefix test on the request path is reliable on a site with plain permalinks (`?rest_route=`), and that nothing else on the front end gets the watcher.
   **Answered (#146):** `AddressWatcher::register()` hooks only in a saving context: admin, cron, WP-CLI, or a REST request. A REST request is read from the address (`?rest_route=` on plain permalinks, or the REST prefix at the start of the path), because `rest_api_loaded` has not run yet. Other front-end requests get no hook. Cited: `AddressWatcherTest::test_a_rest_save_makes_the_rule`, `test_it_registers_only_where_posts_are_saved` (which covers `?rest_route=` and a look-alike path).
8. **v0.2: repeated names in a query (developer):** decide from a test whether `?a=1&a=2` is matched as the pair list `[1, 2]` or refused on save; refuse if matching cannot be stated in one sentence.
   **Answered (#146):** refused on save. `QueryKey::encode()` returns `perfredir_query_repeated` for `?a=1&a=2`, so the rule is not saved. A request with a repeated name matches nothing for that name: `QueryKey::request_pairs()` drops both occurrences. Cited: `QueryKeyTest::refusals` (the "repeated name" case) and `RequestHandlerTest::test_pair_order_is_ignored_and_a_repeated_name_does_not_match`.

## 16. Sources

- WordPress.org plugin API and review lists for the plugins in §4, checked 2026-12-25 (`research/performant-redirects.md`).
- WordPress developer reference: `template_redirect`, `wp_redirect`, `status_header`, `wp_add_privacy_policy_content`.
- Factory `STANDARDS.md` §3 to §5 and §9; `CORE.md` C1 to C5, C8, C12, C13; `design-guidance.md`.
