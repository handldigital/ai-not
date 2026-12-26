# PR545 / #515 Vault: exact-SHA pack

Dev evidence for QA to verify. Not a QA verdict.

- Exact SHA: `30ea8a50534c2fc60c25afc98e1f9e7e49df13ae`
- PR: https://github.com/handldigital/ai-not/pull/545
- When: 2026-12-26 00:46 America/Chicago
- Site: local Playground CLI, PHP 8.3, WordPress latest, this SHA mounted as `handl-ai-connector-access-control`. Not handl-sandbox. The live plugin checkout was not touched.
- The black bar is `git rev-parse HEAD` of the mounted worktree.

## What each file shows

| File | Proof |
|---|---|
| `05-raw-option-grep.png` and `grep.txt` | Raw `handl_aicac_recent_calls` from the options table, not `get_option`. `secret_in_raw_option=no`. The field is a `secretbox` envelope. Decision `deny` and token counts are still in the row. |
| `01-activity-toggle-on.png` | Toggle on. Activity renders. Opened preview shows `VAULT-SECRET-PROMPT-do-not-leak-9f3c`. No fatal. |
| `02-settings-row.png` | Protections row: "Seal saved prompts", the checkbox on, and the salt-rotation warning. |
| `03-activity-toggle-off.png` | Toggle off, salts unchanged. The same old row still reads as the original prompt. |
| `04-activity-salt-change.png` | Salts changed. Preview shows `Sealed`. Decision stays Deny. Page renders. No fatal. |

Close-ups of the preview cell are the `*-prompt.png` files.

## Method

One row was inserted with the toggle on, so the first write went through `add_option`. The grep reads the options table directly.

Salt change: an evidence-only mu-plugin, not in this PR, filters WordPress's `salt` hook. That is the value `wp_salt()` returns to Vault. Auth cookies died on the change, which is what a real salt rotation does. The shot is after logging in again. Vault has no test hook on this path.

Activity shots add one capture style so the preview cell is wide enough to read. The settings shot does not. No product CSS was edited.

## Copy still unsigned

- Seal saved prompts
- Encrypt prompts saved in the activity log
- Changing the security keys on this site makes older sealed prompts unreadable. People change those keys after a hack, which is when you need this log.
- Placeholder: Sealed
