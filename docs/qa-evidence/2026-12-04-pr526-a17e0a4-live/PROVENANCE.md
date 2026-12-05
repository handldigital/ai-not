# PR526 / #510 AICAC-PREHISTORY live cross-test @ a17e0a4

- Exact SHA: `a17e0a4e14ff7bc02bd6efc552f3379ed05f582d`
- Deployed: live plugin dir at that SHA. The black bar is `git rev-parse HEAD` of that dir, not a painted claim.
- When: 2026-12-04 21:25–21:37 America/Chicago, retake of shots 02, 03, and 05 at 21:55–22:05.
- Site: `https://handl-sandbox/wp-admin/admin.php?page=handl-aicac-prehistory`
- Actor: qa-admin (administrator), real wp-admin session
- Verdict: PASS on AC1–AC5. No product defect. Card stays In Progress.

## Method

- Combined log uploaded through the Build report form. Planted IP `203.0.113.55` and query `secret_query=DO_NOT_STORE_Q7f3`. One non-crawler line used a normal browser UA.
- Binary, empty, and garbage files were also uploaded through that form.
- The 50 MB cap was not reachable through the form on this sandbox. Apache PHP `upload_max_filesize` is 48M. The cap path is `Prehistory::parse_file`, which the upload handler calls after a file lands. A local 53,477,377-byte file was parsed with that method, the summary was saved, and the real screen was captured. Result: `truncated=yes`, `bytes_read=52428800`, notice text present. Retake parse of the same file: `truncated=yes`, `bytes_read=52428800`, `lines_matched=3`.
- A GET of the screen left the stored option byte-identical (sha256 `a9473f13a495` of the JSON). There is no separate settings save on this screen.
- Feature branch was not pushed. Plugin dir restored to `0b2e12a` plus the pre-existing welcome-back line after this pack. The test option was deleted.

## Retake of 02, 03, and 05

The first PNGs for these three shots were not the page a user sees. They are replaced.

- Viewport is 1440×1600. The screenshot is the browser viewport, not a `.wrap` crop.
- The only DOM addition is the black SHA bar, prepended in `#wpbody-content`. Its text is `deployed SHA a17e0a4e14ff7bc02bd6efc552f3379ed05f582d`.
- Admin bar and sidebar are in the frame. Notices were not hidden, restyled, or removed. Other plugins' notices sit above this screen. That stack is #524, not a Prehistory defect.
- 02: fixture uploaded through Build report. Saved report is on screen: headline, GPTBot 2, ClaudeBot 1, paths `/pricing`, `/blog/post`, `/docs`.
- 05: binary file uploaded through the same form. Helper text "That file does not look like a text access log" is on screen. The saved report is still there. Option after that upload was still `bytes_read=752`, `lines_matched=3`, not truncated.
- 03: after `parse_file` plus `save_summary` of the oversized file, the real admin page shows "The uploaded file was larger than 50 MB. Only the first 50 MB was read." Notices above it were left in place.

## Acceptance

1. Fixture parse: 4 lines scanned, 3 matched. GPTBot 2 hits, ClaudeBot 1 hit. Range Mar 3, 2026 to Mar 5, 2026. Top paths `/pricing`, `/blog/post`, `/docs`. The non-crawler `/home` line is absent.
2. Oversized file: first 50 MB read, notice shown. See method note above.
3. Stored option and rendered report contain no planted IP and no query string. Paths only.
4. Delete saved report removes the option. Screen returns to "No before-install report yet."
5. Empty file and non-log text show the helper. Binary upload shows "That file does not look like a text access log." A rejected upload does not wipe an existing summary.

## Grep

Planted strings absent from `option-fixture.json` and from the parsed report HTML:

- `203.0.113.55`
- `198.51.100.9`
- `203.0.113.77`
- `DO_NOT_STORE_Q7f3`
- `secret_query`

The `?` in rendered HTML is from other admin URLs, not from the planted query. The stored option has no `?`.
