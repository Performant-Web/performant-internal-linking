# Release read: v0.1 against SPEC

Commit read: `4307d1f` (main, 2026-12-25). Read by one agent in one session, then used by hand on the dev stack (WordPress 7.2, PHP 8.3, Action Scheduler runner, single site).

Method: SPEC §6 "Must never" first, then each route, form handler and CLI command for capability, nonce, input, escaping and SQL, then the by-hand use. Test names below are the files under `tests/`; "seen" means seen by hand on this date.

## Must never (SPEC §6)

| # | What proves it |
| --- | --- |
| 1 No AI or outside service | `grep` of `src/` and `assets/` for `wp_remote*`, `curl_*`, `fsockopen`: no match. `tests/e2e/org/no-outbound.spec.ts`. The one browser console error seen on admin pages was the admin-bar avatar with no network. **No `NoHttpTest` exists** (SPEC §12 names it); see Found. |
| 2 No change without an action on one link | Seen: index, search and suggestions left post 6's content unchanged; only Insert link and Undo changed it. `Content/InserterInsertTest`, `InserterUndoTest`. SPEC's `no-auto-change.spec` does not exist. |
| 3 Undoable | Seen: Insert then Undo on the target page; the content after Undo was byte for byte the original. `InserterUndoTest::test_undo_restores_the_content_byte_for_byte`, `::test_revisions_off_round_trip`. |
| 4 No unbounded work | Read: every table insert is capped (`Phrases`, `Links`, `Drain` trims, `Changes::CAP`); jobs run in batches in `Jobs/`. `Jobs/IndexJobTest`, `DrainTest`. Not measured at 20,000 posts here. |
| 5 Nothing on visitors' pages | Read: hooks registered are `admin_*`, `rest_api_init`, `wp_after_insert_post`, `deleted_post`, menu saves, `shutdown` (event log), the drain; no `the_content`. `tests/e2e/org/frontend-zero.spec.ts`. |
| 6 No over-linking | `Suggest/RankerTest`. Seen: a target already linked is not suggested again after Insert (the panel said "No suggestions" for the same post). |
| 7 No damage to a post | Seen: the inserted link was `<a href="…">` inside the same paragraph, the rest of the block unchanged; the block editor reported `isValid: true` after the panel's Insert. `InserterInsertTest`. SPEC's `block-valid.spec` does not exist. |
| 8 Nothing ruled out or private | `Suggest/RankerTest`, `Index/PostsTest`. Draft "Privacy Policy" never appeared in the report (seen). Left-out, dismissed and ignored not exercised by hand. |
| 9 Links not marked | Seen: the inserted link had only `href`. `InserterInsertTest`. SPEC's `survives-removal.spec` does not exist. |

## Parity table (v0.1 rows)

| Row | What proves it |
| --- | --- |
| Suggestions in the editor, no AI | Seen in the block editor sidebar (post 8: one suggestion, "choose the best secateurs"); `wp performant-linking suggest 8` gave the same; `Suggest/MatcherTest`, `RankerTest`, `e2e/suggestions.spec.ts` |
| Insert in one press / copy link in classic editor | Block: seen. Classic: not used by hand; `Editor/PanelTest`, `e2e/suggestions.spec.ts` |
| Keywords, phrases, plurals, filler words | `Index/PhrasesTest`, `Text/NormalizerTest`; seen: a title phrase matched |
| Insert, Dismiss | Insert seen. Dismiss not used by hand; `RestTest` |
| Orphans; links report; link health | Seen: Links tab with All, Orphans, No links out, Left out, Not read counts equal to the rows; `e2e/report.spec.ts`, `Admin/ScreenQueryTest` |
| Ignored phrases, link limit, content types | Seen: Settings tab fields at 390 px; save not pressed. `SettingsTest`, `Admin/SettingsTabTest` |
| Any language with spaces, custom post types | `Text/NormalizerTest`; posts and pages seen; no custom type tried |
| Status header as dashboard, one Build index button | Seen at 1280 and 390 px |
| Add inbound links to old pages, with Undo | Seen (target page: Search, Insert link, Undo); `Suggest/InboundScanTest`, `e2e/inbound.spec.ts` |
| Keywords from SEO plugins, keyword panel, Leave this post out | Panel seen; `e2e/keywords.spec.ts`. No SEO plugin installed here |
| History of changes | `Admin/HistoryTableTest`; the tab loads at both widths (HTTP 200, no horizontal scroll); content of a populated History not looked at |
| WP-CLI, Copy diagnostics, Site Health | Seen: `wp performant-linking index` and `suggest`; diagnostics block on every tab; `CliTest`, `DiagnosticsTest`, `StatusTest` |

