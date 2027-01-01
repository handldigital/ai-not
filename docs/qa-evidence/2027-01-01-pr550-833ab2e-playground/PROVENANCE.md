# PR550 / #500 Underpass: exact-SHA pack

Dev evidence for QA to verify. Not a QA verdict.

- Exact SHA: `833ab2eae17375a81a462cafbd23b81706971053`
- PR: https://github.com/handldigital/ai-not/pull/550
- When: 2027-01-01
- Site: local Playground CLI 3.1.68, PHP 8.3, WordPress 7.2, one worker. This SHA mounted as `handl-ai-connector-access-control`. Not handl-sandbox.
- Actor: Playground `admin`
- UI mode: Full menu, so Backup provider is reachable. Onboarding marked complete. Demo Mode was not seeded.
- SHA mark: black bar is `git rev-parse HEAD` of the mounted worktree. Viewport 1440x936. The bar is 36px.

## What each file shows

| File | Proof |
|---|---|
| `01-settings-off.png` | Fresh site. Toggle off. "No backup is set." "Off unless you turn this on." |
| `02-settings-after-untouched-save.png` | Save clicked with nothing changed. Still off. |
| `grep-before.txt`, `grep-after.txt` | Raw `handl_aicac_underpass` row from the options table, not `get_option`. Both `ABSENT`. |
| `03-activity-failover-one-row.png` | Circuit open on openai. One call. One activity row, provider mistral, badge "Sent to backup". Showing 1 of 1. |
| `04-activity-direct-call-no-badge.png` | A later call whose provider was already mistral. Two rows, both mistral. Badge only on `2027-01-01 08:51:19`. The `08:51:22` row has no badge. |
| `05-activity-residency-deny.png` | Backup anthropic, region EU, openai open. One deny. "Blocked by HandL: provider region filter (Listed for the European Union)." |
| `06-receipt-lookup.png` | Same deny. Lookup finds `AICAC-D3PJ-CV6V`. |
| `07-activity-healthy-no-failover.png` | Circuit closed, Underpass on. One row, provider openai, no badge. |

## Method

The call is `apply_filters( 'wp_ai_client_prevent_prompt', false, clone $builder )` after `using_provider()`. That is the gate WordPress runs before a generate call. The filter argument is a clone, which is what core passes.

WordPress 7.2 stores the provider on the parent builder's model resolver. Prompt snapshot cannot see that private parent property, so this SHA reads it inside Underpass. Without that read, the live call never failed over.

Policy's own activity row still does not record the provider on 7.2. For the direct call and the healthy call, the evidence probe wrote the requested provider onto that allow row so the table shows the call that was made. It did not set `underpass`. The failover row and the residency deny row were written by Underpass. `fire-failover.json` has `stamped_provider: false`. `fire-direct.json` and `fire-healthy.json` have `stamped_provider: true`.

The probe is evidence-only. It is not in the PR.

## Copy

Still unsigned. No new strings in this fix.
