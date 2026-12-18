# Changelog

## 1.1.0 (unreleased)

Log schema stays at version 1. New fields are additive; existing configurations keep working.

### Added
- Deep profiling: per-callback class, method, owner, inclusive and exclusive time, queries, DB time, memory, outbound HTTP and parent hook; AJAX and REST route callbacks; request targeting and per-request execution budgets.
- Database detail: component attribution, query category, duplicate counts and N+1 flags.
- Action Scheduler: one record per execution (duration, queue wait, status, DB, HTTP, memory, runner) and a read-only live queue section.
- Product loop metrics for archive, shortcode, related, upsell and AJAX loops.
- Integration matching by REST route, header value, IP range, trusted proxy and API key tail, with require rules and a confidence level.
- Browser metrics: third-party size and time, OS, back/forward-cache restores, per-segment sampling.
- Server snapshots: CPU breakdown, run queue, swap rates, disk, network, PHP-FPM, MySQL and Redis; retention and size limits.
- `wp wpo health`; report sections for callbacks, plugin cost, product loops, scheduled actions, integration endpoints, browser, memory and collector health; filters `--request-id`, `--min-duration`, `--callback`, `--action-hook`.
- `import-access-log.php --summarise-api`.

### Fixed
- Action Scheduler P95 could exceed the maximum: per-request sums were mixed with single-execution values.
- Integration concurrency combined all integrations.
- Database fingerprint mean and maximum were labelled P50 and P95.
- Expensive deep profiling suspended the whole hooks collector.
- A shop page used as the front page was classified as home.
- Report warning when an optimisation indicator had no maximum.
- `wp wpo config list` no longer prints header values, secrets or passwords.

### Changed
- Core Web Vitals groups below `reporting.rum_min_samples` (100) show "insufficient data" instead of a rating.
- Frames closed by an early exit are reported as exited, not incomplete.
- Unsampled requests with a high memory peak get a one-line record (`thresholds.high_memory_mb`, `sampling.memory_summary`).

## 1.0.0 (unreleased)

### Added
- MU plugin with time-boxed, sampled monitoring, disabled by default.
- Collectors for requests, plugin loading, lifecycle, hooks, database, HTTP, cache, errors, WooCommerce and cron; integration matching.
- Browser RUM and `wpo/v1/collect` endpoint.
- JSON Lines storage with rotation, retention, quota and disk limits; redaction.
- Reports, comparisons and recommendations; `wp wpo` commands; dashboard.
- `wpo_register_report_types` for custom report sections.
- Scripts for server metrics, access-log analysis, benchmarking and release builds.

### Fixed during development
- Report rows carry only their declared columns.
- Report memory no longer grows with log size; the default reservoir is 20,000 samples.
