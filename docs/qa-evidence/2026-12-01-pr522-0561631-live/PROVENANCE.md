# PR522 / #517 AICAC-PROMPTER live cross-test @ 0561631

- Exact SHA: `0561631f429301c8b18edc9f76343ba6832895f3`
- Deployed: live plugin dir at that SHA. The black bar is `git rev-parse HEAD` of that dir, not a painted claim.
- When: 2026-12-01 21:19–21:23 America/Chicago
- Site: `https://handl-sandbox/wp-admin/admin.php?page=handl-aicac-prompter`
- Actor: qa-admin (administrator), real wp-admin session
- Verdict: pass on AC1–AC6. No product defect found. Card stays In Progress for Frink Luna.

## Method

- Caller was a temporary plugin, `qa-prompter-fixture`, removed after the capture. Each fire was an authenticated admin-post that called `wp_remote_post` to `https://api.openai.com/v1/chat/completions` from that plugin file, so Attribution resolved the fixture, not AI Not.
- The request was short-circuited on `pre_http_request` after `http_request_args` (Prompter's observer is priority 11 on that filter). Nothing was sent to OpenAI.
- Stored mailer is SendGrid. A temporary `phpmailer_init` forced this capture's `wp_mail` onto MailHog `127.0.0.1:1025`, then was removed. The plugin still called its own alert path.
- The green line under the SHA bar is a test overlay, not product copy.
- Planted phrase `QA-SECRET-PHRASE-PROMPTER-522` was in the system instruction. It is absent from both options and from both alert bodies.
- Feature branch was not pushed. Plugin dir restored to `0b2e12a` plus the pre-existing welcome-back line.

## Acceptance

1. First governed call recorded a baseline. Changes 0. No alert.
2. Whitespace-only repeat kept the same hash, updated last-seen only, changes still 0, no alert.
3. A changed instruction recorded one change, coincided No, and sent one alert naming the plugin. Mail and stored option contain no instruction text.
4. A call with no system instruction stored hash `none`. The screen shows `0 days · none`. Change count went to 2. That change sent its own single alert.
5. Bumping the caller from 1.1.0 to 1.2.0 and sending a new instruction set coincided true. Screen shows Changes 3 and With version change Yes.
6. While off, a probe recorded nothing and sent nothing. Saving the untouched screen left both options absent, byte-identical.

Mail plain part: `mail-plain.txt`. MailHog id of the AC3 alert: `U7SivAdDv06aftX1qwVEaz57hrrl-LyTkIgOlUa92RM=@mailhog.mamppro`.
