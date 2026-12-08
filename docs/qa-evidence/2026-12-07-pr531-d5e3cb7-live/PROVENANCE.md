# PR531 / #528 AICAC-CLEAN-EXIT live cross-test @ d5e3cb7

- Exact SHA: `d5e3cb738bd64e9536b0866a1556e69e80126a13`
- When: 2026-12-07 22:35–22:37 America/Chicago
- Site: `https://handl-sandbox/`
- Verdict: pass on AC1–AC6. No product defect. Card stays In Progress.
- Raw transcript: `TRANSCRIPT.txt`
- PR comment: https://github.com/handldigital/ai-not/pull/531#issuecomment-7506112817

## Method

- Not a wp-admin delete. The live plugin dir is a git checkout and was not switched to the feature branch.
- `wp db export` first (local only; the dump is not in this pack).
- Uninstall ran through `wp eval` with `WP_UNINSTALL_PLUGIN` defined, including this head's `uninstall.php` from a temp copy. The live checkout's `uninstall.php` was not the file executed.
- Uninstall policy was set to `purge` for the run. Missing policy means keep, so the purge path would not have run otherwise.
- Real `uploads/handl-aicac-siem/` was moved aside before the run. A symlink of that name pointed at a canary folder. The real log and `mu-plugins/handl-aicac-guard.php` were copied back after the checks. `wp db import` does not restore files.
- No passwords, no database dump, no user records in this pack.

## Restore

- Plugin dir: `0b2e12a` plus the pre-existing welcome-back line (`admin_init` hook, accepted args 0).
- Plugin active after import.
- Policy option MD5 before export and after import: `87fb5b20d854df8ea997dd7b6659f1b9`.
