# SPEC: Performant Internal Linking

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-internal-linking` (free on WordPress.org when checked 2026-12-06; recheck before submission) |
| Status | draft |
| Category | search-growth |
| Last updated | 2026-12-25 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-internal-linking.md` (figures of 2026-12-06), rechecked in §4 and §16 |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perflinking_` (options, hooks, tables; post meta `_perflinking_`); REST `performant-linking/v1`; namespace `Performant\InternalLinking`; CLI `wp performant-linking` |

## 1. One-liner

Internal link suggestions as you write, an orphan-page report, and one-click links you can undo. No AI, no account, nothing leaves your site.

(141 characters.)

## 2. The problem and who has it

A site with a few hundred posts has pages nobody links to and posts that mention a topic the site already covers without linking to it. Finding those by hand means remembering every post. The plugins that help either add links automatically from keyword rules the owner must write first, or get their suggestions from an AI engine that is paid for in credits (§4).

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Writer or editor | "While I write, show me which of our pages this post should link to" | A short list in the editor, each with the exact words to link, added in one press and undone as easily |
| Site owner or SEO consultant | Find the pages nothing links to, and fix them | One report with inbound and outbound counts; for an orphan, the posts that already mention it |
| Agency or developer | Add it to a client site without a slow site, an AI bill or an account | Nothing runs on visitors' pages; the index builds in small batches; nothing is sent anywhere |

## 3. Evidence: the pains we fix

From 83 one- and two-star reviews of the category's top plugins, keyword-tagged, 20% from the last 24 months (factory research, 2026-12-06), and the pages read on the dates in §16. Review links marked "research" were collected on 2026-12-06 and not opened again.

| # | Pain | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | The plugin crashes or slows the site (48% of the low-star reviews are crash or performance reports) | [Crashed my site](https://wordpress.org/support/topic/crashed-my-site-137/) (research), [Very irrelevant, slows down website](https://wordpress.org/support/topic/very-irrelevant-slows-down-website/) | Nothing runs on visitors' pages. The index is built by the job runner in batches of 50 posts; saving a post only marks it (Must never 4, 5; §10) |
| P2 | A promotion in the admin that comes back after it is dismissed | [Banner in Admin that shows everywhere and can't be removed](https://wordpress.org/support/topic/banner-in-admin-that-shows-everywhere-and-cant-be-removed/), [Admin dashboard advert cannot be dismissed](https://wordpress.org/support/topic/admin-dashboard-advert-cannot-be-dismissed/) (the reviewer names a discount-coupon advert; the plugin's author replied that a script conflict was fixed in version 0.9.2) | STANDARDS N1 to N3: one submenu, no notice or banner anywhere, no promotion; the org pain suite tests it |
| P3 | An AI bill: a reviewer reports 16,414,829 tokens used in 24 hours on a site with 250 posts | [Link Whisper AI tool used 16,414,829 tokens in 24 hours](https://wordpress.org/support/topic/link-whisper-ai-tool-used-16414829-tokens-in-24-hours-2/) | No AI and no outside service at all: suggestions come from text matching on the site's own server (Must never 1) |
| P4 | Billing and licensing (39% of the low-star reviews) | [charging twice for site analysis and plugin functions](https://wordpress.org/support/topic/charging-twice-for-site-analysis-and-plugin-functions/) (research), [The free tier isn't sufficient to decide whether pro will work at all](https://wordpress.org/support/topic/the-free-tier-isnt-sufficient-to-decide-whether-pro-will-work-at-all/) | No account, no card, no credits. Suggestions, the report and adding links to old posts are all in the free plugin (§7) |
| P5 | Links that disappear | [The Internal Links Are removed every night.](https://wordpress.org/support/topic/the-internal-links-are-removed-every-night/) (research) | A link the plugin adds is an ordinary link in the post's content. It stays when the plugin is switched off or deleted, and is removed only by Undo or by editing the post (F5, §14) |
| P6 | Suggestions that don't fit | [Very irrelevant, slows down website](https://wordpress.org/support/topic/very-irrelevant-slows-down-website/) | A suggestion is made only where a post's title, a heading or a keyword the owner set appears in the text, and it shows which of those matched. Dismiss, ignored phrases and "leave this post out" keep the list clean (F2, F3) |

## 4. Competitors and our angle

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [Internal Link Juicer](https://wordpress.org/plugins/internal-links/) | 100,000+ | 2026-11-18 (API, 12-06); "1 month ago" on the page copy of 2026-12-18 | 4.7/5 (539: 481 five-star, 22, 11, 3, 22 one-star; 5% are 1–2★) | Automatic links from keywords set per post, with limits per page and per target, a blacklist, and a statistics dashboard; its page says it keeps its own index | Its page describes links made from keywords the owner sets for each post, and no suggestions of where to link. Its FAQ says links are "generated before output" and the stored content is not changed. Taxonomies, custom fields, keyword import from titles and from Yoast SEO or Rank Math, and the full link detail view are in its Pro version. Requires WordPress 5.9 and PHP 7.1 |
| [Link Whisper Free](https://wordpress.org/plugins/link-whisper/) | 30,000+ | 2026-11-21 (API, 12-06); "4 weeks ago" on the page copy of 2026-12-18 | 4.1/5 (153: 111, 9, 1, 8, 24; 21% are 1–2★) | The closest product: link suggestions inside the editor, a links report with inbound and outbound counts, orphan page detection | Its page says the plugin connects to its AI engine on activation and that suggestions come from that AI; its changelog describes AI use paid in credits. Adding inbound links to old pages, adding several links at once, automatic linking and target keywords are in its Premium list. Requires WordPress 4.6 |
| [Internal Links Manager](https://wordpress.org/plugins/seo-automated-link-building/) | 10,000+ | 2026-10-20 (API, 12-06); "2 months ago" on the page copy of 2026-12-18 | 4.8/5 (33: 28, 4, 0, 0, 1; 3% are 1–2★) | Automatic linking from a keyword list, with import and export and click statistics | Its page lists no link suggestions and no report of pages without links. WooCommerce and custom field support, caching and category conditions are in its Pro version |
| [SEO WRITING](https://wordpress.org/plugins/seowriting/) | 20,000+ | 2026-12-04 (API, 12-06); "5 hours ago" on the page copy of 2026-12-18 | 4.9/5 (120: 113, 6, 0, 0, 1; 1% are 1–2★) | An AI article writer that publishes to WordPress; finds internal links with its own semantic search | A different product: its page says an account with its web app is required, and the articles and the link search are made there |

**Our angle in one sentence:** link suggestions an author can trust and an orphan report that leads to a fix, made by plain text matching on the site itself, so there is no AI, no credit meter, no account, and nothing for visitors' pages to wait on.

**Parity with the closest competitor's free version.** Read from the wordpress.org pages on the dates in §16 (descriptions and changelogs only; no plugin was installed). The closest free plugin is Link Whisper Free; the free features of Internal Link Juicer, the most installed, are added below it.

| Their free version | Ours | Where |
| --- | --- | --- |
| AI-powered link suggestions inside the editor | v0.1, without AI: suggestions come from the site's own titles, headings and keywords | F3, Must never 1 |
| Suggestions in real time, inserted by copy and paste | v0.1: suggestions when the panel is opened and on Refresh; inserted in one press in the block editor, by copying the link in the classic editor | F3 |
| Suggestions by topic, keywords and meaning, not only exact matches | v0.1 for keywords and phrases, with plurals and filler words handled for English. Matching by meaning: not doing, it needs a model | F1, Must never 1 |
| Accept, edit or ignore a suggestion | v0.1: Insert, Dismiss; an inserted link is an ordinary link the editor can change | F3 |
| Orphan page detection | v0.1 | F4 |
| Links report: inbound links per post, outbound internal and external counts | v0.1 | F4 |
| Link health report: orphans and link distribution | v0.1: the status header's counts and the report's filters (orphans, no outbound links) | F4, F6 |
| Ignore certain words or phrases | v0.1 | F2 |
| Option to open internal links in a new tab | not doing: an inserted link is a plain link, and the editor's own link control has "Open in new tab" for the ones that need it | — |
| About 23 languages | v0.1 for any language written with spaces between words; English also gets filler words and plurals handled. More built-in word lists later; languages without spaces later | F1 |
| Custom post types and WooCommerce | v0.1: every viewable post type, products included | F1 |
| A dashboard and a setup wizard (changelog) | v0.1: the status header is the dashboard; no wizard, one "Build index" button | F6 |
| Click tracking (changelog) | not doing: it records what visitors do | — |
| Google Search Console connection for target keywords (changelog) | not doing in v0.1: keywords are set by the owner or read from the SEO plugin already on the site | F1 |
| Broken link report (changelog; its Premium list also has it) | not doing: that is a link checker's job | — |
| Optional sharing of usage data | not doing: nothing is ever sent | Must never 1 |
| *Premium:* add inbound links to old pages | v0.1, one link at a time, each with Undo | F5 |
| *Premium:* target keywords, with import from Yoast SEO and Rank Math | v0.1: keywords per post, and the focus keyword of either SEO plugin read where present | F1, F2 |
| *Premium:* add several links at once; automatic linking from keywords | later, and only as links written into the content with a preview and Undo | §7 |
| *Premium:* add, edit or delete links from the report | v0.1 for adding (F5) and Undo; editing and deleting other links later | F5 |
| *Internal Link Juicer:* automatic links from configured keywords, generated when a page is shown | not doing at output time (Must never 5); automatic linking written into the content is the "later" row above | §7 |
| *Internal Link Juicer:* keyword panel in the post editor | v0.1 | F2 |
| *Internal Link Juicer:* blacklist individual posts; whitelist post types | v0.1: "Leave this post out"; content types setting | F2, F6 |
| *Internal Link Juicer:* limits on links per page and per target | v0.1: a link limit per post; never a second link to a target the post already links to | F3, Must never 6 |
| *Internal Link Juicer:* placeholders inside keywords for varied anchor text | not doing: the anchor is the words the author already wrote | F3 |
| *Internal Link Juicer:* link output templates | not doing: a plain `<a href>`, styled by the theme | F5 |
| *Internal Link Juicer:* filterable, sortable statistics dashboard | v0.1: the Links report | F4 |
| *Internal Link Juicer:* its own index for performance; works with shortcode output | v0.1: the index. Text produced by shortcodes is not read (later) | F1 |
| *The "later" rows above, taken up in v0.2.* More built-in word lists | **v0.2**: German, Spanish and Dutch, beside English; matching on exact terms stays for every other language | F7 |
| *The "later" rows above, taken up in v0.2.* Languages written without spaces | **v0.2**: Chinese and Japanese text (Han, Hiragana and Katakana), one character to a term, with a longer minimum for titles and headings. Other languages without spaces: not yet, see §15.6 | F8 |
| *The "later" rows above, left for Mike to decide.* Add several links at once; automatic linking from keywords; editing and deleting links from the report; text made by shortcodes | **not in v0.2**: each needs a change to §6 or runs other plugins' code. They stay "later" until it is decided; the PR that wrote v0.2 lists them with a recommendation | §7 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | Internal Linking |
| Tags (up to 5) | internal links, internal linking, orphan pages, link suggestions, seo |
| Other phrases for the readme | internal linking plugin; internal link suggestions; find orphan pages; internal links without AI; link old posts to new posts |

How these were chosen: the category's plugins are named for "internal links" and "internal linking" (§4); "orphan pages" is the report people look for by name. Volumes were not measured (METHOD.md, known limits). No tag names another plugin.

## 6. Must never

On top of STANDARDS §1. Checked against §4: rule 2 leaves out what the most installed plugin does (automatic links from keyword rules, generated when a page is shown). Suggestions with a one-press insert do the same job with the author in control, and automatic linking written into the content is a "later" row.

1. **Use AI, or any outside service.** Suggestions come from plain text matching that the plugin runs on the site's own server: the words of titles, headings and the keywords the owner sets, compared with the words of a post. No model, no embeddings, no hosted engine. The plugin makes no outbound HTTP request of any kind (outbound-request test on every flow; a test also asserts that `src/` calls no HTTP function).
2. **Change content without an explicit action on that one link.** The server changes a post only when a user who may edit that post presses "Insert link" on one suggestion, or "Undo" on one change. One press, one link. No automatic linking, no bulk insert, no change on save, on a schedule or during indexing.
3. **Make a change that can't be undone.** Every link the server inserts is recorded with an Undo that removes exactly that link, and the post gets a revision of the content before and after, wherever WordPress keeps revisions for it. A link inserted in the block editor is an unsaved edit: the editor's own Undo removes it, and saving makes a revision as for any edit.
4. **Do unbounded work** (STANDARDS N8). Saving a post only marks its row. Content is read and matched in the job runner, in time-limited batches, or in the one request a person started (the suggestions for one post, one insert), within the caps of §9 and §10. Every table has a row cap.
5. **Do anything on visitors' pages.** No link is generated when a page is shown: the plugin registers no callback on `the_content` or on any other hook that runs while a page is rendered, and loads nothing there (+0 queries, no markup).
6. **Over-link.** Never suggest a link to a post the source already links to, a link from a post to itself, or more links once the post is at its link limit; never more than 10 suggestions at a time for one post that is being written or read (F3 and `wp performant-linking suggest`), unless a developer's filter raises it; the F5 search, which lists sources for one target, keeps its own limit of 50; never inside an existing link, a heading, code or a button.
7. **Damage a post.** An insert wraps the anchor's exact words in `<a href>` and changes nothing else: the content before and after differs only by those tags, and the block editor reports no invalid block. It never edits a post another user has open, or a post made with a page builder.
8. **Suggest what the owner ruled out, or what isn't public.** A post marked "Leave this post out" is never a source or a target; a dismissed pair is never suggested again; an ignored phrase never matches. Drafts, private, scheduled and password-protected posts are never targets and never appear in any list.
9. **Mark the links it adds.** No class, `rel`, `data-` attribute or tracking parameter: an inserted link is `<a href="<the target's permalink>">` and nothing more.

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| The link index: which post links to which, inbound and outbound counts, phrases for each post, built in the background | yes, up to 20,000 posts |
| Link suggestions while writing in the block editor, inserted in one press | yes |
| Link suggestions in the classic editor, with the link to copy | yes |
| Keywords per post, "Leave this post out", ignored phrases, a link limit per post | yes |
| Links report: inbound, outbound internal, outbound external, orphans, posts with no outbound links | yes |
| For any post: find the posts that could link to it, insert one link at a time, Undo, a history of changes | yes |
| WP-CLI, Copy diagnostics, Site Health info | yes |

The plugin does the whole internal-linking job for one site, and all of it is free: no account, no card, no credits, nothing sent anywhere.

**Not doing (v1), and why:**
- **AI, matching by meaning, or any outside service** (Must never 1).
- **Automatic linking from keyword rules, and adding several links at once.** Later, and only as links written into the content, with a preview of every change and an Undo for each. v0.1 changes one link per press.
- **Links generated when a page is shown.** Never: it is work on every page load, and the links exist only while the plugin runs (Must never 5, P5).
- **One-press insert in the classic editor and in page builders.** v0.1 lists the suggestions there with the link to copy. Editing a builder's stored data safely needs each builder's own format.
- **Links in or from taxonomy archives, custom fields, widgets, templates, synced patterns and shortcode output.** Each is a new place to read and to edit safely; added from support requests. The report says what it does not count (F4).
- **Click tracking.** It records what visitors do.
- **Keywords from Google Search Console.** An outside service; the owner's keywords and the SEO plugin's focus keyword cover v0.1.
- **Broken links, and changing a URL across the site.** A link checker's job.
- **Editing or deleting existing links from the report.** The editor does that; v0.1 adds links and undoes its own.
- **Built-in filler-word lists for languages other than English, and languages written without spaces.** A filter supplies a list in v0.1 (§9).
- **A network-wide report on multisite.** Each site has its own.

**Scope of v0.2** (written 2026-12-25 from the "later" lists above; v0.1 does not change, and v0.2 work does not wait for v0.1's release):

| Capability | In v0.2 |
| --- | --- |
| **v0.2** F7: built-in word lists for German, Spanish and Dutch, so filler words are dropped on those sites | yes |
| **v0.2** F8: Chinese and Japanese text matched one character to a term | yes |

Still **later**, because each needs a decision about §6 or about running other code: adding several links at once and automatic linking from keyword rules (both against Must never 2 as written); editing and deleting existing links from the report (Must never 2 and 7); reading text made by shortcodes (it runs other plugins' code in a background job, against Must never 4). Languages without spaces other than Chinese and Japanese, built-in lists for further languages, and plural endings outside English: later, from support requests. Pro candidates stay where they are.

## 8. User flows and acceptance criteria

Each flow says where its code lives (namespace `Performant\InternalLinking`, under `src/`; the editor script under `assets/`), its empty and error states, and what it leaves out. Capability for our screen, its routes and its actions: `manage_options` (filter `perflinking_capability`). The editor panel, the suggestions for a post, its keywords and its dismissals need `edit_post` for that post. v0.1 is done when every box is ticked.

**Build order.** Milestone 1: the check of open question 1 (its first task), `Lifecycle`, the tables, `Text\Normalizer`, `Text\Extractor`, the index (F1) with the `title`, `heading` and `keyword` phrase sources (the fixture sets the keyword meta directly), the drain, the linking fixture (§12), the screen's shell with the status header and the Links tab (F4). Milestone 2: `Suggest\Matcher`, `Suggest\Ranker`, the editor panel with keywords and "Leave this post out" (F2), suggestions in both editors (F3), the `seo` phrase source. Milestone 3: finding posts that could link to a page, Insert, Undo and the History tab (F5). Milestone 4: the Settings tab, WP-CLI, Copy diagnostics, the multisite suite (F6). Open question 1 is settled at the start of milestone 1, question 2 the `seo` source in milestone 2, question 3 milestone 3, question 4 milestone 1's batch size, question 5 the block editor's Insert in milestone 2.

**Words used below.**
- A *tracked post* is a published post of a tracked content type, without a password, that has a row in the posts table and is not marked gone. The tracked content types are every viewable post type (`is_post_type_viewable()`), attachments excluded, unless the owner unticks some on the Settings tab (F6). A post that is being written (a draft) is not a tracked post, but it gets suggestions (F3): only targets must be tracked posts.
- A post is *left out* when its "Leave this post out of link suggestions" box is ticked (F2). It stays a tracked post and stays in the report.
- A *term* is one word after `Text\Normalizer` has processed it (F1). A *phrase* is an ordered list of 1 to 10 terms that stands for one tracked post: its *target*. Each phrase has a *source* (`keyword`, `seo`, `title`, `heading`).
- *Eligible text* is the part of a post's content where a link may be suggested (F1). A *match* is a place in eligible text where a phrase occurs, as F3 defines it. The *anchor* is the matched words exactly as written.
- A *suggestion* is one proposed link: a source post, a target, an anchor and a score.
- An *internal link* is an `<a href>` in a post's stored content that points into the site itself (F1 says exactly when). It is *resolved* when it points to another tracked post.
- An *orphan* is a tracked post that is not left out, has no resolved internal link pointing to it from another tracked post, is not in a menu, and is neither the front page nor the posts page.
- *The index* is the posts, phrases and links tables. *An index run* is Build index, Rebuild index or `wp performant-linking index`. *The drain* is the recurring background job of F1. *The status header* is the coloured line above the tabs (F6).

**F1 The index.** Code: `Index\Posts` (the rows and the hooks that keep them), `Index\Indexer` (one post), `Index\Phrases`, `Index\Links`, `Index\Menus`, `Text\Extractor`, `Text\Normalizer`, `Jobs\IndexJob`.

*Starting it.* Activation builds nothing. The index is built when the owner presses "Build index" on our screen (or in the editor panel, which shows the same button to a user with our capability), or runs `wp performant-linking index`. A run reads every post, so it starts on purpose and never on all sites of a network at once. Until the first run's inventory has finished, the plugin's hooks do nothing and cost no query.

*An index run* has four steps, each in batches through CORE C5, with progress (posts read of total) and Cancel:
1. **Inventory**, 500 posts a batch: add a row (`state` `new`, `queued` 1) for each post that qualifies and has none; mark gone the rows whose post is no longer published, tracked or free of a password; refresh `post_type`, `modified` and `left_out`. When more posts qualify than the cap (20,000, filter `perflinking_max_posts`), the newest by `post_modified_gmt` are kept (ties: the higher id first) and the real total is stored for the status header. When the inventory finishes, the autoloaded option `perflinking_built` is set to `1`.
2. **Menus**: `Index\Menus` sets `in_menu` on every row (see below).
3. **Read**, 50 posts or 20 seconds a batch, newest `modified` first: every row is marked `queued`, then `Index\Indexer` reads each queued row and clears the mark.
4. **Clean up**: each row marked gone is deleted with its phrases, its link rows in either direction (as source and as target) and the stored suggestions that name it on either side; then `in_links` is recounted for each post it linked to.

Cancel stops within one batch. During the read step, rows already read keep their results; the rest stay `queued` and the drain reads them. During the first run's inventory, the rows written so far stay, `perflinking_built` stays unset, the screen still shows "No index yet", and the next Build index goes through the inventory again (it only adds what is missing). After an inventory has finished and before the menus step has, Cancel sets `menus_dirty`, so the drain's next run sets `in_menu`. The date in the status header's green line is that of the last run that finished; when none has, the time the first inventory finished.

*Reading one post* (`Index\Indexer`). Content larger than 1,048,576 bytes is not read: `state` `skipped`. Otherwise `Text\Extractor` walks `post_content` once with WordPress's HTML tag processor (no regular expressions over HTML) and returns the eligible text, the links, the `h2` and `h3` headings, and the word count. Then, in this order: the post's link rows are replaced (`Index\Links`); its phrase rows are replaced (`Index\Phrases`); its counts, `indexed` time and `state` `indexed` are written and `queued` cleared; `in_links` is recounted for every target that was or is now linked from it. An error thrown while reading a post sets `state` `failed` with the message in `detail`, writes one event-log entry, and the job goes on to the next post (STANDARDS N10).

| `state` | Shown as | When | Fix shown |
| --- | --- | --- | --- |
| `new` | Not read yet | the row exists and the post has never been read | "Waiting for the background job" (or Rebuild index) |
| `indexed` | (the counts) | the post was read | — |
| `skipped` | Too large to read | the content is over 1,048,576 bytes | "Split the post, or raise the limit with the `perflinking_max_content_bytes` filter" |
| `failed` | Could not be read | an error was thrown while reading it | the error message, and "Rebuild index tries again" |

*Eligible text* (`Text\Extractor`). A text node of the content is eligible when all of these hold:
- it is not inside an `a`, `h1` to `h6`, `code`, `pre`, `script`, `style`, `textarea`, `button`, `label` or `figcaption` element;
- when the content has blocks (it contains `<!-- wp:`), the innermost block around it is `core/paragraph` or `core/list-item`. Content without blocks has no such condition.

Inside an eligible text node, a *run* ends at an HTML entity (`&…;`) and at a `[` … `]` span (a shortcode or anything else in square brackets is skipped). A run is cut into *segments* at each of `. , ; : ! ? ( ) " “ ” – —` and at a line break. A match lies inside one segment, so it never crosses a tag, an entity, a shortcode or a sentence break. Only the first 5,000 terms of a post's eligible text are used.

