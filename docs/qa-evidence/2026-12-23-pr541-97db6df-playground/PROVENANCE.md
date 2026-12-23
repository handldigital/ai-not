# PR541 (issue 540) exact-SHA pack

- Branch head: 97db6dfd762d5604ffd7df0b090d931362595319
- Baseline: main 624ac5a
- WordPress 7.2 Playground, Chrome, 1440x900, SHA bar added under each capture.
- Sample data seeded by code (Demo_Mode::seed); states switched by the QA-only state.php mu-plugin.
- main-N and pr-N are the same state. Widget and admin bar text is in main.json and pr.json.

| State | File suffix |
|---|---|
| Demo, logging off, setup unfinished (widget, Activity) | 1, 2 |
| Sample data removed | 3 |
| Real denies, setup unfinished | 4 |
| Real denies, setup finished, logging on / off (identical text to main) | 5, 6 |
| Demo, logging off, setup finished | 7 |
| Demo, logging on | 8 |
| Demo, logging on, plus one real deny | 9 |
| Quick setup dismissed (no setup label) | 10 |
