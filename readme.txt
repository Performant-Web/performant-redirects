=== Performant Redirects ===
Tags: redirect, 301, 404, redirects, 404 log
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send one address to another, and see the 404s visitors hit. Adds no database query to a page that loads normally.

== Description ==

Performant Redirects is in development and not yet released.

== Frequently Asked Questions ==

= A new redirect does not work. Why? =

If your site uses a page cache or CDN, a new rule may not apply until that cache is cleared.

= I deleted a 301 but visitors are still sent on. =

Browsers remember a 301 for a long time: visitors who already followed it may still be sent on.

== Changelog ==

= 0.1.0 =
* In development.
* Tools → Redirects: the Rules tab with the list, add and edit form, delete and flatten.
* Tools → Redirects: the 404 log tab, sorted by hits, with Redirect this, Ignore, Delete, bulk delete, Log full and Clear log with progress.