## Security read

- Every REST route (`src/Rest.php`) has a `permission_callback`: our capability, plus `edit_post` for the source on insert and undo; undo loads the change first and answers 404 for an unknown id. Logged out gives 401 through `may_edit`.
- The admin screen checks `Plugin::capability()` (`Admin/Screen.php:70`). Its buttons call REST (cookie nonce); there is no `admin-post` or AJAX handler of our own.
- SQL: every value goes through `$wpdb->prepare`; the interpolated lists are `array_map('intval')` ids or placeholder strings. LIKE uses `esc_like`.
- Insert refuses a save that would strip markup for a user without `unfiltered_html` (`Content/Inserter.php:215`).
- WP-CLI commands run as the shell user; not read line by line.
- Multisite: read only (`Lifecycle`, `Uninstall`); not run. No multisite stack was used and there is no `MultisiteTest`.

## Used by hand

Dev site, admin user, four posts added (Rose Pruning Guide, How to Choose the Best Secateurs, Composting, Spring Garden Jobs) beside the sample content.

| Flow | 1280 px | 390 px |
| --- | --- | --- |
| Activate, open the screen | Grey "No index yet" notice, Build index and Cancel buttons | Same, buttons wrap cleanly |
| Build index | Notice turned green: "6 posts, 6 orphans" | not repeated |
| Links tab | Table with Links in/out, External, Words, Note; counts equal rows | The table collapses to a titles list with a toggle; no horizontal scroll |
| Settings tab | not looked at on its own | Content types, link limit, ignored phrases, Save, all readable; "Content types" label sits directly under the tabs |
| History tab | not looked at | loads, no horizontal scroll; empty |
| Posts that could link to a post | "No results stored", Search button; Search ran as a background job and showed "Reading posts: 0 of 0" until the queue ran (here by `wp action-scheduler run`); then one source with Insert link and Dismiss | not repeated |
| Insert link, Undo | "Link added. Undo", then "Link removed."; post content before and after identical | not repeated |
| Block editor panel | Keywords field, Leave this post out, link counts, one suggestion; Insert gave a valid block with the link and left the post unsaved | not opened |
| Deactivate | The inserted link stays in the post | — |
| Uninstall (`wp plugin uninstall --skip-delete`) | No `perflinking` table, option or post meta left | — |

Things that looked odd (none was changed):
- With no index, the Links tab shows no table and no message of its own; the page is the notice, the tabs, then the Keep data box.
- The Cancel button shows when nothing is running.
- The suggestion's meta line is a bare number after the source (`Title · 0` in the editor is the target's inbound links; `Title · 80` on the target page is the score). Neither says what it is.
- The inbound search shows "Reading posts: 0 of 0" until the first batch runs.
- The Links tab's rows are tall (about 70 px) for one line of data.

## Found

Missing tests that SPEC §12 names (filed, not fixed here: #139, #140):
- `NoHttpTest` (PHPUnit), `MultisiteTest` and the multisite Playwright run: #139.
- #140: Playwright `survives-removal`, `no-auto-change`, `undo`, `block-valid` and `permissions` specs.

No defect small and certain enough for a fix with a failing test was found. `bin/check --gate` checks `debug.log` (result in the PR).

## Not checked

Classic editor panel; Dismiss; Leave this post out; keywords saved and used; ignored phrases; link limit; a populated History tab; Settings save; the large fixture (20,000 posts) and the budgets of §10; multisite; plain WP-Cron runner (this stack uses Action Scheduler); WordPress 6.8 (the stack runs 7.2); an SEO plugin; a custom post type; screenshots at 390 px of the target page and the editor; screen readers and keyboard-only use.
