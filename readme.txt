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

== Frequently Asked Questions ==

= Can I use it from the command line? =

Yes. WP-CLI has four commands (and `cleanup --network`, below, for a network):

* `wp performant-linking index` builds the index.
* `wp performant-linking list [--view=<all|orphans|no-links-out|left-out|not-read>] [--post_type=<type>] [--format=<table|json|csv>]` lists the indexed posts with their link counts.
* `wp performant-linking suggest <post-id> [--format=<format>]` suggests links to add in one post.
* `wp performant-linking inbound <post-id> [--format=<format>]` finds posts that could link to one post.

Exit codes: 0 when the command finished, 1 when a run stopped on an error or the index isn't ready, 2 for a post id that isn't tracked or an unknown `--view` or `--format`.

= What happens to my data when I delete the plugin? =

Deleting the plugin removes its tables, options, post meta, event log and scheduled jobs. Tick "Keep data when the plugin is deleted" to keep the tables, post meta and event log. Links the plugin inserted stay in your posts.

On a large network, run `wp performant-linking cleanup --network` before deleting the plugin: it removes the data site by site, honouring each site's "Keep data". Then delete the plugin.

= How do I ask for help? =

Open Tools → Internal Linking (or Tools → Site Health → Info), copy the Copy diagnostics block and paste it into your support request. It holds counts and settings only: no titles, links or phrases. Nothing is sent from your site.

== Changelog ==

= 0.1.0 =
* In development.
* New: Copy diagnostics at the foot of every tab and in Site Health → Info: counts, limits, settings, job runner and the recent log, with no titles, links or phrases.
* New: WP-CLI commands `wp performant-linking index`, `list`, `suggest` and `inbound`, with exit codes.
* New: `wp performant-linking cleanup --network` removes the plugin's data from every site of a network, 100 sites at a time, honouring each site's "Keep data". Run it before deleting the plugin on a large network.
* New: deleting the plugin removes its tables, options, post meta, event log and scheduled jobs on every site (100 sites at a time on a network); with "Keep data" ticked, a site keeps its tables, post meta and event log. Links the plugin inserted stay in the posts.
* New: the Settings tab (content types, link limit per post, ignored phrases) and a "Keep data when the plugin is deleted" box at the foot of every tab.
* New: REST `POST /settings` saves the content types, the link limit per post, the ignored phrases and "Keep data", checking each field and naming the one that is wrong.
* New: a background search for the posts that could link to a given post (REST `POST /scan`), keeping the 50 best matches for 7 days.
* New: REST routes to dismiss a suggested link for a post, so it is never suggested for that post again, and to restore the dismissed ones.
* New: the Tools → Internal Linking screen, with the status header and a Build index button that shows progress and can be cancelled.
* New: the Links tab lists every post with its links in and out, with views for orphans, posts with no links out, left out and not read, a type filter, title search and sorting.