*Terms* (`Text\Normalizer`). A title, a heading or a keyword first has its tags stripped and its HTML entities decoded, and all its words form one list (punctuation only separates words; segments apply to a post's text alone). Then, for any text, in this order: lower-case (`mb_strtolower`); accents removed (`remove_accents()`); the apostrophes `'` and `’` removed; the text split into words at every character that is not a letter or a digit; words longer than 40 characters cut to 40. On a site whose locale begins with `en`, two more steps: the filler words of `src/data/stopwords-en.php` are dropped, and words of 4 letters or more have a simple plural ending removed by the first rule that applies: `ies` becomes `y` (not after `a` or `e`); `es` becomes `e` (not after `a`, `e` or `o`); a final `s` is removed (not after `u` or `s`). So `roses` and `rose` are both `rose`, `policies` is `policy`, `glass` and `focus` are unchanged. It joins simple plurals and is not a full stemmer (`boxes` becomes `boxe`). On other locales no word is dropped and no plural ending is removed, unless the `perflinking_stop_words` filter returns a list; the 40-character cut applies on every locale. The English list is exactly: a, about, also, am, an, and, are, as, at, be, been, being, but, by, can, could, did, do, does, for, from, had, has, have, here, how, i, if, in, into, is, it, its, just, me, more, most, my, no, not, of, on, or, our, out, over, should, so, than, that, the, their, them, then, there, these, they, this, those, to, under, up, very, was, we, were, what, when, where, which, who, why, will, with, would, you, your.

*Phrases* (`Index\Phrases`). A left-out post has no phrases. For every other tracked post, each line below makes phrases with that post as the target:

| `source` | Shown as | Taken from | Terms allowed | Occurs in a segment when | Score |
| --- | --- | --- | --- | --- | --- |
| `keyword` | Keyword | the post's keywords (F2), 10 at most | 1 to 6 | all its terms appear, in order, one after another | 100 |
| `seo` | SEO keyword | the focus keyword stored by Yoast SEO or Rank Math in the post's meta, when present; a comma-separated value gives one phrase per part, 5 at most | 1 to 6 | the same | 90 |
| `title` | Title | the post's title; the first 10 terms when it has more | 2 to 10 | with 2 or 3 terms: all of them, in order, one after another. With *n* of 4 or more: a stretch of at least max(3, ⌈n ÷ 2⌉) of its terms, in order, one after another | 80 × matched terms ÷ n, rounded down |
| `heading` | Heading | each `h2` and `h3` of the content, the first 20 | 2 to 6 | all its terms, in order, one after another | 40 |

A candidate with fewer or more terms than its line allows is not stored (so a one-word title gives no phrase; the owner adds a keyword instead). A one-term phrase needs a term of 3 characters or more. When two sources give a post the same terms, only the higher-scoring one is stored. Each phrase is stored with a lookup key, the MD5 of its first two terms (of its one term for a one-term phrase); a `title` phrase of 4 or more terms is stored once for each pair of neighbouring terms, with the pair's position, so a stretch can be found from any of its pairs. The SEO plugins' meta is read only: nothing of theirs is written, and neither plugin is needed.

*Links* (`Index\Links`). Every `<a>` with an `href` is one of:
- **ignored**: an empty value, a value starting with `#`, or a scheme other than `http` and `https` (`mailto:`, `tel:` and the rest);
- **internal**: a URL whose host equals the home URL's host, ignoring letter case and a leading `www.` (a relative URL has the site's own host), and whose path begins with the home URL's path. So on a network in subdirectories, a link to another site of the network is external, as is a link outside WordPress on a site installed in a subdirectory;
- **external**: everything else.

