# PR534 mixed-row landing follow-up

Verdict: PASS for the updated acceptance line. First Live Preview viewport (1440x900) shows at least three sample Activity rows, and the three newest are Allow, Deny, and Observe (not a deny-only burst). View preview text starts with `Sample:`.

- When: 2026-12-14 ~05:38 UTC
- Blueprint head: `5ec2e66` on `feature/aicac-533-shop-window`
- Capture: local Playground CLI `@wp-playground/cli@3.0.20` at `http://127.0.0.1:9412`, Chromium 1440x900, viewport only. Untouched. No SHA bar (Playground has none).
- Blueprint changes vs `9344f61`:
  1. `landingPage` → `/wp-admin/admin.php?page=handl-aicac-activity#handl-aicac-report-window`
  2. 1.7.0 fallback seed re-timed so newest three rows are allow / deny / observe; six-row deny burst kept older. Still nine `Sample:` rows. `Demo_Mode::seed()` untouched.
- Fragment: kept by Playground/browser (`#handl-aicac-report-window` present on final URL). `#handl-aicac-report-window` was ~32px from the top of the viewport after load.
- Visible decisions in first viewport: allow, deny, observe, deny, deny (five badges). No "Needs setup".
- View preview opens to `Sample: SEO Writer fresh allow`.
- Console: no PHP Notice / Warning / Fatal.
- Option dump (`published-verify.json`): log_count=9, top3=[allow, deny, observe], checklist_dismissed=true.

Kent's earlier AC4 captures from `docs/qa-evidence/2026-12-14-pr534-125c025-playground` still stand except this pack replaces `01-published-landing` for the new AC.
