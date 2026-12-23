=== Performant Internal Linking ===
Tags: internal links, internal linking, orphan pages, link suggestions, seo
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Internal link suggestions as you write, an orphan-page report, and one-click links you can undo. No AI, no account, nothing leaves your site.

== Description ==

Performant Internal Linking is in development and not yet released.

== Changelog ==

= 0.1.0 =
* In development.
* New: deleting the plugin removes its tables, options, post meta, event log and scheduled jobs on every site (100 sites at a time on a network); with "Keep data" ticked, a site keeps its tables, post meta and event log. Links the plugin inserted stay in the posts.
* New: the Settings tab (content types, link limit per post, ignored phrases) and a "Keep data when the plugin is deleted" box at the foot of every tab.
* New: REST `POST /settings` saves the content types, the link limit per post, the ignored phrases and "Keep data", checking each field and naming the one that is wrong.
* New: a background search for the posts that could link to a given post (REST `POST /scan`), keeping the 50 best matches for 7 days.
* New: REST routes to dismiss a suggested link for a post, so it is never suggested for that post again, and to restore the dismissed ones.
* New: the Tools → Internal Linking screen, with the status header and a Build index button that shows progress and can be cancelled.
* New: the Links tab lists every post with its links in and out, with views for orphans, posts with no links out, left out and not read, a type filter, title search and sorting.
