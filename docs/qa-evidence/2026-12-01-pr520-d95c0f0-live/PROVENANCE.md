# PR520 / #514 AICAC-PHRASEBOOK live cross-test @ d95c0f0

- Exact SHA: `d95c0f058d667f00065705c0c35e84d712f95695`
- Deployed: live plugin dir at that SHA. The black bar is `git rev-parse HEAD` of that dir, not a painted claim.
- When: 2026-12-01 21:23–21:40 America/Chicago
- Site: `https://handl-sandbox/wp-admin/admin.php?page=handl-aicac-phrasebook`
- Actor: qa-admin (administrator), real wp-admin session
- Verdict: pass on AC1–AC5. No product defect found. Card stays In Progress for Frink Luna.

## Method

- Caller was a temporary plugin, `qa-phrasebook-fixture`, removed after the capture. Each fire was an authenticated admin-post that built a WordPress AI Client textgen prompt and ran `wp_ai_client_prevent_prompt`, so Attribution resolved the fixture, not AI Not.
- Provider HTTP was short-circuited on `pre_http_request` after Policy screened the prompt. Nothing was sent to a model provider.
- Stored mailer is SendGrid. A temporary `phpmailer_init` forced this capture's `wp_mail` onto MailHog `127.0.0.1:1025`, then was removed.
- The green line under the SHA bar is a test overlay, not product copy.
- Planted term `Project Nimbus` and Tripwire secret `QA-TW-514-NOT-REAL-SECRET-VALUE` are absent from alert bodies. Alerts name label `Launch codename` and count only.
- Feature branch was not pushed. Plugin dir restored to `0b2e12a` plus the pre-existing welcome-back line after this pack.

## Acceptance

1. Empty list: probe sent no Phrasebook alert. Option absent.
2. Warn match: one Confidential term alert naming Launch codename (1). Term and request sentence absent.
3. Deny match: Confidential term alert. Miss probe added no second Phrasebook alert.
4. Per-plugin override Deny on the fixture while site Warn: Confidential term alert on the fixture call.
5. Tripwire + Phrasebook on the same request: one Site secret alert and one Confidential term alert. Secret and term absent from both bodies.
6. Untouched save of the empty screen wrote `{"mode":"warn","terms":[]}`. A second untouched save left that option byte-identical. `readme.txt` untouched vs main.

Mail plain part: `mail-plain.txt`. MailHog id of the AC2 alert: `mX3yGBH9gIF5YUGxbCbW3vjL0TN_ECdATADhtUYDnLQ=@mailhog.mamppro`.
