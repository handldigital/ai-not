# PR535 / #532 Front-Door live cross-test

- Exact SHA: `cd3cffa4c42af443992fcc53e470b0d3ee54b676`
- Deployed: live plugin dir `git rev-parse HEAD` (SHA bar on every capture)
- When: 2026-12-13 America/Chicago
- Site: https://handl-sandbox/
- Method: Add New AJAX `activate-plugin` (name+slug+plugin) then next admin page; Plugins-row Settings; bulk activate; `wp plugin activate`; configured reactivation
- Verdict: PASS on ajax-arm, wizard land, Settings link, bulk no-redirect, CLI no-flag, policy byte-identical, configured Dashboard land
- Restore: plugin dir back to `0b2e12a` + welcome-back arity `, 0`

## Blank Playground wizard viewport

Added 2026-12-13 23:36 America/Chicago. Not part of the live cross-test above.

- Build: clean worktree `kent/532-front-door` at `cd3cffa4c42af443992fcc53e470b0d3ee54b676`, mounted as `handl-ai-connector-access-control` and activated by Playground `activatePlugin`.
- Site: local Playground CLI 3.1.68, PHP 8.2, WordPress latest. Blank site. Not handl-sandbox.
- Landed on `/wp-admin/admin.php?page=handl-aicac&handl_aicac_onboard=1`.
- Capture `08-blank-playground-wizard-viewport.png` is the untouched first viewport, 1440x900, scroll 0. No SHA bar. No click after landing.
- "Quick setup" heading top: 301px. Step 1 of 4 and "1. How do you want to start?" are in that viewport.
- Above it, in the content area: H1 "HandL AI Access"; notice "Preview with sample data" (unseeded demo CTA, not "Showing sample data"); screen header "Dashboard" and Find a setting.
- Not on this page: "new plugins need an AI access decision", "Enforcement was off", PHP notices.