An internal link is resolved like this: the fragment and the query string are removed; if the result is the home URL and a static front page is set, the target is that page; otherwise the target is what `url_to_postid()` returns. A target that is not a tracked post, or is the post itself, leaves the link unresolved. `out_internal` counts every internal link, `out_external` every external one. Each resolved pair (source, target) is one row of the links table with the number of such links in `n`. A target's `in_links` is the number of different tracked posts with a row pointing to it.

*In a menu* (`Index\Menus`). `in_menu` is 1 for a post that is the object of a menu item of type `post_type` in any classic menu, or of a `core/navigation-link` block with an `id` and `kind` `post-type` in a published `wp_navigation` post (the first 100 such posts are read). Links in the Page List block, widgets, templates and patterns are not counted, and the report says so (F4).

*Keeping it current.* Once `perflinking_built` is set, hooks mark rows and do nothing else: no content is read, no HTTP request is made, nothing is scheduled.
- `wp_after_insert_post`: for a tracked content type, a published post without a password gets its row added or updated with `queued` 1, `gone` 0 and its `left_out` refreshed (a new row has `state` `new`), so a post that qualifies again before the clean-up has run keeps its row and its link rows; a post that had a row and no longer qualifies gets `gone` 1 and `queued` 1. Revisions, autosaves and post types that are not viewable return before any query; a viewable type the owner unticked costs the one read of the settings. A post that comes back after its row was cleaned up starts as a new row: the links other posts have to it are counted again as each of those posts is next read, and Rebuild index does that at once. A hook that would add a row counts the rows first and adds nothing at the cap: such a post is missing until the next index run, whose inventory keeps the newest, and the status header's cap line says so.
- `deleted_post`: the row, if there is one, gets `gone` 1 and `queued` 1 (one update, no read).
- `wp_update_nav_menu`, and a save of a `wp_navigation` post: the flag `menus_dirty` is set in `perflinking_state`.

*The drain.* A recurring job, every 5 minutes, that exists from the moment the first inventory has finished. Each time it fires it does these steps, in this order:
1. Reads `perflinking_state` (one query).
2. If an index run or a search (F5) is going, writes the time into `drain_ran` in `perflinking_state` and ends: yielding counts as having run.
3. Fetches up to 50 rows with `queued` 1, newest `modified` first (one query). Within 20 seconds, each row marked gone gets the clean-up of step 4 above, and each other row is read by `Index\Indexer`.
4. If `menus_dirty` was set, recomputes `in_menu` and clears the flag.
5. If `chores_ran` in `perflinking_state` is more than 24 hours old: deletes stored suggestions older than 7 days, trims the suggestions and changes tables to their caps, trims the posts table when a filter has lowered its cap (the oldest `modified` go first; ties: the lower id first), and sets `chores_ran`.
6. Writes `perflinking_state` with `drain_ran` set to now (one query).

An *idle run* is one that finds no queued row, no `menus_dirty` and no chores due: it makes exactly 3 queries of ours (steps 1, 3 and 6; §10 says what counts). `drain_ran` starts as the time the first inventory finished.

Out of scope: text made by shortcodes or by blocks other than paragraphs and list items; custom fields; taxonomy archives; comments.

- [ ] Given the linking fixture (§12) and no index, when Build index finishes, then the posts table has exactly 7 rows (A to G; the draft H and the password-protected I have none), all `indexed`, and `perflinking_built` is `1`.
- [ ] Given the same run, then A has `in_links` 1 (from B, whose two links to A are one row with `n` 2), D has `in_links` 1 (from A), every other row has 0; B has `out_internal` 2, E has `out_internal` 0 and `out_external` 1; D has `in_menu` 1.
- [ ] Given the same run, then the phrases table holds for A the `keyword` phrase `pruning rose` and the `title` phrase `rose pruning guide`; for B one `title` phrase `choose best secateur garden`, stored 3 times (one per pair of neighbouring terms); for C the `seo` phrase `compost heap` and the `heading` phrase `turning heap weekly`, and no `title` phrase; and none for F, which is left out.
- [ ] Given a built index, when E is edited and saved, then the save request made no HTTP request, scheduled nothing, made at most 4 queries of ours, and E's row is `queued`; after one drain run E's row is `indexed` again with a newer `indexed` time.
- [ ] Given a built index, when A is moved to the trash and the drain runs once, then A's row, its phrases and its link rows in both directions (A to D, B to A) are gone, D's `in_links` is 0, and B's "Links out" list is empty.
- [ ] Given a built index, when A is moved to the trash, then restored and published again before the drain runs, then A's row has `gone` 0 and `queued` 1; after one drain run A's row is still there and `indexed`, its phrases are there, and A's `in_links` is still 1.
- [ ] Given a post whose content is 1,048,577 bytes, then its row is `skipped` and the job goes on.
- [ ] Given `perflinking_max_posts` filtered to 5 and the fixture, when the run finishes, then 5 rows exist (the 5 most recently modified of A to G; the fixture gives every post a different date) and the status header is amber: "5 of 7 posts are in the index", with the fix.
- [ ] Given no index run has ever been started, when a post is published, then no query of ours runs and no row exists.
- [ ] Given a running index run, when Cancel is pressed, then the job stops within one batch, rows already read stay `indexed`, and the rest are read by the drain.
- [ ] Given a built index with no queued row, `menus_dirty` unset and `chores_ran` less than 24 hours old, when the drain fires, then it makes exactly 3 queries of ours and `drain_ran` holds the new time; given an index run is going, it makes 2 (the read and the write) and reads no row.
- [ ] Empty state (no index): "No index yet. Build index reads your published posts on this server, a few at a time. Nothing leaves your site." with the button.

**F2 What the owner controls on a post.** Code: `Editor\Panel` (puts our panel in each editor), `Rest`, `assets/editor.js`. In the block editor the panel is a sidebar named "Internal Linking"; in the classic editor it is a meta box with the same name, drawn by the same script. Both appear only on tracked content types, for a user who may edit the post. Two controls, stored as post meta and saved at once through `POST /post-settings` when changed (not with the post, so they work on content types without custom-field support); the panel shows "Saved" or the error. `Editor\Panel` prints the post's current keywords, its "left out" value, the number of dismissed targets, whether the user has our capability, and whether the plugin may edit this post (the result of `perflinking_can_edit`, which decides copy-only mode, F3) inline with the script, from the post's meta that WordPress has already loaded for the editor, so the panel can show and change them before any index exists and without a request:
- **Keywords** (`_perflinking_keywords`, a list of strings): up to 10, each 80 characters at most and 1 to 6 words as typed. One that breaks a rule is not added and the field says which rule ("Use 1 to 6 words", "80 characters at most", "10 keywords at most"); the route refuses the same with 400. Help text: "Words people use for this post. Other posts that contain them are offered a link here. Very common words such as 'the' or 'about' are ignored." A keyword that leaves no usable term once filler words are dropped ("about us" on an English site) is stored but gives no phrase (F1).
- **Leave this post out of link suggestions** (`_perflinking_left_out`, `1` or absent).

A change, when the post has a row, writes `left_out` on the row and marks it `queued` in the same update (F1), so the report's "Left out" view and the drop rules see it at once and the phrases follow after the next drain run; the panel says "Changes apply within a few minutes."

The panel also shows the suggestions of F3 and, for a tracked post, "Links to this post: <in_links>. Links from this post: <out_internal>." Both come in the answer to the suggestions request, so opening an editor asks nothing until the panel is used.

- [ ] Given a keyword of 7 words is typed, then it is not added and "Use 1 to 6 words" is shown; given an 11th keyword, the field refuses it with "10 keywords at most".
- [ ] Given the keyword "garden tools" is added to G, when the drain has run, then the phrases table holds the `keyword` phrase `garden tool` for G.
- [ ] Given "Leave this post out" is ticked on A, then A's row has `left_out` 1 at once and A is no longer suggested for E (F3, drop rule 1); when the drain has run, A has no phrases.
- [ ] Given a contributor who cannot edit a published post of another author, then `POST /post-settings` for that post answers 403 and nothing is stored.

**F3 Suggestions while writing.** Code: `Suggest\Matcher`, `Suggest\Ranker`, `Rest`, `Editor\Panel`, `assets/editor.js`.

*In the block editor.* When the author opens the sidebar, and each time they press Refresh, the script sends `POST /suggestions` with the post's id and `blocks`: the id and the content (as a string of HTML) of every `core/paragraph` and `core/list-item` block in the editor, in document order, nested ones included (the first 1,000 blocks, with `more: true` when there were more). Nothing is sent while typing, and nothing at all while the sidebar is closed. The text is matched as it stands in the editor, saved or not; it is not stored.

*Copy-only mode: the classic editor, and any post the plugin must not edit.* In the classic editor the meta box, and in the block editor the sidebar of a post for which `perflinking_can_edit` is false (a post made with a page builder, F5), have a "Find link suggestions" button, which calls `GET /suggestions?post_id=<id>`: the same matching on the post's saved content. Each suggestion shows the anchor in its sentence, the target, "Copy link" (the target's URL goes to the clipboard) and "Dismiss"; the author selects the words and uses the editor's own link button. There is no Insert button in this mode.

*Matching* (`Suggest\Matcher`). The text is cut into segments and terms as in F1. The matcher collects the different terms and pairs of neighbouring terms, looks up the phrases whose key is among them (in groups of 1,000 keys), and checks each one against the F1 table's "occurs when" rule; for a long title it extends the stretch in both directions from the pair that was found. A match's anchor runs from the first matched word to the last, filler words between them included, and may be 120 characters at most.

*Choosing* (`Suggest\Ranker`). Two checks come before any matching and end the request with a state and no suggestions: the source post is left out ("left out"); the text already holds as many internal links as the link limit (default 10, F6): "at the limit". For the block editor the links are counted in the blocks that were sent; for saved content, in the whole content.

Then a candidate is dropped by the first line that applies:
1. the target is the post itself, has no row, has a row marked gone, or is left out;
2. the text already links to the target: a resolved link to it in the index's rows for this post, or, among the links in the text being matched, one equal to the target's permalink (compared without scheme, fragment, query string and trailing slash);
3. the pair is dismissed (the target's id is in the source's `_perflinking_dismissed`);
4. an ignored phrase (F6), normalised the same way, equals the phrase's terms or the terms that were matched (the two differ for a long title).

Per target, only the best match is kept (highest score; then the earliest in the text). The rest are ordered by score, highest first; then by the target's `in_links`, fewest first; then by the target's `modified`, newest first; then by id, lowest first. The first 10 are returned (filter `perflinking_max_suggestions`, 1 to 50).

Each suggestion carries: the target's id, title and URL; the source label of the F1 table; the score; the anchor; up to 60 characters of text before and after it; the target's `in_links`; and, in the block editor, the block's id and `html`: that block's content with the link already in place, made by the same code as F5's insert (the matched bytes wrapped in `<a href="<the target's permalink, escaped>">` and `</a>`). The answer also carries the state, the number of dismissed targets and, for a tracked post, its `in_links` and `out_internal`.

*Insert, in the block editor.* The script keeps, for each block, the content it sent. "Insert link" compares the block's content as the editor holds it now with what was sent: if they are equal it sets the block's content to the suggestion's `html`; if not, nothing changes and the panel shows the "text changed" state. So the link goes exactly where the server matched, and the script never searches or edits text itself. The post is not saved: the editor's Undo removes the link, and saving the post makes a revision as for any edit. After an insert the list refreshes with one request.

*Dismiss.* `POST /dismiss` adds the target to the source's `_perflinking_dismissed` (200 ids at most, oldest dropped). "Restore dismissed (<n>)" clears the list (`DELETE /dismiss`). Both answer with the new number.

| State of the panel | Shown |
| --- | --- |
| No index yet | "The link index hasn't been built yet." With our capability: the Build index button. Without: "Ask an administrator to build it under Tools → Internal Linking." |
| The first index run has started and its inventory is not finished | "The index is being built. Suggestions appear in a few minutes." No list and no button (`/suggestions` answers 409 `perflinking_no_index` with `building` true) |
| An index run is going | the list, under "The index is being built (<read> of <total>). Suggestions may be incomplete." |
| Loading | "Looking for links…" |
| The request failed | "Suggestions could not be loaded: <error>." with Retry |
| Nothing found | "No suggestions for this post. Add keywords to the posts you want linked, and they are offered wherever those words appear." |
| At the limit | "This post already has <n> internal links. The limit is <limit>." |
| Left out | "This post is left out of link suggestions." |
| Only part was read | the list, under "Only the first part of this post was read." (more than 1,000 blocks or 5,000 terms) |
| Text changed | "That text has changed. Refresh to see current suggestions." |

