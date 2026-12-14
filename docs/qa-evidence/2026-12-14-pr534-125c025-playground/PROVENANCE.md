# PR534 AC4 captures

Verdict: the two Playground runs show sample rows and no PHP notices. This pack is the AC4 captures only. It is not a full QA pass of #533.

- When: 2026-12-14 05:04–05:08 UTC
- Blueprint head: `125c025` on `feature/aicac-533-shop-window`
- Captures are untouched. No SHA bar was drawn on them. Playground has no plugin SHA bar.

## Published 1.7.0

- URL: https://playground.wordpress.net/?blueprint-url=https%3A%2F%2Fraw.githubusercontent.com%2Fhandldigital%2Fai-not%2Ffeature%2Faicac-533-shop-window%2Fwordpress-org%2Fassets%2Fblueprints%2Fblueprint.json
- Landed on `admin.php?page=handl-aicac`, logged in as admin.
- Dashboard text includes `sample-seo-writer` (2 calls) and `sample-chat-widget` (7 calls). That table is below the first viewport. The landing image is the first viewport.
- Activity: "Showing 9 of 9 entries." Rows are `sample-chat-widget/sample-chat-widget.php` and `sample-seo-writer/sample-seo-writer.php`.
- 1.7.0 does not print the seeded `plugin_name`. It prints the file path. The path is the sample marker on this build.
- Console: one Playground warning, `Loaded WordPress version (7.2) differs from requested version (latest)`. No PHP Notice, Warning, or Fatal in the console or the page text.

## Main zip

- Zip of `origin/main` `624ac5a`. SHA-256 `f4dc2fcc4c78e51deec7992f3859bed5cbf95cab95787e151678c0c57394f444`.
- Same `runPHP` seed as the PR blueprint. Installed by mounting that zip's tree and activating it in local Playground CLI at `http://127.0.0.1:9411`. Not the public playground.wordpress.net host.
- Dashboard banner: "Showing sample data". Spend table lists `demo-seo-writer` (2) and `demo-chat-widget` (7).
- Activity: "Showing sample data" and "Showing 9 of 9 entries" of `demo-chat-widget` / `demo-seo-writer`.
- Getting started also says "No plugin has used AI yet." The sample banner and the 9 Activity rows are still on the page.
- No PHP Notice, Warning, or Fatal in the console or the page text.

## Files

- `01-published-landing.png` — first viewport of the published Dashboard
- `01-published-landing-playground.png` — same, with the Playground chrome
- `02-published-activity.png` — published Activity, 9 sample rows
- `03-main-landing.png` — main-zip Dashboard, sample banner
- `04-main-activity.png` — main-zip Activity, 9 demo rows
- `published-console.txt`, `main-console.txt` — browser console
- `*-landing.txt`, `*-activity.txt` — page text, including the tables below the fold
