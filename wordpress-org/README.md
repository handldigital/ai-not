# WordPress.org plugin directory assets

These files are **not** shipped inside the plugin ZIP. Commit them to the plugin SVN `assets/` directory (sibling to `trunk/` and `tags/`):

- `banner-772x250.png`
- `banner-1544x500.png`
- `screenshot-1.png` … `screenshot-5.png`
- `blueprints/blueprint.json` — Live Preview / Playground setup (login, install+activate this plugin, complete onboarding, dismiss the getting-started checklist, enable logging, seed sample Activity, land on the Activity screen)

Icons (`icon-128x128.png`, `icon-256x256.png`) live in the SVN `assets/` folder only; copies for the admin UI are under `assets/` in the plugin tree.

## Deploying the Live Preview blueprint (owner, ~5 minutes)

Do this after the Shop-Window PR that updates `wordpress-org/assets/blueprints/blueprint.json` has merged. Needs the WordPress.org committer account for `handl-ai-connector-access-control`.

1. Check out SVN assets (or update an existing checkout):

   ```bash
   svn checkout https://plugins.svn.wordpress.org/handl-ai-connector-access-control/assets \
     /tmp/aicac-wporg-assets --depth immediates
   cd /tmp/aicac-wporg-assets
   svn update blueprints --set-depth infinity
   ```

2. Copy the merged file from this repo:

   ```bash
   mkdir -p blueprints
   cp /path/to/ai-not/wordpress-org/assets/blueprints/blueprint.json blueprints/blueprint.json
   ```

3. Add and commit:

   ```bash
   svn add blueprints blueprints/blueprint.json --force
   svn status
   svn commit -m "Add Live Preview blueprint (Shop-Window)."
   ```

4. Confirm the public asset URL returns JSON (not 404):

   `https://ps.w.org/handl-ai-connector-access-control/assets/blueprints/blueprint.json`

5. On WordPress.org → the plugin → Advanced → Preview: open the link while still in **Test**, load Playground once, confirm the first viewport shows at least three sample Activity rows with mixed Allow / Deny / Observe badges (and View preview text starts with Sample: on 1.7.0).

6. Switch Preview from **Test** to **public**. The directory page should then show Live Preview and the plugin API `preview_link` should be non-empty.

The blueprint always installs the **published** wordpress.org build (today 1.7.0). When that build has `\HandL\AICAC\Demo_Mode`, it calls `Demo_Mode::seed()`. On 1.7.0 (no Demo Mode) it writes labeled sample rows into `handl_aicac_recent_calls`, which that build already reads. No plugin PHP changes are required for the preview path.

After copying, commit from the SVN checkout and push. Banners, screenshots, and the blueprint can appear on wordpress.org before the next plugin release.