Out of scope: suggestions for blocks other than paragraphs and list items; one-press insert outside the block editor; choosing a different anchor than the matched words.

- [ ] Given the indexed fixture, when the sidebar is opened on E, then exactly one `POST /suggestions` is made and exactly 4 suggestions are listed, in this order: A (Keyword, 100, anchor "pruning of roses"), C (SEO keyword, 90, "compost heap"), D (Title, 80, "shipping policy"), B (Title, 60, "choose the best secateurs").
- [ ] Given the same, then nothing is suggested from E's heading "Rose pruning guide for beginners" or from the words "compost heap" in its code block, and F (left out) and H (a draft) are not targets.
- [ ] Given the author types in E for 30 seconds with the sidebar open, then no request is made until Refresh is pressed; with the sidebar closed, opening the editor makes no request of ours at all.
- [ ] Given "Insert link" is pressed on A's suggestion, then the first paragraph's content is `Good <a href="<A's permalink>">pruning of roses</a> starts with sharp tools.`, the post is not saved, the list refreshes and no longer has A; pressing the editor's Undo removes the link. Given the first paragraph was edited after the list was loaded, then Insert changes nothing and the "text changed" line is shown.
- [ ] Given that link is inserted and E saved, when the drain has run, then A's `in_links` is 2 and E's `out_internal` is 1.
- [ ] Given D's suggestion is dismissed on E, then a refresh lists 3 suggestions; after "Restore dismissed (1)" it lists 4.
- [ ] Given "shipping policy" is an ignored phrase, then D is not suggested on any post.
- [ ] Given the link limit is 1 and E's text holds one internal link, then no suggestion is returned and the panel shows the "at the limit" line with n 1 and limit 1.
- [ ] Given a new draft with the paragraph "We sell tools for pruning. Roses are extra.", then A is not suggested (the two terms are in different segments); with "We sell tools for pruning roses." A is suggested with the anchor "pruning roses".
- [ ] Given a paragraph whose content is `pruning <em>roses</em>`, then A is not suggested (the two words are in different text nodes); given `pruning <em>roses</em> and pruning roses`, A is suggested once, and Insert gives `pruning <em>roses</em> and <a href="<A's permalink>">pruning roses</a>`.
- [ ] Given a title of 6 terms and a text that holds 2 of them one after another, then nothing is suggested; with 3, it is suggested with score 40. Given "choose the best secateurs" is an ignored phrase, then B is not suggested on E.
- [ ] Given E in the classic editor, when "Find link suggestions" is pressed, then the same 4 suggestions are listed from the saved content, each with "Copy link" and no Insert button; the same in the block editor's sidebar when `perflinking_can_edit` returns false for E.
- [ ] Given a subscriber or a logged-out request, or an author asking about another author's post, then `/suggestions` and `/dismiss` answer 401 or 403.
- [ ] Given each line of the states table, then that text is shown.

