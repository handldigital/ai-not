# PR534 landing follow-up (Activity first viewport)

Verdict: PASS for the new acceptance line. First Live Preview viewport shows sample Activity rows with Deny badges, not setup tasks. View preview text starts with `Sample:`.

- When: 2026-12-14 ~05:31 UTC
- Blueprint head: `9344f61` on `feature/aicac-533-shop-window`
- Capture: local Playground CLI `@wp-playground/cli@3.0.20` at `http://127.0.0.1:9412`, Chromium 1440×900, viewport (not full page). Untouched. No SHA bar (Playground has none).
- Blueprint changes vs `125c025`: `landingPage` → `admin.php?page=handl-aicac-activity`; seed `handl_aicac_checklist.dismissed=true` before Demo_Mode / sample seed.
- Published 1.7.0 path: Activity page, "Showing 9 of 9 entries", Deny badges on visible rows, plugin paths `sample-chat-widget/...` and `sample-seo-writer/...`. No "Needs setup" on this screen. View preview opens to `Sample: Chat Widget deny burst`.
- Console: no PHP Notice / Warning / Fatal.
- Option dump (`published-verify.json`): log_count=9, checklist_dismissed=true, sample prompts all start with `Sample:`.

Kent's other captures from `docs/qa-evidence/2026-12-14-pr534-125c025-playground` still stand (Activity full page, main-zip Dashboard/Activity, consoles). Only `01-published-landing` is replaced by this pack's file for the new AC.
