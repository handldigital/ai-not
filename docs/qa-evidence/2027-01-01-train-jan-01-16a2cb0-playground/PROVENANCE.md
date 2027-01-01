# train/jan-01 live-site check at 16a2cb0

Dev evidence for the combined build. Not a QA verdict and not a merge.

- Train: `train/jan-01` at `16a2cb0052b1774264660d6f482d1bc0e571505b`
- Base: `train/dec-29` at `2fff8e306c64fc618eb4e7158b7d57dd68ac1594`
- Added: PR548 at `37c4f246fc2dd596d59ec8322f1afe0d7921857e` (clean merge; two files only)
- Main: `624ac5a9ef78193474df9249eb5d6562b028d367`
- When: 2027-01-01
- Site: local Playground CLI, PHP 8.3, WordPress latest. The clean worktree at the train SHA was mounted as `handl-ai-connector-access-control`. Not handl-sandbox.
- Actor: Playground `admin`
- UI mode: Full menu (`handl_aicac_ui_mode=full`) so every registered extra tool is reachable. Simple mode hides unpinned tools and a direct visit then returns "The requested page does not exist."
- Demo Mode seeded. Onboarding marked complete. Checklist dismissed.
- Debug: `WP_DEBUG`, `WP_DEBUG_LOG` on, `WP_DEBUG_DISPLAY` off.
- SHA mark: black bar under each 1440x900 capture.

## Tests

PHPUnit on the train worktree, PHP 8.3, `memory_limit=512M`:

```
OK (2215 tests, 13459 assertions)
```

`train/dec-29` previously reported 2207 tests. The extra 8 are `KeyAmnesiaTest`.

## Screens

80 registered AI Access Control screens returned HTTP 200. Index: `SCREENS.md`. Menu dump: `menu-dump.json` (80 menu rows, 81 registered hooks including the legacy settings slug).

The legacy slug `handl-ai-connector-access-control` is registered and then removed from Settings. `admin.php?page=handl-ai-connector-access-control` is a 404. That matches main's `remove_submenu_page` path. It is not a train regression.

No screen HTML contained `Notice:`, `Warning:`, `Fatal error:`, or `Deprecated:`.

## debug.log

The zero-notice bar was not met.

After visiting every registered screen, `debug.log` had 167 lines. Every line is the same notice:

`PHP Notice: Function _load_textdomain_just_in_time was called incorrectly. Translation loading for the handl-ai-connector-access-control domain was triggered too early.`

No warnings, fatals, parse errors, or deprecated notices.

The same notice appears on main `624ac5a` in the same Playground setup (10 lines after opening Dashboard, Activity, Alerts, and More tools). This is not a combined-build-only break, and it is not two PRs colliding. The log is in `debug.log`. The main sample is in `debug-main-624ac5a.log`.

## What this pack does not do

No PR was opened. No feature PR branch was edited. `readme.txt` was not changed. Cards stay In Progress.