**F4 The Links report and orphans.** Code: the Links tab of `Admin\Screen`. One row per tracked post, 50 a page: Title (linking to the editor), Type, Links in (`in_links`), Links out (`out_internal`), External (`out_external`), Words, and a note (In a menu; Left out; the `state` label when it isn't `indexed`). Views with counts: All, Orphans, No links out (`out_internal` 0), Left out, Not read (`new`, `skipped`, `failed`). A filter by content type; a search that matches part of the title. Default order: `in_links`, fewest first, then `modified`, newest first; sortable by Links in, Links out and Words. "Links in" opens the same tab listing the posts that link to that post; "Links out" the posts it links to. Row actions: "Find posts that could link here" (F5), Edit, View. Under the table: "Counted: links in the content of posts. Not counted: links in menus (shown as 'In a menu'), widgets, templates, patterns, the Page List block and custom fields."

- [ ] Given the indexed fixture, then the Orphans view lists exactly B, C, E and G (4); A and D have a link in, D is also in a menu, F is left out.
- [ ] Given the fixture, then "No links out" lists C, D, E, F and G (5), and clicking A's "Links in" lists exactly B.
- [ ] Given a static front page with no link to it, then it is not listed under Orphans.
- [ ] Given 20,000 rows, then the tab renders within §10 and paginates at 50.
- [ ] Empty state of a view: "No posts here." Before any index: the F1 empty state.

**F5 Linking to a post from the posts that mention it.** Code: `Suggest\InboundScan` (`Jobs\ScanJob`), `Content\Inserter`, `Content\Changes`, the History tab of `Admin\Screen`.

*Search.* "Find posts that could link here" on a row calls `POST /scan` with the target's id and opens that target's page on our screen, with progress (posts read of total) and Cancel. `ScanJob` goes through the tracked posts in batches of 200 posts or 20 seconds, leaving out: the target itself; left-out posts; posts whose `state` isn't `indexed`; posts that already link to the target (links table); posts whose `out_internal` is at the link limit; pairs that are dismissed. For each it reads the stored content, and matches it against the target's phrases only, with the rules of F1 and F3. The best match per source is stored in the suggestions table; the 50 best per target are kept (by score, then the source's `modified`, newest first). A new search for a target replaces its stored results. Results are kept 7 days. One search or index run at a time: a second answers 409.

*Results.* Each line shows the source's title, the anchor in its sentence (60 characters each side), the phrase source and score, and its actions: "Insert link" and "Dismiss"; or, for a source the plugin must not edit (below), "Copy link" and "Edit post" with the note "Made with a page builder: add the link there." The target's page is not reloaded after an action on a line: `assets/admin.js` rewrites that one line from the route's answer ("Link added. Undo", then "Link removed." after Undo; a dismissed line disappears).

| State | Shown |
| --- | --- |
| The target's row is left out, or the target has no phrases (a one-word title and no keywords). `POST /scan` checks this first, starts nothing and answers 409 `perflinking_nothing_to_match` | "This post has nothing to match yet. Add keywords to it in the editor, then search again." (for a left-out target: "This post is left out of link suggestions.") |
| Searching | "Reading posts: <read> of <total>" with Cancel |
| Nothing found | "No post mentions this one's title, headings or keywords. Add keywords to it in the editor, then search again." |
| Cancelled | the results so far, under "Search stopped at <read> of <total>." |
| The search stopped on an error | the results so far, under "The search stopped: <error>. Search again."; one entry in the event log |
| No search is running and nothing is stored for this target (never searched, or the results are over 7 days old) | "No results stored for this post." with a Search button |

*Insert link* (`Content\Inserter`), `POST /links` with `source_id`, `target_id` and `anchor`. In this order, stopping at the first that applies:

| # | Check | Answer |
| --- | --- | --- |
| 1 | the user lacks our capability, or `edit_post` for the source | 403 |
| 2 | the source or the target is not a tracked post, or either is left out | 404 `perflinking_not_found` |
| 3 | the plugin must not edit the source (a page builder made it; filter `perflinking_can_edit`) | 409 `perflinking_cannot_edit`: "This post is made with a page builder. Add the link there." |
| 4 | another user holds the post's edit lock | 409 `perflinking_locked`: "<name> is editing this post. Try again when they have finished." |
| 5 | the content, read now, already links to the target | 409 `perflinking_already_linked`: "This post already links there." |
| 6 | the content, read now, is at the link limit | 409 `perflinking_limit`: "This post already has <n> internal links. The limit is <limit>." |
| 7 | matching the content, read now, against the target's phrases gives no match whose anchor equals the request's, byte for byte (when several do, the earliest in the content is the one that is linked) | 409 `perflinking_text_changed`: "The text has changed since this search. Search again." |
| 8 | the user lacks `unfiltered_html` and WordPress's content filter for such users (`wp_filter_post_kses`) would change the new content | 409 `perflinking_would_strip`: "Saving this post from your account would remove markup that only an administrator may use. Ask an administrator to add this link." |
| 9 | saving failed, or the content read back after saving is not the content that was meant | 500 `perflinking_save_failed` with WordPress's message; when the content read back differs, the earlier content is saved again first; nothing is recorded |

When no line applies: `wp_save_post_revision()` is called so the content as it was is a revision; the anchor's bytes at the match are wrapped in `<a href="<the target's permalink, escaped>">` and `</a>`; the post is saved with `wp_update_post()` (only the content changes; the modified date moves, as with any edit); WordPress stores the new content as the next revision. Then: a row is added to the changes table; the source is read again by `Index\Indexer` in the same request, so the counts are right at once; the stored suggestion is deleted; one entry goes to the event log (the two ids, no titles). The answer is 201 with the change's id and `revision` (false when WordPress made none), and the line reads "Link added. Undo". Where revisions are off for that content type, the insert still happens and the line adds "Revisions are off for this content type: Undo here is the way back."

*Undo*, `POST /changes/<id>/undo`. Checks: 403 as above; 404 `perflinking_not_found` when the change or its post doesn't exist; 409 `perflinking_already_undone`; 409 `perflinking_cannot_edit`; 409 `perflinking_locked`; then the first `<a>` in the content, read now, whose `href` equals the stored URL and whose content is exactly the stored anchor as text is looked for. Not found: 409 `perflinking_link_not_found`: "This link is no longer in the post as it was added. The post's revisions hold the earlier versions." with a link to them. Found: its two tags are removed and the text stays; the post is saved the same way as an insert (checks 8 and 9, a revision before and after); the change is marked undone; the source is read again; one event-log entry.

*History tab.* The changes, newest first, 50 a page: date, the source's title, the anchor, the target's title, and "Added" with an Undo button or "Undone <date>". The table keeps 2,000 changes, oldest dropped. Empty state: "No links added from here yet." Code: `Admin\HistoryTable`, part of `Admin\Screen`. The tab lists changes before any index exists (the changes table is not part of the index). Undo rewrites the cell to "Undone <date>" with no reload; an error shows its message in the cell, with a "Revisions" link on `perflinking_link_not_found`. The button shows only for a user who can edit the source; a deleted post reads "(deleted)".

Out of scope: inserting several links in one action; inserting from WP-CLI; choosing another anchor; editing posts made with a page builder.

- [ ] Given the indexed fixture, when the search for C finishes, then exactly 5 posts were read (A, B, D, E, G) and exactly one result is listed: E, anchor "compost heap", SEO keyword, 90.
- [ ] Given that result, when "Insert link" is pressed, then exactly one `POST /links` is made and answers 201; E's stored content differs from before only by `<a href="<C's permalink>">` before "compost heap" in the third paragraph and `</a>` after it; the words "compost heap" in E's code block are untouched; the block editor opens E with no invalid block; C's `in_links` is 1; the History tab has one line.
- [ ] Given the same insert on a content type with revisions, then E has a revision holding the content before and one holding the content after.
- [ ] Given that change, when Undo is pressed, then E's content is byte for byte what it was before the insert, the change reads "Undone", and C's `in_links` is 0.
- [ ] Given E's link to C was removed by hand after the insert, when Undo is pressed, then the answer is 409 `perflinking_link_not_found` and E is not changed.
- [ ] Given the words "compost heap" in E were edited to "compost bin" after the search, when "Insert link" is pressed, then the answer is 409 `perflinking_text_changed` and E is not changed.
- [ ] Given another user holds E's edit lock, then the insert answers 409 `perflinking_locked` and E is not changed.
- [ ] Given `perflinking_can_edit` returns false for E, then E's line in the results for C shows "Copy link" and "Edit post" with the page-builder note and no Insert button, and `POST /links` for E answers 409 `perflinking_cannot_edit` with E unchanged.
- [ ] Given a source containing an `<iframe>`: when a user without `unfiltered_html` presses "Insert link", then the answer is 409 `perflinking_would_strip` and the post is not changed; when a user with `unfiltered_html` does, then the link is added and the `<iframe>` is still there, byte for byte.
- [ ] Given the search for G ("Tool Care", no keywords), then the "Nothing found" line is shown; given the search for a post with a one-word title and no keywords, the "nothing to match" line.
- [ ] Given "Leave this post out" was ticked on C a moment ago and the drain has not run, then `POST /scan` for C answers 409 `perflinking_nothing_to_match`, no post is read, and the page shows the left-out line.
- [ ] Given E's result for C is dismissed, then the line disappears without a page reload, the stored result is deleted, and opening the page again shows "No results stored for this post." with the Search button.
- [ ] Given a search is running, then a second `POST /scan` and a `POST /index` answer 409 `perflinking_busy`.
- [ ] Given a user with our capability who cannot edit the source, or a subscriber, then `POST /links` answers 403 and nothing changes.

**F6 Screen, settings, WP-CLI, status.** Code: `Admin\Screen` (CORE C3), `Rest`, `Status`, `Cli`. Tools → Internal Linking, one screen, rendered by the server:
- **Status header** (`Status`), above the tabs: the first matching line, top to bottom.

| Colour | Condition | Text | Cleared when |
| --- | --- | --- | --- |
| red | a table could not be created | "The plugin's tables could not be created: <database error>" | creation succeeds (tried again on each visit to the screen) |
| amber | rows are `queued`, no index run or search is going, and `drain_ran` is more than 1 hour old | "Background tasks are not running, so <n> changed posts are waiting. Check Site Health → Status, or press Rebuild index." | the drain fires (a firing that yields to an index run or a search counts) |
| amber | rows with `state` `failed` exist | "<n> posts could not be read", linking to the Not read view | none remain |
| amber | the last index run stopped on an error (recorded in `perflinking_state` and in the event log) | "The last index run stopped: <error>. Press Rebuild index." | an index run finishes |
| amber | a table is at its cap | posts: "<tracked> of <total> posts are in the index"; phrases or links: "The <phrases or links> table is full (<cap> rows), so newer posts may be missing from suggestions or counts". Each with the fix (the filter that raises it) | the table is under its cap |
| amber | the content types were changed since the last index run | "Content types changed. Rebuild the index to apply." | an index run finishes |
| green | the first inventory has finished | "Index built <date>: <n> posts, <m> orphans." and, when rows are waiting, "<k> waiting to be read." | — |
| grey | otherwise | the F1 empty state | — |

- **Buttons:** Build index (Rebuild index once one exists), with progress and Cancel.
- **Links tab:** F4. **History tab:** F5.
- **Settings tab** (the only settings; design-guidance 13): content types (a box per viewable post type (`is_post_type_viewable()`), attachments excluded, all ticked by default; the unticked ones are what is stored, so a type registered later is tracked; saving with every box unticked answers 400 naming the field); the link limit per post (default 10, 1 to 100): "Stop suggesting links for a post that already has this many internal links"; ignored phrases (one per line, 200 lines of 80 characters at most): "Never suggest a link on these words." Saving checks each field and names the one that is wrong.
- **Foot of the screen, every tab:** "Keep data when the plugin is deleted" (off), and Copy diagnostics (CORE C8), also in Site Health → Info: the counts of tracked posts, total posts, orphans, and rows that are waiting, `failed` and `skipped`; each table's rows against its cap; the settings (content types, link limit, the number of ignored phrases, not the phrases); the locale and whether the English word list applies; the number of `seo` phrases; the times of the last index run and the last drain run; which job runner is in use. No title, URL, phrase or anchor is in it, and none is in the log lines it includes.

WP-CLI (a person at the shell has our capability):
- `wp performant-linking index` runs an index run to the end in the CLI process, with a progress bar.
- `wp performant-linking list [--view=<all|orphans|no-links-out|left-out|not-read>] [--post_type=<type>] [--format=<table|json|csv>]`; columns `id`, `type`, `title`, `in_links`, `out_internal`, `out_external`, `words`, `in_menu`, `left_out`, `state`.
- `wp performant-linking suggest <post-id> [--format=<table|json|csv>]`: the suggestions for the post's saved content; columns `target_id`, `target_title`, `source`, `score`, `anchor`.
- `wp performant-linking inbound <post-id> [--format=<table|json|csv>]`: runs the F5 search to the end and prints its results; columns `source_id`, `source_title`, `source`, `score`, `anchor`.
- `wp performant-linking cleanup --network`: removes the plugin's data from every site of a network, 100 sites at a time (§14).
- Exit codes: 0 when the command finished, with or without rows to print; 1 when a run stopped on an error, when a post this run read ended `failed`, when `index` or `inbound` is started while an index run or a search is going ("An index run or a search is going. Try again when it has finished."; nothing is started), or when `list`, `suggest` or `inbound` is used before any index exists ("Build the index first: wp performant-linking index"); 2 for a value we check and refuse (a post id that is not a tracked post, an unknown `--view` or `--format`). WP-CLI's own argument errors exit 1 before our code runs.

- [ ] Given a subscriber or a logged-out request, then the screen and every REST route answer 403 or 401.
- [ ] Given each line of the status-header table, then the header shows that colour and text, and the higher line wins when two apply.
- [ ] Given the content types setting is changed to pages only and the index rebuilt, then only D has a row.
- [ ] Given a link limit of 0 or 101, an ignored phrase of 81 characters, or every content type unticked, then saving answers 400 naming the field and nothing is stored.
- [ ] Given `wp performant-linking list --view=orphans --format=csv` on the indexed fixture, then the output is valid CSV with the ten columns and exactly the rows B, C, E and G, and the exit code is 0.
- [ ] Given the indexed fixture and `wp performant-linking suggest 999999`, then the exit code is 2; given `wp performant-linking list` before any index exists, the exit code is 1 with the message above.

**v0.2 build order.** Each v0.2 feature stands alone and none waits for a v0.1 milestone beyond F1 (the index) and F3 (suggestions) existing. F7 first (the word lists and the status line), then F8 (it changes `Text\Normalizer` again, so it goes second). v0.2 is done when every box of F7 and F8 is ticked and v0.1's boxes still are.

**F7 (v0.2) More word lists.** Code: `Text\StopWords` (new; reads the list for a locale and applies the filter), `Text\Normalizer` (asks it), `Status` (the status line), `Lifecycle` (the migration).

*What changes.* F1 drops filler words on English sites only. From v0.2 it also does on sites whose locale's language (the part before `_` or `-`) is `de`, `es` or `nl`, using the list in `src/data/stopwords-de.php`, `stopwords-es.php` or `stopwords-nl.php`. Nothing else of F1's term steps changes on those sites: no plural ending is removed (that rule stays English-only), accents are removed and the 40-character cut applies as before. Every list is stored as written, with accents; when a list is loaded each word goes through the same first steps as any text (lower-case, accents removed, apostrophes removed), so a word matches however WordPress writes its accents for that locale. The lists are exactly:
- German (`de`): aber, als, am, an, auch, auf, aus, bei, bin, bis, bist, da, das, dass, dein, dem, den, der, des, die, dies, dieser, doch, du, durch, ein, eine, einem, einen, einer, eines, er, es, euch, für, gegen, hat, hatte, ich, ihr, im, in, ist, ja, kann, mein, mit, nach, nicht, noch, nur, oder, ohne, sein, sich, sie, sind, so, über, um, und, uns, unser, von, vor, war, was, wenn, wie, wir, wird, zu, zum, zur.
- Spanish (`es`): a, al, algo, ante, como, con, de, del, desde, el, ella, en, entre, era, es, esta, este, esto, la, las, le, les, lo, los, más, me, mi, muy, no, nos, o, para, pero, por, que, se, si, sin, sobre, su, sus, te, tu, un, una, uno, y, ya.
- Dutch (`nl`): aan, als, bij, dan, dat, de, die, dit, een, en, er, had, heb, heeft, het, hij, hun, ik, in, is, je, kan, maar, me, met, mij, naar, niet, nog, nu, of, om, ons, op, over, te, tot, uit, van, voor, was, wat, we, wel, wij, ze, zij, zijn, zo.

The filter `perflinking_stop_words( array $words, string $locale )` still decides last, for every locale: it now receives the built-in list for that locale (an empty list where there is none) and returns the list to use. A filter that returns something other than a list is ignored. A list file that cannot be read gives an empty list and one event-log entry (the language code only); the index run goes on.

*Why an index has to be rebuilt.* The phrases of a site on one of these locales were made without the list. At the end of each index run, `perflinking_state` records `terms_rule`: the list in use (`en`, `de`, `es`, `nl` or `none`), plus `+cjk` when the locale's language is `zh` or `ja` (F8). On upgrade, `Lifecycle` writes the v0.1 value for the site's locale (`en` or `none`) when an index exists and `terms_rule` is absent; it changes no other data. The status header (F6) gets one more amber line, below "Content types changed" and above the green one: while the index is built and the current rule differs from the stored one, "Word handling for this site's language has changed. Rebuild the index to apply." It is cleared when an index run finishes. A site whose rule did not change (English, or a locale with no list) sees nothing. Until the owner presses Rebuild index, posts are re-read as they are saved, with the new rule, and the rest keep their old phrases; nothing is changed in any post.

*Where it shows.* Copy diagnostics and Site Health info (F6) name the list in use (`en`, `de`, `es`, `nl` or `none`) in place of the yes or no for the English list.

| State | Shown |
| --- | --- |
| A locale with no built-in list (for example `fr_FR`) | nothing: no word is dropped, as in v0.1; the filter may supply a list |
| The index has not been built | nothing: the list applies when the first run reads the posts |
| The rule changed and the index is built | the amber line above, with the Rebuild index button already on the screen |
| The list file is missing or unreadable | no word is dropped; the status header's red-or-amber lines do not change; the event log has the entry |
| A user without our capability | no new control exists for them; the amber line is on our screen only, which F6 already refuses them |

- [ ] Given the locale `de_DE`, the language fixture (§12) and Build index, then the phrases table holds for the post "Die Pflege der Rosen im Garten" one `title` phrase `pflege rosen garten`, stored once, and on a new draft with the paragraph "Wir zeigen die Pflege der Rosen im Garten." exactly one suggestion is listed: that post, Title, 80, anchor "Pflege der Rosen im Garten".
- [ ] Given `es_ES` and the post "Guía de poda de las rosas", then its `title` phrase is `guia poda rosas`, and the draft "Aprende la guía de poda de las rosas." is offered it with the anchor "guía de poda de las rosas", score 80.
- [ ] Given `nl_NL` and the post "De zorg voor rozen in de tuin", then its `title` phrase is `zorg rozen tuin`, and the draft "Lees over de zorg voor rozen in de tuin." is offered it with the anchor "zorg voor rozen in de tuin", score 80.
- [ ] Given `fr_FR`, then no word is dropped and no plural ending is removed: the German fixture title has 6 terms, as in v0.1; given the filter returns `['die', 'der', 'im']` on `fr_FR`, then those three are dropped.
- [ ] Given `de_DE` and the plural "Rosen", then the term is `rosen`, unchanged.
- [ ] Given a built v0.1 index on a `de_DE` site, when the plugin is upgraded, then the amber line is shown and no row, phrase, link or post is changed; after Rebuild index finishes the line is gone and `terms_rule` is `de`. Given the same on `en_US`, no line is shown.
- [ ] Given Copy diagnostics on `de_DE`, then it says `de`, and holds no word of any list.
- [ ] Given a front-end page load or an editor open with the plugin active, then the lists are not loaded and no query is added (§10).

**F8 (v0.2) Chinese and Japanese text.** Code: `Text\Normalizer` (terms and segments), `Index\Phrases` (the minimum lengths), `Editor\Panel` and `assets/editor.js` (the keyword rule's message).

*Terms.* After F1's steps, a word is cut into one term per character where its characters are Han, Hiragana or Katakana (the Unicode scripts `Han`, `Hiragana`, `Katakana`; the prolonged sound mark `ー` goes with the Katakana before it). A word that mixes these with other letters (`SEO対策`) is cut at the change of script. Every other script is untouched. This applies on every locale and keeps F1's order (lower-case, accents, apostrophes, split) and the 40-character cut, which now counts terms of the original word, so a run of more than 40 such characters is cut at 40. The word count stored for a post (`words`) counts each such character as one word.

*Segments.* F1's list of segment breaks gets the full-width marks `。 、 ， ； ： ！ ？ （ ） 「 」 『 』` on every locale. They occur in text of these scripts only in practice, so no other language's results change.

*Phrases.* F1's table is unchanged except for phrases whose every term is one character of these scripts:
- `keyword` and `seo`: 2 to 10 terms in place of 1 to 6. A keyword of one character is not stored (the one-term rule of F1 already says so); the field (F2) counts such a keyword in characters, accepts up to 10 and refuses with "Use 2 to 10 characters" (route: 400, the same text). Latin keywords keep "Use 1 to 6 words".
- `title` and `heading`: 3 to 10 terms in place of 2 to 10 (`heading`: 3 to 6), since two characters would match inside too many words. A title of 2 characters gives no phrase.
- The rule for a long title (4 or more terms) is unchanged: a stretch of at least max(3, ⌈n ÷ 2⌉) of its characters.

*Matching.* Unchanged: terms in order, one after another, inside one segment, F3's drop rules, the ranking and the anchor (the matched characters; the 120-character limit counts characters). There is no word boundary in these scripts, so a match may lie inside a longer word; the list shows the anchor in its sentence for the author to judge, and Insert still wraps exactly those characters.

*Rebuilding.* `terms_rule` (F7) carries `+cjk` on `zh` and `ja` sites, so those sites are asked to rebuild after the upgrade. On other locales, posts with these scripts are re-read as they are saved, and Rebuild index applies the rule to all.

| State | Shown |
| --- | --- |
| A keyword of 11 characters or a single character, in these scripts | the field's message, "Use 2 to 10 characters"; not added |
| A title of 2 characters | no `title` phrase; the F5 "nothing to match" line when it has no keyword either |
| A post with more than 5,000 terms (one per character now) | F3's "Only the first part of this post was read." |
| A page with no text of these scripts | nothing differs from v0.1 |

- [ ] Given the language fixture and the post titled "玫瑰修剪指南", then it has one `title` phrase of 6 terms, stored once per neighbouring pair (5 times), and on a draft with the paragraph "我们提供玫瑰修剪指南。" it is suggested once: Title, 80, anchor "玫瑰修剪指南".
- [ ] Given a draft with "玫瑰。修剪指南" (a full-width full stop inside the phrase), then the post is not suggested.
- [ ] Given the post "指南" (2 characters), then it has no `title` phrase; given the keyword "玫瑰" on a post, then a `keyword` phrase of 2 terms exists and a draft containing "玫瑰" is offered it, score 100.
- [ ] Given a keyword of one character or of 11, then "Use 2 to 10 characters" is shown and nothing is stored; the route answers 400.
- [ ] Given `SEO対策` in a title, then its terms are `seo`, `対`, `策`.
- [ ] Given a Latin-only site and the v0.1 fixture, then every v0.1 criterion gives the same result.
- [ ] Given Insert on the suggestion above, then the content differs from before only by the two tags around "玫瑰修剪指南", and the block editor reports no invalid block.

## 9. Design

- **Components** (20, one job each; CORE excluded): `Index\Posts` (the posts rows, the cap, and the hooks that mark them), `Index\Indexer` (reads one post and writes its results), `Index\Phrases` (a post's phrases and their keys), `Index\Links` (a post's links: classify, resolve, count), `Index\Menus` (which posts are in a menu), `Text\Extractor` (content to eligible text, links and headings, with byte positions; its helper `Text\TagProcessor`, a subclass of WordPress's tag processor, is part of this component, not a separate one), `Text\Normalizer` (text to segments and terms), `Suggest\Matcher` (phrases against terms), `Suggest\Ranker` (the drop rules, the order, the limits), `Suggest\InboundScan` (the search for one target and its stored results), `Content\Inserter` (wraps a match in a link; inserts and undoes one link in stored content), `Content\Changes` (the changes table), `Editor\Panel` (loads the script on the editors of tracked content types and adds the classic meta box's frame), `assets/editor.js` (the panel in both editors: keywords, "leave out", insert in the block editor) and `assets/editor-suggestions.js` (the suggestions list, copy and dismiss; loaded before editor.js), `Jobs` (the job definitions on CORE C5: `IndexJob`, `ScanJob`, and the drain), `Admin\Screen` (the three tabs, with `Admin\LinksTable`, a `WP_List_Table` subclass that is part of this component, for the Links tab, and `Admin\LinksQuery`, its query (counts, filter, search, sort, one page), a helper of the same component that WP-CLI `list` shares; the target's page, `Admin\TargetPage`, a helper of the same component, and their script `assets/admin.js`, loaded on our screen only: it sends the buttons' REST requests with the nonce, polls `GET /status` for progress, and copies a link), `Rest` (the routes; handlers in `src/Rest/`: `Suggestions.php`, `Dismiss.php`, `Settings.php`, `Jobs.php`), `Status` (the status header, Site Health info, the diagnostics block's content; diagnostics in `src/Status/Diagnostics.php`), `Cli` (`cleanup` in `src/Cli/Cleanup.php`), `Lifecycle` (activation, migrations, per-site tables, uninstall; uninstall in `src/Lifecycle/Uninstall.php`).
- **CORE:** C1, C2 (`Settings`, reads `perflinking_settings`: `excluded_types`, `link_limit`, `ignored`; once per request), C3, C4, C5 (`Jobs\Runner`: batched, resumable jobs on Action Scheduler or WP-Cron, `perflinking_job_<name>` options and hooks; its helpers `Jobs\Store`, the job's record, and `Jobs\Scheduler`, the scheduling backend, are part of this component, not separate ones; a callback may return `'yield' => true` to end its batch early, and `run_to_end()` reports `locked` instead of waiting on a lock another process holds), C6, C8, C12. Also a small helper, `State` (reads and writes the `perflinking_state` option), in the manner of C2, and `EventLog` (the capped, dated `perflinking_log` option, C6: post ids only, saved once at shutdown). C7 (safe HTTP) is not used: the plugin makes no HTTP request. How CORE reaches this repo is settled when the repo is created.
- **No third-party library.** PHP uses WordPress's own HTML API. `assets/editor.js` uses the packages WordPress ships (`wp.editor`, `wp.data`, `wp.apiFetch`, `wp.components`, `wp.i18n`) and bundles nothing else; `assets/admin.js` uses `wp.apiFetch` and `wp.i18n` only. The sidebar is a `PluginSidebar` from `wp.editor`; it is registered only when the post being edited is of a tracked content type, so it does not appear in the site editor.
- **Matching is the same code everywhere.** The editor's request, the classic meta box, the F5 search, the insert's re-check and WP-CLI all call `Text\Extractor`, `Text\Normalizer` and `Suggest\Matcher`; only where the text comes from differs.
- **Tables.** Dates are UTC.

`{prefix}perflinking_posts`, cap 20,000 rows (`perflinking_max_posts`); at the cap the newest by `modified` are kept:

| Column | Type | Values |
| --- | --- | --- |
| `post_id` | BIGINT UNSIGNED, primary key | |
| `post_type` | VARCHAR(20) | |
| `modified` | DATETIME | the post's `post_modified_gmt` |
| `state` | VARCHAR(8) | `new`, `indexed`, `skipped`, `failed` |
| `detail` | VARCHAR(255), null | the error for `failed`, cut to 255 characters |
| `queued` | TINYINT(1) | 1 when the row waits for the drain or an index run: to be read, or, with `gone`, to be deleted |
| `gone` | TINYINT(1) | 1 when the row waits to be deleted |
| `left_out` | TINYINT(1) | a copy of the post's `_perflinking_left_out`, written by `POST /post-settings`, the save hook and the inventory |
| `in_menu` | TINYINT(1) | F1 |
| `words` | INT UNSIGNED | words in the eligible text, before filler words are dropped |
| `out_internal`, `out_external` | SMALLINT UNSIGNED | F1 |
| `in_links` | INT UNSIGNED | F1 |
| `indexed` | DATETIME, null | when it was last read |

Indexes: (`queued`, `modified`), (`gone`), (`state`), (`post_type`), (`in_links`, `modified`), (`out_internal`), (`words`), (`left_out`).

`{prefix}perflinking_phrases`, cap 200,000 rows (`perflinking_max_phrases`); at the cap a post's new phrases are not stored:

| Column | Type | Values |
| --- | --- | --- |
| `id` | BIGINT UNSIGNED, primary key | |
| `post_id` | BIGINT UNSIGNED | the target |
| `source` | VARCHAR(8) | `keyword`, `seo`, `title`, `heading` |
| `phrase` | VARCHAR(255) | the terms joined by single spaces; a longer phrase is not stored |
| `terms` | TINYINT UNSIGNED | 1 to 10 |
| `pos` | TINYINT UNSIGNED | the position in the phrase of the key's first term (0 unless a long title) |
| `key_hash` | CHAR(32) | MD5 of the two terms at `pos` joined by a space, or of the one term |

Indexes: (`key_hash`), (`post_id`).

`{prefix}perflinking_links`, cap 500,000 rows (`perflinking_max_link_rows`); at the cap new pairs are not stored: `source_id` and `target_id` BIGINT UNSIGNED, together the primary key; `n` SMALLINT UNSIGNED. Index: (`target_id`).

`{prefix}perflinking_suggestions` (the stored results of F5 searches), cap 5,000 rows, 50 per target, 7 days; at the cap the oldest target's results are dropped: `id` BIGINT UNSIGNED primary key; `target_id`, `source_id` BIGINT UNSIGNED, unique together; `source` VARCHAR(8) (the phrase source); `score` TINYINT UNSIGNED; `anchor` VARCHAR(255); `before`, `after` VARCHAR(255); `created` DATETIME. Indexes: (`target_id`, `score`), (`created`).

`{prefix}perflinking_changes`, cap 2,000 rows, oldest dropped: `id` BIGINT UNSIGNED primary key; `source_id`, `target_id` BIGINT UNSIGNED; `anchor` VARCHAR(255); `url` TEXT (the `href` as inserted); `created` DATETIME; `undone` DATETIME, null. Indexes: (`created`), (`source_id`). No user is stored.

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Built flag | option `perflinking_built` (autoload on): `1` once the first inventory has finished | absent | yes |
| Schema version | option `perflinking_db_version` (autoload on; CORE C12) | set on activation | yes |
| Settings: `excluded_types` (the content types the owner unticked; empty means every viewable post type), `link_limit`, `ignored` (a list) | option `perflinking_settings` (autoload off; one array) | all types, 10, none | yes |
| Run state: the last finished index run's time, the last run's result and, when it stopped, its error, the total of posts that qualify, `menus_dirty`, whether content types changed since the last run, `table_error` (the database error when the tables could not be created; cleared by the next successful install), `drain_ran` (when the drain last fired), `chores_ran` (when its daily chores last ran) | option `perflinking_state` (autoload off; one JSON object) | empty | yes |
| Keep data on uninstall | option `perflinking_keep_data` (autoload off) | off | yes |
| Network cleaned (multisite only) | network option `perflinking_cleaned` | not set | yes |
| A post's keywords, "left out", and dismissed targets | post meta `_perflinking_keywords`, `_perflinking_left_out`, `_perflinking_dismissed` | none | yes unless "Keep data" |
| The index, the stored search results, the changes | the five tables above | empty | yes unless "Keep data" |
| Job progress and the drain's schedule | CORE C5 | none | yes |
| Event log (index runs, posts that failed, searches, inserts and undos by post id, job errors) | CORE C6, 30 days, cap 1,000 | empty | yes unless "Keep data" |
| Links the plugin inserted | the posts' own content | — | no: they are the site's content (§14) |

No transient is used.

- **REST**, under `performant-linking/v1`. Every route needs the REST nonce. "Admin" is our capability; "editor of the post" is `edit_post` for the post named in the request. Errors use CORE C4's shape. The tabs are rendered by the server (CORE C3's list table, with query arguments for page, view, filter, search and order) and reloaded after an action; routes are for actions and progress.

| Method and path | Who | Does | Refuses with |
| --- | --- | --- | --- |
| `POST /index` | admin | starts an index run; 202 | 409 `perflinking_busy` |
| `POST /jobs/cancel` | admin | stops the running index run or search | 200 even when none runs |
| `GET /status` | admin | the running job's progress and the status header | — |
| `POST /suggestions` (`post_id`, `blocks`, `more`) | editor of the post | F3, block editor; also returns the state, and the index run's progress when one is going | 404 `perflinking_not_found` (not a tracked content type); 409 `perflinking_no_index` (with `building` true while the first inventory is going); 413 when the body is over 2 MB |
| `GET /suggestions` (`post_id`) | editor of the post | F3, from saved content | 404, 409 as above |
| `POST /post-settings` (`post_id`, `keywords`, `left_out`) | editor of the post | stores the two F2 values; when the post has a row, writes its `left_out` and marks it `queued` | 400 with the rule that was broken; 404 (not a tracked content type) |
| `POST /dismiss` (`source_id`, `target_id`) | editor of the source | adds the dismissal and deletes the stored F5 result for that pair, if there is one; answers with the new number | 404 |
| `DELETE /dismiss` (`source_id`) | editor of the source | clears the source's dismissals; answers with 0 | 404 |
| `POST /scan` (`target_id`) | admin | starts the F5 search; 202 | 404; 409 `perflinking_no_index`; 409 `perflinking_nothing_to_match`; 409 `perflinking_busy` (checked in that order) |
| `POST /links` (`source_id`, `target_id`, `anchor`) | admin who is also editor of the source | F5 insert; 201 | the F5 table |
| `POST /changes/<id>/undo` | admin who is also editor of the source | F5 undo; 200 | the F5 list |
| `POST /settings` | admin | the Settings tab and "Keep data" | 400 with the field |

One index run or search at a time (`perflinking_busy`); the drain waits while either runs.

- **Hooks for developers** (public API, STANDARDS N7). Filters: `perflinking_capability`; `perflinking_post_types( array $types )` (applied after the setting); `perflinking_max_posts`, `perflinking_max_phrases`, `perflinking_max_link_rows`, `perflinking_max_content_bytes`; `perflinking_max_suggestions`; `perflinking_stop_words( array $words, string $locale )`; `perflinking_can_edit( bool $can, WP_Post $post )` (false keeps the plugin from editing that post); `perflinking_suggestions( array $suggestions, int $post_id )` (may remove or reorder, not add). Actions: `perflinking_link_inserted( int $change_id, int $source_id, int $target_id )`, `perflinking_link_removed( int $change_id )`.
- **Admin UI.** One submenu, Tools → Internal Linking (STANDARDS N2). In the editors: one sidebar (block editor) or one meta box (classic), on tracked content types only. No dashboard widget, no admin-bar item, no column in the posts list, no notice anywhere.
- **Component → flows map.**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Index/Posts.php` | F1, F2 | administrator, editor and author (saving) |
| `src/Index/Indexer.php`, `Phrases.php`, `Links.php`, `Menus.php` | F1, F4, F5 (after an insert) | administrator |
| `src/Text/Extractor.php`, `src/Text/Normalizer.php` | F1, F3, F5 | administrator, editor, author |
| `src/Suggest/Matcher.php`, `Ranker.php` | F3, F5 | administrator, editor, author |
| `src/Suggest/InboundScan.php` | F5 | administrator |
| `src/Content/Inserter.php`, `Changes.php` | F5, F3 (`Inserter` makes the block editor's `html`) | administrator, editor with our capability filtered in |
| `src/Editor/Panel.php`, `assets/editor.js` | F2, F3 | administrator, editor, author, contributor (own drafts) |
| `src/Jobs/*` | F1, F5, F6 (Cancel) | administrator |
| `src/Admin/Screen.php`, `assets/admin.js` | F4, F5, F6 | administrator, subscriber (refused) |
| `src/Rest.php` | F1 to F6 | administrator, author (own posts only), subscriber and logged-out (refused) |
| `src/Status.php` | F6, F1 | administrator |
| `src/Cli.php`, `src/Cli/Cleanup.php` | F6, §14 (`cleanup --network`) | shell user |
| `src/Lifecycle.php` | §14 | administrator, network administrator |
| `src/Lifecycle/Uninstall.php` | §14 | administrator, network administrator |

### v0.2 design additions

- **One new component** (the 21st): `Text\StopWords` (the filler-word list for a locale: reads `src/data/stopwords-<language>.php`, normalises it, applies `perflinking_stop_words`, once per request and only when `Text\Normalizer` first needs it). F8 changes `Text\Normalizer` and `Index\Phrases`, which already exist. §9's count of 20 above is the v0.1 count.
- **No new table, option, post meta, route, setting or hook.** `perflinking_state` gets one key, `terms_rule` (F7); it is removed with the option on uninstall, as the rest of `perflinking_state` already is. The `perflinking_stop_words` filter keeps its signature (F7 says what it now receives).
- **Component → flows map, v0.2 rows.**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Text/StopWords.php`, `src/data/stopwords-de.php`, `stopwords-es.php`, `stopwords-nl.php` | F7 | none (a library of `Text\Normalizer`, used by administrators, editors and authors through F1, F3 and F5) |
| `src/Text/Normalizer.php`, `src/Index/Phrases.php` | F7, F8 | as in the v0.1 map |
| `src/Status.php`, `src/Lifecycle.php` | F7 (the status line, the upgrade) | administrator |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page (active vs inactive) | +0 queries, and no script, style, markup or content filter of ours (PR gate); time recorded, judged nightly | QUALITY.md §5, and the org pain suite's front-end check |
| Admin screens other than ours and the editors | +0 queries, no asset of ours | the org pain suite |
| Opening an editor | at most 1 query of ours (the settings, to know the tracked content types); on a tracked content type one script, `editor.js`, 12 KB gzipped or less, and one style of 2 KB or less; no request of ours until the panel is used | a test on the editor request; the build's size check |
| Saving a post | at most 4 queries of ours (the settings; whether the row exists; for a new row, the count against the cap; the write); 1 for a viewable type the owner unticked; none for revisions, autosaves and types that are not viewable, and none at all before the first index run; no HTTP request; nothing scheduled | a test on the save request |
| A suggestions request (the request where the product does its job) | at most 20 queries of ours; reads at most 1,000 blocks and 5,000 terms; under 500 ms server time (nightly) | a test on the request for the 5,000-term post of `linking-large` (§12), with its 20,000 rows and 120,000 phrases in place |
| An insert or an undo | at most 30 queries of ours; no HTTP request | a test on the F5 insert into fixture E and its Undo (E has one outside link and no internal one before the insert), using `tests/phpunit/Fixtures/OurQueries.php`, the per-caller count for PHPUnit (the perf mu-plugin has none) |
| Inventory batch | 500 posts or 20 seconds, whichever comes first | job runner test |
| Read batch (index run and drain) | 50 posts or 20 seconds | job runner test |
| Search batch (F5) | 200 posts or 20 seconds | job runner test |
| An idle drain run | exactly 3 queries of ours (F1, the drain: read the state, look for queued rows, write the state) | job runner test |
| Our screen, 5,000 rows | 20 queries of ours or fewer on the Links tab's default view, the diagnostics block at its foot included; one script, `admin.js`, 8 KB gzipped or less, on our screen only; under 300 ms server time (nightly) | product fixture `tests/fixtures/linking-large` (§12) |
| Our screen, 20,000 rows (the cap) | 20 queries of ours or fewer, the same view; under 600 ms (nightly) | the same fixture at 20,000 rows |
| Autoloaded options | the two autoloaded values together under 50 bytes | autoload test (STANDARDS §4.3) |

**v0.2 additions** (the rows above all still hold):

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page, and an editor open (F7, F8) | the word lists and the F8 rules are not loaded: +0 queries and +0 files read | the same tests as the v0.1 rows |
| A word list (F7) | one PHP array file of 3 KB or less, read at most once per request and only by index reads, suggestions and searches; +0 queries | PHPUnit `Text/StopWordsTest` (query count and a file-size assertion) |
| Terms for text in Chinese or Japanese (F8) | the same caps as v0.1: 5,000 terms for a request, 1,000 blocks; reading 50 posts of such text fits the 20-second batch | job runner test on the language fixture, 50 posts of 3,000 characters |
| A suggestions request on such a post (F8) | at most 20 queries of ours, as v0.1 | PHPUnit on the 5,000-term post, built from characters |

**What counts as a query of ours:** every database query whose call stack passes through this plugin's code (CORE included), as the perf mu-plugin's per-caller count reports it. That includes an option or post-meta read or write that reaches the database; a value WordPress already holds in memory (an autoloaded option, the meta of a post already loaded) costs none. Two things are left out: the job runner's own bookkeeping for a job (CORE C5's lock, schedule and progress), and, for an insert or an undo, the queries WordPress makes inside `wp_update_post()` and its revision functions.

## 11. Compatibility

- Versions: the `PRODUCTION_PROFILE.md` floors and matrix (WordPress oldest-supported, most-common, newest).
- Runs alongside the factory conflict set, plus Rank Math. Yoast SEO and Rank Math: the focus keyword is read from post meta where it exists; neither is needed and nothing of theirs is changed. LiteSpeed Cache: nothing of ours is on the front end; an insert is an ordinary post update, so the cache plugin purges as it does for any edit. A plugin that adds links when a page is shown may be active too: its links are not in the stored content, so they are not counted, and the readme's FAQ says so.
- Editors: the block editor (the sidebar, and one-press insert); the classic editor, with or without the Classic Editor plugin (the meta box, and the link to copy). Posts made with Elementor: tracked, counted and offered as targets from their stored content; as sources they get copy-only mode on the WordPress edit screen (F3), and the plugin never edits them (F5, §15.3). Oxygen: the same, checked by hand at release (QUALITY.md §7).
- Themes: nothing is rendered on the front end, so any theme.
- Multisite: supported, each site with its own tables, settings and index. The tables for a new site are created on `wp_initialize_site` and removed on `wp_uninitialize_site`; for a site that existed before network activation, `Lifecycle` creates them the first time our screen is opened, `POST /index` is called or one of our WP-CLI commands runs there with no `perflinking_db_version` (never on a front-end page load, and not from the save hooks, which do nothing until an index exists). Links to other sites of the network are external. No network screen in v0.1.
- WooCommerce: products are a viewable post type and are tracked like posts, with the product description as the content; nothing WooCommerce-specific.

## 12. Tests that prove it

**The linking fixture** (`tests/fixtures/linking`). The plugin needs no network, so there is no mock server: the lab is a fixed set of posts, created by a WP-CLI script with the locale `en_US`, and the outbound-request logger of CORE C14, which must stay empty in every suite.

| Key | Type, status | Title | Extra | Content |
| --- | --- | --- | --- | --- |
| A | post, published | Rose Pruning Guide | keyword "pruning roses" | a paragraph with one link to D |
| B | post, published | How to Choose the Best Secateurs for Your Garden | — | a paragraph with two links to A |
| C | post, published | Composting | the Yoast SEO focus-keyword meta set to "compost heap" (the meta only; the plugin is not active) | an `h2` "Turning the heap weekly" and a paragraph without links |
| D | page, published | Shipping Policy | in the primary menu | a paragraph without links |
| E | post, published | Spring Garden Jobs | — | paragraph 1: "Good pruning of roses starts with sharp tools." Paragraph 2: "Before you choose the best secateurs, read our shipping policy." Paragraph 3: "A compost heap helps, and" + a link to an outside site with the text "the RHS" + " agrees." An `h2`: "Rose pruning guide for beginners". A code block: "compost heap" |
| F | post, published | Winter Garden Jobs | left out | a paragraph: "Rose pruning guide and compost heap notes." |
| G | post, published | Tool Care | — | a paragraph: "Keep secateurs sharp." |
| H | post, draft | Pruning Roses in Autumn | — | a paragraph |
| I | post, published, with a password | Members' Rose Notes | — | a paragraph with a link to C |

`tests/fixtures/linking-large` creates 20,000 minimal published posts (a title and one paragraph each, and one post of 5,000 terms in 200 paragraphs) and seeds, for those ids, 20,000 posts rows, 120,000 phrase rows and 200,000 link rows directly, so the screen's titles and the suggestions' targets are real posts; it serves the screen and request budgets. The factory's large fixture (10,000 posts) is used for the index run, nightly.

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, Must never 4, 5 | perf job; PHPUnit `Index/PostsTest` (the save hook); large fixture, nightly | +0 queries and no content filter on the front end; a save makes at most 4 queries of ours and reads no content; every batch stays inside §10 at the caps |
| P2 | the org pain suite (`tests/e2e/org/`) | one submenu, no notice, no promotion |
| P3, Must never 1 | outbound-request logger in every suite; PHPUnit `NoHttpTest` | the logger is empty after activation, an index run, suggestions, a search, an insert and an undo; no file under `src/` or `assets/` calls `wp_remote_*`, `wp_safe_remote_*`, `curl_*`, `fsockopen` or `fetch` to another host |
| P4 | the org pain suite; Playwright `fresh-install.spec` | nothing asks for an account, a key or a card; every flow of §8 works with no licence code in the build |
| P5, Must never 9 | Playwright `survives-removal.spec` | after an insert, deactivating and then deleting the plugin leaves the link in the post, and the link has an `href` and no other attribute |
| P6, F3 | PHPUnit `Text/NormalizerTest`, `Suggest/MatcherTest`, `Suggest/RankerTest`; Playwright `suggestions.spec` | every F3 criterion; the F1 phrase table's rule and score for each source; segments, entities, brackets and tags break a match |
| Must never 2 | PHPUnit `Content/InserterTest`; Playwright `no-auto-change.spec` | an index run, a drain run, a save, a search and the suggestions request leave every post's content byte for byte the same; only `POST /links` and an undo change one post |
| Must never 3 | PHPUnit `Content/InserterTest`; Playwright `undo.spec` | every insert has a change row whose Undo restores the content byte for byte; revisions before and after exist where the content type keeps revisions; with revisions off, Undo still works |
| Must never 6 | PHPUnit `Suggest/RankerTest` | no suggestion to self, to a target already linked, at the limit, or beyond 10 for one source post; none inside a link, heading, code or button |
| Must never 7 | PHPUnit `Content/InserterTest`; Playwright `block-valid.spec` | the content before and after differs only by the two tags; the block editor reports no invalid block, after a server-side insert and after the sidebar's Insert; a locked post, a post `perflinking_can_edit` rules out and a save that would strip markup are refused |
| Must never 8 | PHPUnit `Suggest/RankerTest`, `Index/PostsTest` | left-out, dismissed and ignored cases; drafts, private, scheduled and password-protected posts have no row and are in no response |
| F1 | PHPUnit `Index/IndexerTest`, `PhrasesTest`, `LinksTest`, `MenusTest`, `Text/ExtractorTest` | every F1 criterion; link classification and resolution; eligible text for block and classic content |
| F2 | PHPUnit `RestTest` (`/post-settings`), `Index/PhrasesTest`; Playwright `keywords.spec` | every F2 criterion, in the block editor and in the classic editor |
| F4 | Playwright `report.spec`; PHPUnit `ScreenQueryTest` | every F4 criterion; each view's count equals its rows |
| F5 | PHPUnit `Suggest/InboundScanTest`, `Content/InserterTest`, `RestTest`; Playwright `inbound.spec` | every F5 criterion; every line of the insert table gives its status and code |
| F6 | Playwright `screen.spec`, `permissions.spec`; PHPUnit `StatusTest`, `CliTest` | the status-header table; settings validation; 401, 403 and 409 answers; exit codes |
| §11 | PHPUnit multisite group `MultisiteTest`; Playwright on the multisite stack | two sites keep separate tables and settings; a new site gets its tables; an older site gets them on first use; a deleted site leaves nothing |
| §14 | upgrade and uninstall suites (CORE C12, C14) | the leftover scan is empty after uninstall: no table, option or `_perflinking_` post meta; inserted links are still in the posts |

**v0.2 tests.** *The language fixture* (`tests/fixtures/linking-lang`, made by the same WP-CLI script; the test sets the site locale before it builds the index, and the outbound-request logger must stay empty): published posts "Die Pflege der Rosen im Garten", "Guía de poda de las rosas", "De zorg voor rozen in de tuin" and "玫瑰修剪指南", each with one paragraph of its own words; a post "指南"; and the drafts of F7 and F8 as the criteria give them. The v0.1 linking fixture is not changed.

| Flow | Test (type, file) | Passes when |
| --- | --- | --- |
| F7, Must never 1, 4, 5 | PHPUnit `Text/StopWordsTest`, `Text/NormalizerTest`; `StatusTest` (the amber line); `LifecycleTest` (the upgrade); Playwright `languages.spec` | every F7 criterion; each list's words are the ones in §8, after normalising; the filter wins; an unreadable file gives an empty list and one log entry; the upgrade changes nothing but `terms_rule`; nothing is loaded on the front end |
| F8, Must never 6, 7 | PHPUnit `Text/NormalizerTest`, `Index/PhrasesTest`, `Suggest/MatcherTest`, `Content/InserterTest`; Playwright `cjk.spec` | every F8 criterion; script cuts at the change of script; segment marks break a match; minimum lengths; the insert changes only the two tags |
| Regression | the whole v0.1 suite | unchanged results on the v0.1 fixture, which is `en_US` and Latin |

*v0.2 edge cases:* a title mixing scripts ("Rosen 玫瑰修剪指南"; both the Latin and the character terms); a Spanish title whose every word is in the list (no phrase, as F1's rule for a title with fewer than 2 terms); a German word with an umlaut written as `u` plus a combining mark (matches `für`); a locale of `de_DE_formal`, `de-AT` or `es_MX` (the language part decides); a Korean text (unchanged: Hangul is written with spaces); a Thai text (unchanged, §15.6); an anchor of Chinese text inside `<em>` (two text nodes, no match, as F3).

Edge cases to test, each with its expected result: a title that is one word (no `title` phrase); a title of 12 terms (the first 10 are used; a stretch of 5 is needed); a keyword equal to another post's title (both targets are suggested, the keyword first); two targets matching overlapping words (both listed; after one is inserted the other is gone on refresh); an anchor that would hold `&amp;` (no match: the entity ends the run); text inside `[gallery ids="1"]` (not matched); a paragraph inside a `core/quote` block (eligible, the innermost block is the paragraph); a `core/html` block (not eligible); classic content without `<p>` tags (eligible); a relative link `/shipping-policy/` (internal, resolved to D); on a site whose home URL is `https://<host>/site1`, a link to `https://<host>/site2/about/` (external); a link to `https://WWW.<host>/shipping-policy/#returns` (internal, resolved to D); a link to an upload (internal, unresolved, counted in `out_internal`); a post linking to itself (unresolved; not counted in `in_links`); a site with locale `de_DE` (no word dropped, no plural rule; exact terms match); a post with 6,000 terms (matched on the first 5,000, with the "only part" state); a target whose slug changed after the source was read (the old link is unresolved at the source's next read); revisions switched off with `WP_POST_REVISIONS` false (insert and Undo work; the line says revisions are off); the job runner on Action Scheduler and on plain WP-Cron (the same results).

## 13. Privacy, security and outside connections

- **External requests: none.** The plugin never contacts another host, from the server or from the browser: not on activation, not while indexing, not for suggestions. The readme's "External services" section says "None". Nothing is sent to us or to anyone; there is no account, no card and no email address anywhere in the plugin.
- **What a suggestions request carries:** the text of the post being edited goes from the author's browser to the site's own REST API, is matched in memory and is not stored.
- **Personal data:** none stored. The tables hold post ids, counts, phrases made from titles, headings and keywords, the anchors of suggested links with up to 60 characters of the post's own text each side, and the record of links added (post ids, anchor, URL, time; no user). The post's own revisions record who saved them, as WordPress always does. No exporter or eraser is needed, and no privacy-policy text is registered because nothing about visitors or users is collected.
- **Security beyond STANDARDS §3:**
  - Suggestions and reports only ever name published, password-free posts of viewable post types, so nothing private is shown to an author through them (Must never 8).
  - An insert never puts request data into a post. The request's `anchor` is only compared with the post's own text; the bytes that are wrapped are the post's, and the `href` is the target's permalink from WordPress, escaped with `esc_url()`.
  - No WordPress content filter is bypassed. An insert or an undo saves through `wp_update_post()` like any edit. Where the user lacks `unfiltered_html` and that save would strip other markup from the post, the plugin refuses instead of saving (F5, check 8), so pressing a button here never removes anything from a post. A test asserts that the content before and after differs by exactly the two tags.
  - Insert and undo need both our capability and `edit_post` for the source, and refuse a post another user has open.
  - Everything shown in the editor panel and on our screen (titles, anchors, the text around them) is escaped as text.
  - A request body over 2 MB, more than 1,000 blocks or more than 5,000 terms is cut or refused as F3 and §9 say, so one request cannot be made arbitrarily large.

- **v0.2:** no change to anything above. The word lists are fixed files in the plugin; F8 adds no stored data; no request is made; no personal data is stored.

## 14. Install, upgrade, deactivate, uninstall

- **Activate:** creates and verifies the five tables and sets `perflinking_db_version` (failure shows on our screen, never a fatal). Builds no index, schedules nothing, makes no request and shows no notice.
- **Upgrade:** versioned, idempotent migrations keyed on `perflinking_db_version` (CORE C12); v0.1 is the first version.
- **Upgrade to v0.2:** the migration writes `terms_rule` into `perflinking_state` when an index exists, using the v0.1 rule for the site's locale (F7); it deletes and moves nothing, and the owner chooses when to Rebuild index. A site with no index writes nothing.
- **Deactivate:** stops the jobs and removes the drain's schedule. Keeps the tables, the settings and the post meta. Links the plugin inserted stay in the posts and keep working. On reactivation the drain is scheduled again if `perflinking_built` is set; posts changed in between are found by the next Rebuild index, and the status header's date shows how old the index is.
- **Uninstall:** drops the five tables, deletes every option, the three post meta keys, the event log and the scheduled jobs. With "Keep data" ticked, the tables, the post meta and the event log stay. In both cases the links the plugin inserted stay in the posts: they are the site's content, and Undo is the way to remove one before uninstalling.
- **Multisite:** as §11. Uninstall walks the network's sites 100 at a time in the request WordPress gives it. For a network too large to finish that way, the readme says to run `wp performant-linking cleanup --network` first: it does for each site what uninstall does (honouring that site's "Keep data"), then sets the network option `perflinking_cleaned`. While that option is set, no table is created on any site and uninstall skips the walk; uninstall deletes the option, and activating the plugin again clears it.

## 15. Open questions

1. **Reading a text node's raw bytes and position from WordPress's HTML tag processor.** `Text\Extractor` needs each text token as it is written (to end a run at an HTML entity) and its start and length (so `Content\Inserter` can wrap the anchor). The documentation read on 2026-12-19 shows `next_token()` (since 6.5), bookmarks, and a protected list of spans built from each token's start and length, but does not say that a bookmark may be set on a text token, or whether a text token's text is returned decoded. *The developer confirms it on WordPress 6.8 as the first task of milestone 1, with a subclass that sets a bookmark on each `#text` token and reads its span and raw bytes. If that does not work, `Text\Extractor` gets the positions by walking the tokens and adding up their lengths; either way no regular expression is run over HTML.* **Settled 2026-12-20: the bookmark approach works, on WordPress 7.2 (the dev stack's version; the PHPUnit run `Text/TagProcessorTest`). Setting a bookmark on a `#text` token gives its byte span, and the bookmark is released at once, so the fallback is not needed. `get_modifiable_text()` returns a text token decoded (`&amp;` becomes `&`), and the raw bytes are the span's `substr()`.** The WordPress 6.8 minimum is not yet tested by a run.
2. **The post meta key Yoast SEO uses for the focus keyword.** `_yoast_wpseo_focuskw` is the name expected; it was not read in Yoast's own documentation or source on 2026-12-19. Rank Math's key, `rank_math_focus_keyword` (a comma-separated string), was read in its knowledge base. *The developer confirms the Yoast key from the plugin's source in the dev environment before wiring the `seo` source in milestone 2, and sets the fixture's meta for C to match.* **Not confirmed, 2026-12-20: Yoast SEO is not installed in the dev environment (`bin/dev wp plugin list`), so its source could not be read. `_yoast_wpseo_focuskw` stays, as the fixture already uses it.**
3. **How a post made with a page builder is recognised.** `perflinking_can_edit` needs a built-in answer for Elementor (a post meta that marks a post as built with it). *The developer reads it from Elementor's source in the dev environment in milestone 3. Until then only the filter decides; the F3 and F5 criteria for such a post use the filter, so they do not wait for this.* **Not confirmed, 2026-12-23: Elementor could not be installed in the dev environment (`bin/dev wp plugin install elementor` failed: wordpress.org was not reachable), so its source could not be read. Nothing is added to `Inserter::can_edit()`; only the `perflinking_can_edit` filter decides.**
4. **What `url_to_postid()` costs per link in a background job, and whether it resolves every viewable post type's permalinks there.** *The developer measures it on the large fixture in milestone 1. If 50 posts do not fit in 20 seconds, the time limit already ends the batch early; `Index\Links` keeps a per-batch memory of URLs it has resolved.*
5. **How the block editor hands over and takes back a paragraph's or list item's content.** F3 needs two things from the editor's data API: the block's `content` as a string of HTML, and setting it from a string of HTML. Since WordPress 6.5 the attribute may be a rich-text object rather than a string; that it converts to a string and accepts one back was not read in the block editor handbook on 2026-12-19. *The developer confirms both on WordPress 6.8 at the start of the F3 work in milestone 2. The spec depends on nothing else from the editor: the server makes the new content, and the script only compares and replaces.* **Settled 2026-12-23: read with `toHTMLString()` when the value has it, else `String( content )` (both give the HTML string); `updateBlockAttributes( clientId, { content: <html string> } )` takes a string back. See the PR for the run on the dev stack.**

6. **v0.2: languages written without spaces other than Chinese and Japanese, and how well one character to a term works.** Thai, Khmer, Lao and Burmese have no spaces and no one-character-per-term rule is known to serve them; Thai also writes vowels as combining marks, which F1's "not a letter or a digit" split would cut. No source was read for any of this and no one on the team has checked F8's minimums (2 to 10 characters for keywords, 3 to 10 for titles and headings) against real Chinese or Japanese text. *Before F8's issue is taken, someone who reads Chinese or Japanese checks the F8 fixture's sentences and says whether the minimums give useful suggestions; the developer then adjusts F8's numbers and nothing else. These other scripts stay later.*
7. **v0.2: Spanish, German and Dutch lists.** The three lists in F7 are short lists of very common function words written for this spec, not copied from a source. *A reader of each language checks them before the F7 issue is taken; a word they remove or add changes F7 and the fixture's expected terms only.*

## 16. Sources

- Internal Link Juicer: https://wordpress.org/plugins/internal-links/ (version 2.26.1, installs, ratings by star, requirements, the free and Pro feature lists, the FAQ on how links are generated; page copy of 2026-12-18, read 2026-12-19). Its reviews list: https://wordpress.org/support/plugin/internal-links/reviews/ (read 2026-12-19). Last-updated 2026-11-18 from factory `research/performant-internal-linking.md` (API, 2026-12-06).
- Link Whisper Free: https://wordpress.org/plugins/link-whisper/ (version 1.0.1, installs, ratings by star, requirements, the free and Premium feature lists, its statements about its AI engine, the changelog; page copy of 2026-12-18, read 2026-12-19). Last-updated 2026-11-21 and 152 ratings from the factory research (API, 2026-12-06); the page copy shows 153.
- Internal Links Manager: https://wordpress.org/plugins/seo-automated-link-building/ (version 3.2.0, installs, ratings by star, features, Pro features; page copy of 2026-12-18, read 2026-12-19). Last-updated 2026-10-20 from the factory research.
- SEO WRITING: https://wordpress.org/plugins/seowriting/ (version 1.17.0, installs, ratings by star, what it does, the account it needs; page copy of 2026-12-18, read 2026-12-19). Last-updated 2026-12-04 from the factory research.
- Reviews read on 2026-12-19: https://wordpress.org/support/topic/banner-in-admin-that-shows-everywhere-and-cant-be-removed/ (2025-11-27); https://wordpress.org/support/topic/admin-dashboard-advert-cannot-be-dismissed/ (March 2026, with the author's reply); https://wordpress.org/support/topic/link-whisper-ai-tool-used-16414829-tokens-in-24-hours-2/ (2025-05-16). Titles and dates read from the reviews lists, the review pages themselves not opened: "Very irrelevant, slows down website" (2020-10-20, https://wordpress.org/support/plugin/link-whisper/reviews/?filter=2), "Crashed my site" (2026-11-17) and "charging twice for site analysis and plugin functions" (2026-05-09) on https://wordpress.org/support/plugin/link-whisper/reviews/, and "The free tier isn't sufficient to decide whether pro will work at all" (2026-01-13) on the Internal Link Juicer reviews list.
- Low-star review themes (83 reviews) and the other linked reviews: factory `research/performant-internal-linking.md` (2026-12-06).
- WordPress HTML tag processor (`next_token()` since 6.5, bookmarks, what the class can and cannot do): https://developer.wordpress.org/reference/classes/wp_html_tag_processor/ (the first half of the page, read 2026-12-19).
- `wp_save_post_revision()` (saves the post's current state; saves nothing for an autosave, a content type without revisions, revisions switched off, or an unchanged post): https://developer.wordpress.org/reference/functions/wp_save_post_revision/ (read 2026-12-19).
- `PluginSidebar`, imported from `@wordpress/editor`: https://developer.wordpress.org/block-editor/reference-guides/slotfills/plugin-sidebar/ ; the move of the editor's extension points to `wp.editor` in WordPress 6.6, and that they then load in both the post and the site editor: https://make.wordpress.org/core/2024/06/18/editor-unified-extensibility-apis-in-6-6/ (both read 2026-12-19).
- Rank Math's focus-keyword meta key and its comma-separated value: https://rankmath.com/kb/how-to-automate-the-insertion-of-focus-keyword (read 2026-12-19).
