# PR523 / #519 AICAC-TOOLBELT live cross-test @ 7000805

- Exact SHA: `700080519abb5a684debe1d56c601528516d7e38`
- Deployed: live plugin dir at that SHA. The black bar is `git rev-parse HEAD` of that dir, not a painted claim.
- When: 2026-12-01 21:40–21:50 America/Chicago
- Site: `https://handl-sandbox/wp-admin/admin.php?page=handl-aicac-toolbelt`
- Actor: qa-admin (administrator), real wp-admin session
- Verdict: pass on AC1–AC7. No product defect found. Card stays In Progress for Frink Luna.

## Method

- Caller was a temporary plugin, `qa-toolbelt-fixture`, removed after the capture. Each fire was an authenticated admin-post that called `wp_remote_post` to OpenAI/Anthropic/Gemini endpoints from that plugin file, so Attribution resolved the fixture.
- The request was short-circuited on `pre_http_request` after Toolbelt's `http_request_args` observer (priority 13). Nothing was sent to a provider.
- Stored mailer is SendGrid. A temporary `phpmailer_init` forced this capture's `wp_mail` onto MailHog `127.0.0.1:1025`, then was removed.
- The green line under the SHA bar is a test overlay, not product copy.
- Planted strings `SECRET_SCHEMA_DO_NOT_STORE` and `PROMPT_TEXT_DO_NOT_STORE` are absent from the stored census and from the new-tool alert.
- Feature branch was not pushed. Plugin dir restored to `0b2e12a` plus the pre-existing welcome-back line after this pack.

## Acceptance

1. Off / no tool list: nothing recorded, nothing sent.
2. First tool list (`search_posts`, `list_pages`) recorded as baseline with no alert.
3. Same names reordered: no alert.
4. Adding `update_order`: exactly one New tool alert naming the plugin and that tool. Description/prompt absent.
5. OpenAI, Anthropic, and Gemini shapes each recorded a name. Broken body skipped.
6. Stored option holds names and timestamps only.
7. Untouched save while off left both options absent, byte-identical. `readme.txt` untouched vs main.

Mail plain part: `mail-plain.txt`. MailHog id of the AC4 alert: `LvAvv5b9_xgMlkC5QzgbcsI85oYWznD6YGboKSZN6Ps=@mailhog.mamppro`.
