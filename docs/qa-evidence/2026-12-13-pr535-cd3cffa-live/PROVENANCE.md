# PR535 / #532 Front-Door live cross-test

- Exact SHA: `cd3cffa4c42af443992fcc53e470b0d3ee54b676`
- Deployed: live plugin dir `git rev-parse HEAD` (SHA bar on every capture)
- When: 2026-12-13 America/Chicago
- Site: https://handl-sandbox/
- Method: Add New AJAX `activate-plugin` (name+slug+plugin) then next admin page; Plugins-row Settings; bulk activate; `wp plugin activate`; configured reactivation
- Verdict: PASS on ajax-arm, wizard land, Settings link, bulk no-redirect, CLI no-flag, policy byte-identical, configured Dashboard land
- Restore: plugin dir back to `0b2e12a` + welcome-back arity `, 0`
