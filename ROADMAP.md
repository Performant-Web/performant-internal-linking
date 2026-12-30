# Roadmap

**Now: v0.1 only.** v0.2 is empty: its two features, F7 (more word lists) and F8 (Chinese and Japanese text), went back to **later** on Mike's decision (2026-12-25).

**v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: the check of open question 1 (its first task), `Lifecycle`, the tables, `Text\Normalizer`, `Text\Extractor`, the index (F1) with the `title`, `heading` and `keyword` phrase sources (the fixture sets the keyword meta directly), the drain, the linking fixture (§12), the screen's shell with the status header and the Links tab (F4). Milestone 2: `Suggest\Matcher`, `Suggest\Ranker`, the editor panel with keywords and "Leave this post out" (F2), suggestions in both editors (F3), the `seo` phrase source. Milestone 3: finding posts that could link to a page, Insert, Undo and the History tab (F5). Milestone 4: the Settings tab, WP-CLI, Copy diagnostics, the multisite suite (F6). Open question 1 is settled at the start of milestone 1, question 2 the `seo` source in milestone 2, question 3 milestone 3, question 4 milestone 1's batch size, question 5 the block editor's Insert in milestone 2.

**v0.3** (banked, `priority:3`): "Remove link" in the Links report, decided 2026-12-30 (SPEC §6 and §7); "Insert ticked links" on a target's page, several links at once from a preview with a tick and an Undo for each, decided 2026-12-30 (#168, SPEC §6 rule 2 reworded, §7). Built after v0.1 ships; editing a link stays with the editor.

**Next:** feedback from the first users, then what stays **later** in SPEC §7 (shortcode text, which waits for a decision on running other plugins' code), then the Pro candidates (in the Pro repo, once v0.1 ships).
