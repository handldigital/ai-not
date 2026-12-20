# PR537 / #536 Shelf-Edge: exact-SHA before/after (dev pack)

Dev evidence for QA to verify. Not a QA verdict.

- Before: main `624ac5a9ef78193474df9249eb5d6562b028d367` (clean detached worktree)
- After: PR537 head `14df4c1e6aa4cf6d3673f99057c4d8463d6e7eb4` (clean detached worktree)
- When: 2026-12-19 ~23:50 America/Chicago
- Site: local Playground CLI 3.1.68, PHP 8.2, WordPress latest, each build mounted as `handl-ai-connector-access-control`. Not handl-sandbox (MAMP was down).
- Blueprint: `blueprint.json` in this folder (PR534 Live Preview blueprint: onboarding complete, checklist dismissed, logging on, Demo Mode seed when the build has it).
- Capture: Chrome via Playwright, viewport only, no clicks. The black bar under each image is added after capture and shows the build SHA. The page pixels are untouched.
- `04` and `09` scroll to `#handl-aicac-report-window` with `scrollIntoView()`. That's what the Live Preview landing fragment does in Playground. Headless Chrome on the CLI server does not apply the fragment by itself.
- Measurements: `before-metrics.json`, `after-metrics.json`.

| AC | Before `624ac5a` | After `14df4c1` |
|----|------------------|-----------------|
| 1440: table vs frame | 1312 in 1194 (Deny right edge 1493, Create rule 1506: clipped) | 1194 in 1194; Allow, Deny and Create rule all inside (max right 1394) |
| 1280: table vs frame | 1312 in 1034 (all actions clipped) | 1034 in 1034; all actions inside (max right 1234) |
| 1024 | frame scrolls, page does not | table 960 in 778 frame: frame scrolls, page does not |
| Page horizontal scroll (all sizes) | none | none |
| Row height | 153px (model id breaks `gpt-4` / `o-min` / `i`; plugin code wraps per fragment) | 96px (model id on one line; plugin `<code>` truncated, full path in `title`) |
| Landing at `#handl-aicac-report-window`, 1440x900 | 4 full rows | 6 full rows |
| Insights 1440x900 | baseline | 85 px differ, all in the admin-bar avatar (top-right) and the WP footer (bottom-right). The plugin layout is unchanged. |
| PHP Notice / Warning / Fatal in page text | none | none |

Note on AC3 "top three still Allow / Deny / Observe": on a build that includes Demo Mode (main and PR537), the blueprint uses `Demo_Mode::seed()`, and its newest rows are a deny burst both before and after. Allow / Deny / Observe at the top comes from the 1.7.0 fallback seed in PR534, which only runs on the published build. PR537 is CSS plus one `title` attribute and does not change row order.
