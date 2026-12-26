# PR544 / #529 AICAC-DOORWAY exact-SHA pack @ 80116a4

Dev evidence for QA to verify. Not a QA verdict.

- Exact SHA: `80116a464bbae8ea08af776e5ab4321365c0e750`
- Branch: `database/529-doorway`, stacked on `database/510-prehistory` at `a17e0a4`
- When: 2026-12-26 ~00:40 America/Chicago
- Site: local Playground CLI, PHP 8.3.37 wasm, WordPress 7.2. The clean worktree at that SHA was mounted as `handl-ai-connector-access-control`. Not handl-sandbox (plugin dir there is still `0b2e12a`).
- Actor: Playground `admin`
- Simple menu hides unpinned tools, so Before AI Not was pinned from More tools before capture. That is a menu pin only.
- SHA mark: prehistory shots have a black bar prepended in `#wpbody-content` with `mounted SHA` plus the worktree HEAD. Site Health shots have the same SHA burned under the frame after capture.
- `wp_max_upload_size` was not filtered. Upload limits were real PHP ini values.

## Servers

| Run | Port | upload_max_filesize | post_max_size | Used for |
|-----|------|---------------------|---------------|----------|
| default | 9420 | 64M | 64M | AC1, AC2, AC5, AC6 |
| lowered | 9421 | 8M | 16M | AC3, AC4 |

Site Health Server panel is the proof of those ini values: `00-site-health-64m.png`, `00-site-health-8m.png`.

## Fixtures

Planted IP `203.0.113.10`–`.15`, query `token=abc`, browser UA `Chrome/120.0.0.0`. Combined lines otherwise match the unit fixture (GPTBot 3, ClaudeBot 2).

| File | Bytes | Role |
|------|-------|------|
| `access_log` | 812 | extensionless name |
| `access.log` | 812 | plain twin |
| `access.log.gz` | 319 | gzip twin |
| `oversize-10mb.log` | 10,489,875 | 10 MB upload against the 8 MB server |
| `bomb.log.gz` | 185,249 compressed / 54,526,000 uncompressed | gzip bomb |

## Acceptance

1. File input has no `accept` attribute (`input-file.txt`). The picker accepted the name `access_log` (`01b-access-log-chosen.png`). Upload parsed: GPTBot 3, ClaudeBot 2 (`02-access-log-parsed.png`).
2. Plain and gzip uploads produced the same counts: GPTBot 3, ClaudeBot 2, paths `/blog/hello` 2, `/wp-content/uploads/doc.pdf` 2, `/secret` 1 (`03-plain-counts.png`, `03-gzip-counts.png`, `03-gzip-vs-plain.png`).
3. On the 8 MB server the label is `Access log (combined format, up to 8 MB)`, not 50 (`04-8mb-label.png`).
4. A 10,489,875-byte upload on that server redirected to `prehistory_error=too_large` and showed `That file is larger than this site allows (8 MB). Upload a smaller file, or a gzipped log that fits under that limit.` The saved report stayed on screen (`04c-oversize-keeps-report.png`). Stored option after that reject is still `bytes_read=812`, `lines_matched=5` (`option-limit8.json`).
5. `bomb.log.gz` uploaded through the form. Notice: `The uploaded file was larger than 50 MB. Only the first 50 MB was read.` Option `truncated=true`, `bytes_read=52428800` (`05-gzip-bomb-truncated.png`, `option-bomb.json`).
6. Rendered pages and both stored options contain no `203.0.113`, no `token=abc`, and no `Chrome/120`. Path `/secret` is kept without the query.

## Tests on this SHA

- PrehistoryTest: 13 tests, 101 assertions, OK
- Full suite with `REPOS/AI_NOT_QA/vendor` linked: OK, 2104 tests, 12793 assertions
- Ralph's independent full-suite run on this head: OK, 2104 tests, 12793 assertions, ClockSweepGuard included
