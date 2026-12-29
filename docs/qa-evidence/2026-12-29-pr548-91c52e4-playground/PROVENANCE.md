# PR548 / #542 Key amnesia: exact-SHA pack

Dev evidence for QA to verify. Not a QA verdict.

- Exact SHA: `91c52e49bc3847f1967c94e90d14cb1fb099224f`
- PR: https://github.com/handldigital/ai-not/pull/548
- When: 2026-12-29 01:56 America/Chicago
- Site: local Playground CLI 3.1.68, PHP 8.3, WordPress 7.2, one worker. This SHA mounted as `handl-ai-connector-access-control`. Not handl-sandbox. The live plugin checkout was not touched.
- Salt change: `defineWpConfigConsts`, method `define-before-run`. The call returned on the server pool. Confirmed `AUTH_KEY` equaled the rotated value before the notice shot, then the original value before the restore shot. Not a mu-plugin salt filter.
- The black bar is `git rev-parse HEAD` of the mounted worktree. Viewport 1440x900. The bar adds 36px.

## What each file shows

| File | Proof |
|---|---|
| `01-custody-stored-no-notice.png` | Key stored. Screen shows `Stored key ••••52e4`. No salt notice. |
| `03-notice-after-auth-key.png` | After `AUTH_KEY` change. Notice: "Security keys changed. Stored AI provider keys cannot be read." Link: "Enter them again on Key custody." The stored row is still there. |
| `04-activity-first-load.png` | Activity, first load. One row, `2026-12-29 07:55:20`, decision Deny. "Showing 1 of 1 entries". |
| `05-activity-second-load.png` | Same row on a second load. Still 1 of 1. Direct count of `reason=key_amnesia` rows was 1 after both loads (`results.json`). |
| `06-restored-notice-gone.png` | Original `AUTH_KEY` restored. Notice gone. `Stored key ••••52e4` still shown. |
| `07-key-readable.png` | Decrypt succeeds. `readable=true`, `row_present=true`, `plain_len=33`, `check=ok`. Raw vault bytes match the pre-rotation option. Full key is not printed. |
| `08-reenter-notice-cleared.png` | `AUTH_KEY` changed again, key re-entered. Notice gone. Stored row remains. |
| `08b-reenter-proof.png` | Check rewritten. `plain_len=31`, which matches the replacement and not the first key (33). |
| `09-no-keys-no-notice.png` | Vault and check deleted, then `AUTH_KEY` changed. No salt notice. |
| `02-vault-grep-before-after.png`, `grep-before.txt`, `grep-after.txt` | Raw `handl_aicac_key_custody_vault` from the options table, not `get_option`. 247 bytes before and after an untouched save. Identical, including `updated_at`. |

## Method

Foyer was set to full for the run. WordPress 7.2 simple mode removes the Key custody submenu, and `admin.php` then dies with "The requested page does not exist." That is not a product change in this PR.

An evidence-only plugin, not in PR548, granted `handl_aicac_view` so the screen would register. It is not in this pack.

The blue "Preview with sample data" box on the custody shots is the existing demo-mode call to action. It is not the salt notice.

The Activity cell prefixes the sentence with "Blocked by HandL:" because the existing denial-reason formatter treats an unknown string as a code. The sentence is in the cell. This PR does not change that formatter.

A later salt failure, after the original salt was restored, writes a second Activity row. The once-across-two-loads proof is `04` and `05`, taken before that second failure. Restoring a healthy check clears the logged flag so a later failure can be recorded again.

## Known gap, not fixed

A site whose salts changed before this code ever sealed a check cannot be told apart from a corrupt row. It gets no notice. An absent check is not treated as amnesia.

## Copy still unsigned

- Security keys changed. Stored AI provider keys cannot be read.
- Enter them again on Key custody.

## AC6

Corrupt-entry behavior is `tests/Unit/KeyAmnesiaTest.php` `test_corrupt_entry_stays_on_the_empty_path_without_the_salt_notice`. It is not a salt change, so it is not in this Playground run.

## Recapture at `1cbb7f9`

The first pack counted the salt change as a blocked call. `1cbb7f994a917a828413e35c3ca56232d415aee9` records it as an audit row, not a deny.

These four shots were retaken at that SHA. The black bar is `git rev-parse HEAD` of the mounted worktree. The other shots in this folder stay at `91c52e4`. The notice and check code did not change.

| File | What changed |
|---|---|
| `03-notice-after-auth-key.png` | Notice and link unchanged. Admin bar reads `0 blocked today`. Stored row still present. |
| `04-activity-first-load.png` | One row, `2026-12-29 08:06:58`. Decision cell is the plain sentence. No Deny badge and no "Blocked by HandL:" prefix. Plugin cell is a dash, not "unknown". Admin bar is `0 blocked today`. |
| `05-activity-second-load.png` | Same row on the second load. Replaced with `04` so the old Deny shot is not left next to the new one. Still 1 of 1. |
| `06-restored-notice-gone.png` | Original `AUTH_KEY` restored. Notice gone. `Stored key ••••52e4` still shown. Admin bar is `0 blocked today`. |

## Recapture at `37c4f24`

The reader special cases are gone. Head is `37c4f246fc2dd596d59ec8322f1afe0d7921857e`. The diff against main is two files: `includes/class-handl-aicac-key-custody.php` and `tests/Unit/KeyAmnesiaTest.php`. The row is a system event, the same shape as Dormant: `decision` `key_amnesia`, `channel` `key_custody`, `source` `system`, `plugin` empty, sentence in `summary`. Written only through `Policy::append_log_event()`.

Shots 03, 04 and 05 were retaken at that SHA. The black bar is `git rev-parse HEAD` of the mounted worktree. Shot 05 was replaced so the `1cbb7f9` sentence shot is not left beside the new token. Shot 06 and the earlier shots stay as they were. The notice and check code did not change.

The capture turned Activity logging on before the salt change. Logging is off by default, and `Policy::append_log_event()` stores nothing when it is off, the same as Dormant. That switch is not in the product PR. With logging left off, the Activity page showed 0 entries.

| File | What it shows now |
|---|---|
| `03-notice-after-auth-key.png` | Notice and link unchanged. Admin bar is `AI Access · 0 blocked today`. Stored row still present. Bar is `37c4f24`. |
| `04-activity-first-load.png` | One row, `2026-12-29 08:20:42`. Decision cell is the raw token `key_amnesia`. Plugin cell is `unknown`. No Deny badge and no "Blocked by HandL:" prefix. Admin bar is `0 blocked today`. The sentence is in `summary` and is not rendered. |
| `05-activity-second-load.png` | Same row, still 1 of 1. Replaced so the old sentence shot is not left beside this one. |

