# PR526 / #510 AICAC-PREHISTORY live cross-test @ a17e0a4

- Exact SHA: `a17e0a4e14ff7bc02bd6efc552f3379ed05f582d`
- Deployed: live plugin dir at that SHA. The black bar is `git rev-parse HEAD` of that dir, not a painted claim.
- When: 2026-12-04 21:25–21:37 America/Chicago
- Site: `https://handl-sandbox/wp-admin/admin.php?page=handl-aicac-prehistory`
- Actor: qa-admin (administrator), real wp-admin session
- Verdict: PASS on AC1–AC5. No product defect. Card stays In Progress.

## Method

- Combined log uploaded through the Build report form. Planted IP `203.0.113.55` and query `secret_query=DO_NOT_STORE_Q7f3`. One non-crawler line used a normal browser UA.
- Binary, empty, and garbage files were also uploaded through that form.
- The 50 MB cap was not reachable through the form on this sandbox. Apache PHP `upload_max_filesize` is 48M. The cap path is `Prehistory::parse_file`, which the upload handler calls after a file lands. A local 51,477,377-byte file was parsed with that method, the summary was saved, and the real screen was captured. Result: `truncated=yes`, `bytes_read=52428800`, notice text present.
- A GET of the screen left the stored option byte-identical (sha256 `a9473f13a495` of the JSON). There is no separate settings save on this screen.
- Other plugins' admin notices overlap this screen on the live site. That is already filed as #524. PNG 03 hides those notices so the feature is readable. PNG 02 and 05 still show the overlap. HTML was not published; the option file is the stored summary.
- Feature branch was not pushed. Plugin dir restored to `0b2e12a` plus the pre-existing welcome-back line after this pack. The test option was deleted.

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
- `?`
