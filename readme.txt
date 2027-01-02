=== Performant Redirects ===
Contributors: performantweb
Tags: redirect, 301, 404, redirects, 404 log
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send one address to another, and see the 404s visitors hit. Adds no database query to a page that loads normally.

== Description ==

Performant Redirects sends an old address to a new one with a 301, 302, 303, 307 or 308 redirect, or answers it with 410 Gone. It also records the addresses visitors ask for that do not exist, so you can see which old links matter.

Add rules on the Tools → Redirects screen, from the command line, or by importing a CSV file. A rule runs only when WordPress would answer a request with "not found", so a page that loads normally runs no plugin query.

Rules can also match query-string values such as `/page?m=1`. Two optional settings are off by default: count how often each rule is used, and add a redirect when a published post or page changes its address.

== External services ==

Performant Redirects does not send anything to an outside service. It makes no outside requests, and it has no telemetry.

== Frequently Asked Questions ==

= A new redirect does not work. Why? =

If your site uses a page cache or CDN, a new rule may not apply until that cache is cleared.

= Can I use regular expressions? =

Yes. Choose "Regular expression" under Match when you add a redirect. The pattern matches the whole path, and `$1` to `$9` in the target stand for the parts in brackets. Back-references, lookarounds and nested repeats are not allowed. A pattern can be up to 200 characters, `{m,n}` repeats go up to 100, and you can keep up to 100 pattern rules. Patterns run only on addresses that would otherwise be a 404, so they never slow down or change a page that exists.

= I changed my permalink structure. How do I redirect the old addresses? =

Add one pattern rule for each old structure (Match: "Regular expression"). A rule covers every post under that structure, so you do not need one per post. For a day-and-name structure such as `/2020/05/17/hello-world`, use the source `/(\d{4})/(\d{2})/(\d{2})/([^/]+)` and the target `/$4`. For a month-and-name structure such as `/2020/05/hello-world`, use the source `/(\d{4})/(\d{2})/([^/]+)` and the target `/$3`. A single post or page whose address changes is already covered automatically. Patterns run only on addresses that would otherwise be a 404.

= I deleted a 301 but visitors are still sent on. =

Browsers remember a 301 for a long time: visitors who already followed it may still be sent on.

= How can another plugin link to a pre-filled add form? =
Link to `/wp-admin/tools.php?page=performant-redirects&add_source=/old&add_target=/new`. An administrator who opens that link sees the Rules tab with the Add form filled in. Nothing is saved until they press Add redirect.

== WP-CLI ==

* `wp performant-redirects list [--format=<table|csv|json|count>] [--search=<text>]`
* `wp performant-redirects add <source> [<target>] [--kind=<301|302|303|307|308|410>] [--regex]`
* `wp performant-redirects delete <id>... | --all [--yes]`
* `wp performant-redirects import <file> [--dry-run] [--replace]`
* `wp performant-redirects export [<file>]`
* `wp performant-redirects log [--limit=<n>] [--format=<table|csv|json>]`
* `wp performant-redirects log clear [--yes]`
* `wp performant-redirects prune`
* `wp performant-redirects hits reset`

A refused rule or a missing id exits with status 1.

== Changelog ==

