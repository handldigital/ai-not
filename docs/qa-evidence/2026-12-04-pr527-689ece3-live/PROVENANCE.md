# PR527 / #521 AICAC-SIGNPOST live cross-test @ 689ece3

- Exact SHA: `689ece3c14a7ccef3334d19487fb0b82ed8ffc57`
- Deployed: live plugin dir at that SHA. The black bar is `git rev-parse HEAD` of that dir, not a painted claim.
- When: 2026-12-04 21:47–21:50 America/Chicago
- Site: `https://handl-sandbox/wp-admin/admin.php?page=handl-aicac-signpost`
- Actor: qa-admin (administrator), real wp-admin session
- Verdict: pass on AC1–AC8. No product defect found. Card stays In Progress for Frink Luna / Krusty copy.

## Method

- Caller was a temporary plugin, `qa-signpost-fixture`, removed after the capture. Each fire was an authenticated admin-post from that plugin file so Attribution resolved the fixture.
- Signpost observes on the response path (`http_api_debug` / `http_response`). A `pre_http_request` short-circuit skips those hooks in this WordPress build, so the fixture invoked Signpost's response hooks with provider-shaped bodies (same path the unit tests use) while still resolving Attribution from the fixture file.
- Stored mailer is SendGrid. A temporary `phpmailer_init` forced this capture's `wp_mail` onto MailHog `127.0.0.1:1025`, then was removed.
- Stacked admin notices push the table below the fold on the live site (#524). Captures hide those notices so the census table is readable. The green line under the SHA bar is a test overlay, not product copy.
- Planted strings `secret-page`, `secret-query`, `codename-reply-text`, and `PROMPT_TEXT_DO_NOT_STORE` are absent from the stored census and from the new-host alert.
- Feature branch was not pushed. Plugin dir restored to `0b2e12a` plus the pre-existing welcome-back line after this pack.

## Acceptance

1. Off / no links: nothing recorded, nothing sent. Untouched save while off left both options absent, byte-identical.
2. First reply with links (`docs.example.com`, `help.example.org`) recorded as baseline Expected, no alert.
3. Same hostnames, different order and paths: counts up, no alert.
4. Adding `competitor.example.net`: exactly one alert naming the plugin and that hostname. Path/query/reply text absent.
5. Own-site links (including www) counted as Your site, no alert.
6. OpenAI, Anthropic, and Gemini shapes each recorded a host. Streamed and broken bodies skipped.
7. Stored option holds hostnames, counts, and timestamps only.
8. `readme.txt` untouched vs main.

Mail plain part: `mail-plain.txt`. MailHog id of the AC4 alert: see `mail-id.txt`.
