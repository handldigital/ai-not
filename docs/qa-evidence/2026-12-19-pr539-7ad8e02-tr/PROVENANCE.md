# PR539 / #343 tr_TR admin menu

- Exact SHA: `7ad8e022072c8bc23a2c55a4f3a6fa79f57baf57`
- PR: https://github.com/handldigital/ai-not/pull/539
- When: 2026-12-19 23:51 America/Chicago
- Site: https://handl-sandbox/wp-admin/admin.php?page=handl-aicac
- Actor: qa-admin, real wp-admin session
- Viewport: 1440x1100

## Method

Same pipeline as the sandbox proof. No `load_plugin_textdomain`. WP 7.2 does not load Domain Path on its own, so the committed `.mo` was installed the way a language pack installs: `wp-content/languages/plugins/handl-ai-connector-access-control-tr_TR.mo`.

Core `tr_TR` was installed so the admin locale could switch. qa-admin locale was set to `tr_TR` for the shot. The live plugin dir was checked out to `7ad8e02` for the shot only. The black bar is `git rev-parse HEAD` of that dir, not a painted claim.

## What the shot shows

`01-tr-admin-menu.png` is the plugin Dashboard. The menu reads AI Erişim Denetimi, Pano, Kurallar, Korumalar, Etkinlik, İçgörüler, Politika Araçları, Uyarılar ve Ayarlar. The screen title is HandL AI Erişimi. Core menus are also Turkish because the user locale is tr_TR.

English notices on that page are strings not in the 38-string demo catalog. They are not a translation failure.

## Restored

- Plugin dir back to `0b2e12a64ae453532c56aa7905adfbaf9b26771f` plus the pre-existing welcome-back `, 0` line. File hash matched the pre-shot copy.
- qa-admin locale cleared. Core `tr_TR` uninstalled. Language-pack `.mo` removed. Temporary mu-plugins removed. Site `WPLANG` was empty before and after.