= 0.3.0 =
* In development.
* Readme FAQ: how to redirect old permalink structures with one pattern rule, with examples tested in `RequestHandlerTest`.
* Rules can use the 303 (see other) and 308 (permanent, method kept) redirect codes: as the kind on the Redirects screen, in CSV and JSON files, and with `--kind`. The default stays 301.
* The 404 log can redirect several ticked addresses to one target in one step; each still passes the loop and protected-address checks.
* The 404 log can be downloaded as a CSV file (address, referrer host, hits, first and last seen), with the same formula protection as the rules export.
* Rules can be exported and imported as JSON too (Tools tab, or `export --format=json`); the import tells the two formats apart and checks a JSON file the same way as a CSV.
* Rules can be imported from the Redirection plugin (Tools tab, or `import --from=redirection`), read only, through the same check as a CSV, including 303 and 308 redirects. Rows with unsupported codes, actions or match types are listed as skipped.
* Rules can also be imported from WP 301 Redirects (Tools tab, or `import --from=wp-301-redirects`), read only, through the same check. Disabled rules and rules that point to a post are listed as skipped.
* Rules can also be imported from Simple 301 Redirects (Tools tab, or `import --from=simple-301-redirects`), read only, through the same check. Wildcards that only work while its wildcard switch is on, and patterns we cannot state exactly, are listed as skipped.
* Rules can also be imported from Safe Redirect Manager (Tools tab, or `import --from=safe-redirect-manager`), read only, through the same check. Published rules with a code we offer import; drafts, rules without a code and sources we cannot state exactly are listed as skipped.
* CSV export and import and `wp performant-redirects add --regex` handle regular-expression redirects (`regex` in the match column).
* The Rules screen can add and edit regular-expression redirects (a Match choice), tags them "Pattern" in the list, and shows why a pattern was refused.
* Pattern rules now apply when a visitor asks for a missing page, after exact, query and wildcard rules, lowest ID first. A pattern that takes too long to test counts as no match. `$1` to `$9` in the target are the groups the pattern captured.
* The rules table gets an index on the match type and the ID, so the list of pattern rules is read through an index. The upgrade keeps every rule.

= 0.2.0 =
* In development.
* Query rules (`/page?m=1`) now apply when a visitor asks for a missing page. A query rule is used before a plain rule for the same path, and a rule with more matching values is used first. The visitor's own query string is matched but never stored or copied to the redirect.
* Upgrade: your existing rules are kept as they are. Each rule gets a hit count, a last-used date and a record of whether you or the plugin made it.
* New setting, off by default: when a published post or page changes its address, add a 301 from the old address. It runs only where posts are saved (admin, REST, WP-CLI, cron), never on a visitor's page. Changes it could not redirect (a protected address, the front page, a loop, the rule cap) are kept, at most 20, for the Rules screen.
* New setting, off by default: "Count how often each rule is used". With it on, each redirected GET (a 410 included, HEAD not) adds one to the rule's count and sets its last use, in one database write; with it off nothing is written. Changing a rule's source starts its count again; changing its target keeps it. Copy diagnostics shows "Hit counting: On/Off".
* The Rules list shows "Used" and "Last used" (sortable; "Not counting" while the setting is off), a "Never used" view, and a "Reset counts" bulk action that resets every rule in steps of 500 (this needs JavaScript; without it one click resets only the first 500 rules, and `wp performant-redirects hits reset` resets them all). `wp performant-redirects hits reset` clears every count at once. CSV files never carry counts.
* Rules made automatically are labelled "Added automatically", and the Rules screen can show only those. Editing one makes it yours, so changing its address back never deletes it. The Rules screen shows one line for each change that was not redirected, until you dismiss it.
* The release zip no longer includes the repository's SECURITY.md or its docs folder.

= 0.1.0 =
* Copy diagnostics: a Performant Redirects section in Site Health → Info and a copy box on the Settings tab, with versions, counts and settings only.
* Uninstall removes the scheduled log clean-up on every site of a network. It also removes the redirect and log tables, the settings and the stored counts, unless "Keep redirects and the log when the plugin is deleted" is ticked; with it ticked, those stay.
* Privacy: suggested privacy-policy text saying what the 404 log keeps and for how long.
* WP-CLI: list, add, delete, import, export, log, log clear and prune.
* WP-CLI: import of a directory or missing file exits 1 with "Cannot read"; import and export name a missing table.
* Settings: an ignore path such as /tmp/* keeps its slash when saved.
* In development.
* Tools → Redirects: the Rules tab with the list, add and edit form, delete and flatten.
* Tools → Redirects: the Tools tab (CSV check, import with progress and cancel, export) and the Settings tab (log retention, ignore list, keep data).
* Tools → Redirects: the 404 log tab, sorted by hits, with Redirect this, Ignore, Delete, bulk delete, Log full and Clear log with progress.
