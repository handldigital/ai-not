# PR527 / #521 AICAC-SIGNPOST live cross-test @ 689ece3 (retest)

- Exact SHA: `689ece3c14a7ccef3334d19487fb0b82ed8ffc57`
- Deployed: live plugin dir at that SHA. The black bar is `git rev-parse HEAD` of that dir, not a painted claim.
- When: 2026-12-04 22:10–22:20 America/Chicago
- Site: `https://handl-sandbox/wp-admin/admin.php?page=handl-aicac-signpost`
- Actor: qa-admin (administrator), real wp-admin session
- Verdict: pass on AC1–AC8. No product defect found. Card stays In Progress for Frink Luna / Krusty copy.

## Method

- Caller was a temporary plugin, `qa-signpost-fixture`, removed after the capture. Each fire was an authenticated admin-post from that plugin file so Attribution resolved the fixture.
- Every fire used a real `wp_remote_post` through `WP_Http` / cURL. No `pre_http_request` short-circuit. An `http_api_curl` hook set `CURLOPT_RESOLVE` for `api.openai.com`, `api.anthropic.com`, and `generativelanguage.googleapis.com` to `127.0.0.1:18765`, where a local stub returned provider-shaped JSON. `sslverify` off. Request URL hosts stayed the recognized provider hosts so Signpost's wiring ran.
- Wiring check: after baseline+reorder, `competitor.example.net` count rose by exactly 1 on one real `wp_remote_post` (`newhost`).
- Stored mailer is SendGrid. A temporary `phpmailer_init` forced this capture's `wp_mail` onto MailHog `127.0.0.1:1025`, then was removed.
- Captures are viewport shots. Admin bar and sidebar stay in frame. The only DOM change is the SHA bar. Notices are not hidden; scrolling to the census table is fine (#524).
- Planted strings `secret-page`, `secret-query`, `codename-reply-text`, and `PROMPT_TEXT_DO_NOT_STORE` are absent from the stored census and from the new-host alert.
- Feature branch was not pushed. Plugin dir restored to `0b2e12a` plus the welcome-back line after this pack.

## Acceptance

1. Off / no links: nothing recorded, nothing sent. Untouched save while off left both options absent, byte-identical.
2. First reply with links (`docs.example.com`, `help.example.org`) recorded as baseline Expected, no alert.
3. Same hostnames, different order and paths: counts up, no alert.
4. Adding `competitor.example.net`: exactly one alert naming the plugin and the hostname. Path/query/reply text absent. Count delta +1 on the real HTTP path.
5. Own-site links (including www) counted as Your site, no alert.
6. OpenAI, Anthropic, and Gemini shapes each recorded a host. Streamed and broken bodies skipped.
7. Stored option holds hostnames, counts, and timestamps only.
8. `readme.txt` untouched vs `0b2e12a`.

Mail plain part: `mail-plain.txt`. MailHog id of the AC4 alert: see `mail-id.txt`.
