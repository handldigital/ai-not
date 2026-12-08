# PR530 / #525 AICAC-GHOSTS live cross-test @ e5b4a6f

- Exact SHA: `e5b4a6fb6ac5cb39a40fd898a169057b4c649b8c`
- Deployed: live plugin dir at that SHA. The black bar is `git rev-parse HEAD` of that dir, not a painted claim.
- When: 2026-12-07 22:30–22:45 America/Chicago
- Site: `https://handl-sandbox/wp-admin/plugins.php`
- Actor: admin (administrator), real wp-admin session for screenshots; WP-CLI for AC1–AC5
- Verdict: PASS on AC1–AC5. No product defect. Card stays In Progress.

## Method

- Checked out live plugin to `e5b4a6f` for the feature shots and CLI acceptance.
- Created disposable fixtures under `wp-content/plugins/qa-ghosts-*` for CLI; `qa-ghosts-deact` only for the deactivated-name screenshot.
- Exercised activate / deactivate / delete / reinstall through WP-CLI.
- Policy dumps: `policy-baseline.json`, `policy-before-delete.json`, `policy-after-delete.json`, `policy-final.json`.
- Screenshots (SHA bar only, no other overlay):
  - `01-baseline-missing-paths.png` at `0b2e12a` — Plugins screen notice lists the six stale MISSING paths.
  - `02-ghosts-deact-named.png` at `e5b4a6f` — same six paths gone; deactivated fixture listed by name (`QA Ghosts Deact`).
- Feature branch was not pushed. Plugin dir restored to `0b2e12a` plus the pre-existing welcome-back line after this pack. Fixtures deleted. Policy restored to baseline byte-identical.

## Acceptance

1. Activate then delete without deciding: pending entry removed; notice count drops; path not listed. Policy dump before→after differed only in `new_plugin_pending.qa-ghosts-delete/qa-ghosts-delete.php`.
2. Deactivated but still installed: stayed pending and listed by name (`QA Ghosts Deact`).
3. Reinstall after deactivate+delete: pending and listed again.
4. Deleted plugin with an Allow rule: pending dropped; `plugins` Allow rule kept.
5. No installed pending plugins: notice count 0 (including six pre-existing MISSING pending entries filtered from the notice).

## Policy hashes

- baseline / final sha256: `b0d14fe6f8d8531d9c3f2b08ea8ee561558f3ba73d9226cb6995750bad8f6d3e` (equal)
- before-delete sha256: `aeae1909744025c631f24de094e64844cba14666ea42574d369d0182153e735d`
- after-delete sha256: `b0d14fe6f8d8531d9c3f2b08ea8ee561558f3ba73d9226cb6995750bad8f6d3e` (matches baseline; only the new pending key was removed)

## Restored

- Live SHA: `0b2e12a64ae453532c56aa7905adfbaf9b26771f` + welcome-back `maybe_track_last_seen` arity `, 0`.
