=== Performant Internal Linking ===
Contributors: performantweb
Tags: internal links, internal linking, orphan pages, link suggestions, seo
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Internal link suggestions as you write, an orphan-page report, and one-click links you can undo. No AI, no account, nothing leaves your site.

== Description ==

Performant Internal Linking is an internal linking plugin that does the whole job on your own site, and all of it is free: no account, no card, no credits.

**What it does**

* **Suggestions while you write.** In the block editor, a sidebar lists posts to link to, and one press on Insert adds the link. In the classic editor you get the same internal link suggestions with the link to copy.
* **A Links report.** See how many links each post has in and out, find orphan pages, and list the posts with "No links out". Remove one link from the report, with Undo. It is the quickest way to link old posts to new posts.
* **Posts that could link here.** For any post, "Find posts that could link here" lists posts that mention it. Insert one link, or tick several and insert them at once, each with its own Undo (also in the History tab).
* **Your own rules.** Set keywords for a post, choose "Leave this post out", list ignored phrases and set a link limit per post.
* **For support and scripts.** WP-CLI commands and a Copy diagnostics block.

**What it never does**

* It never uses AI or any outside service. The matching is plain text matching on your own server.
* It never changes a post unless you press a button for the links you see listed: Insert link, Insert ticked links (each link with its own Undo), Remove link or Undo. No change on save, on a schedule or while indexing.
* It never runs on visitors' pages: nothing is added to them.
* It never marks the links it adds. An inserted link is a plain `<a href>`, with no class, no `rel` and no tracking.


== Frequently Asked Questions ==

= Where do the suggestions come from? =

From the words of your post titles and headings, the keywords you set, and the Yoast SEO or Rank Math focus keyword when one is there. They are matched against the words of the post you are writing. English filler words and plurals are handled. Other languages written with spaces match exact words. Developers can supply a word list with the `perflinking_stop_words` filter.

= Why isn't a link counted? =

Counted: links in the content of posts. Not counted: links in menus (shown as 'In a menu'), widgets, templates, patterns, the Page List block and custom fields.

A plugin that adds links when a page is shown does not put them in the stored content, so they are not counted either. Text made by shortcodes is not read.

= Can I undo a link? =

Yes. Every inserted link has an Undo on the History tab that removes exactly that link, and the post gets a revision where WordPress keeps them. In the block editor an inserted link is an unsaved edit, so the editor's own Undo removes it. A removed link has an Undo too, which puts back exactly that link.

= Do the links stay if I deactivate or delete the plugin? =

Yes. They are ordinary links in the post. Deactivating stops the background jobs and keeps your data.

= Does it work with page builders and the classic editor? =

The classic editor shows the suggestions with the link to copy. Posts built with Elementor are counted and offered as targets. As sources they get copy-only mode, and the plugin never edits them.

= Does it slow my site? =

Nothing runs on visitors' pages. Saving a post only marks it as changed. The index is built in the background, in small batches.

= Does it work on multisite? =

Yes. Each site has its own index and settings. There is no network-wide report.

= Why does it say "Background tasks are not running"? =

The full message is: "Background tasks are not running, so <n> changed posts are waiting. Check Site Health → Status, or press Rebuild index." The index is updated by WordPress's scheduled tasks, and they haven't run for over an hour. Check Site Health → Status for a problem with scheduled events, or press Rebuild index to catch up now.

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

== External services ==

None. The plugin never contacts another host, from the server or from the browser. The text of a post being edited goes only to your site's own REST API, is matched in memory and is not stored.

== Privacy ==

The plugin stores no personal data. Its tables hold post ids, counts, phrases made from titles, headings and keywords, anchors with up to 60 characters of the post's own text on each side, and the record of links added (post ids, anchor, URL and time; no user). No exporter or eraser is needed. WordPress's own revisions record who saved them, as always.

== For developers ==

Filters:

* `perflinking_capability`: the capability needed to use the plugin.
* `perflinking_post_types( array $types )`: the content types tracked, applied after the setting.
* `perflinking_max_posts`: the cap on tracked posts.
* `perflinking_max_phrases`: the cap on stored phrases.
* `perflinking_max_link_rows`: the cap on stored link rows.
* `perflinking_max_content_bytes`: the most content read from one post.
* `perflinking_max_suggestions`: the number of suggestions shown at a time for one post.
* `perflinking_stop_words( array $words, string $locale )`: the filler-word list for a language.
* `perflinking_can_edit( bool $can, WP_Post $post )`: return false to keep the plugin from editing that post.
* `perflinking_suggestions( array $suggestions, int $post_id )`: may remove or reorder suggestions, not add.

Actions:

* `perflinking_link_inserted( int $change_id, int $source_id, int $target_id )`: after a link is inserted.
* `perflinking_link_removed( int $change_id )`: after a link is removed or an inserted link is undone.

== Changelog ==

= 0.1.0 =
* Fix: suggestions for a very long post stay fast when many posts share common words (under 500 ms on the 20,000-post fixture).
* Admin: tick several results on a post's page and press Insert ticked links; each link has its own Undo.
* Fix: a link to a post of a type registered with rewrite off (`?type=slug`) counts for that post, not the home page.
* Admin: each suggestion's line names its number: "Links in" in the block editor, "Score" on the target page.
* Fix: the target page's search says "Reading posts…" until it has counted its posts, not "0 of 0".
* Fix: Cancel shows only while an index is being built, and Build index hides during a build.
* Fix: filtering the Links tab by content type no longer shows an error.
* Admin: a search on the Links tab keeps the sort and the type filter.
* Admin: the History tab lists the links the plugin added, newest first, each with Undo.
* Admin: a page for one post with the posts that could link to it: search, Insert link, Undo and Dismiss on each line.
* Content: Undo removes one link the plugin added, from POST /changes/<id>/undo.
* Readme: what the plugin does, the FAQ, External services and Privacy.
* In development.
* New: link suggestions in copy-only mode in the classic editor and for posts the plugin must not edit: Find link suggestions, then Copy link.
* New: the server side of inserting a link (`POST /links`): nine checks, a revision before and after, and a record of the change for Undo.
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
