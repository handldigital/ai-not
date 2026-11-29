# PR520 / #514 AICAC-PHRASEBOOK evidence @ d95c0f0

- Exact SHA: `d95c0f058d667f00065705c0c35e84d712f95695`
- Method: In-memory PHPUnit bootstrap at force-asserted worktree SHA d95c0f0 (REPOS/ai-not-514-phrasebook); Phrasebook::apply_to_event + maybe_alert + render_page; Playwright local serve. Harness evidence, not live WordPress. Sandbox apache/mysql57/mailhog left disabled; no daemon start and no live plugin checkout.
- Email fixture: `haktan+aicac-phrasebook@handldigital.com` (captured by the wp_mail stub; not sent)
- Label: harness evidence, not live QA.
- Artifacts: `01-empty-inert.png`, `02-warn-label-only.png`, `03-deny-and-miss.png`, `04-plugin-override.png`, `05-tripwire-coexist.png`
