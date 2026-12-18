# Known limitations

## Visibility
- Time before the MU plugin loads appears only as `pre_bootstrap_ms`. PHP-FPM queue time is not included.
- Full-page cache hits never reach PHP.
- Direct cURL or SDK HTTP calls are not seen.
- Plugin load times are intervals, not exclusive CPU time. Plugins loaded before the loader are not timed.
- Hook timings include every callback on the hook.
- Without SAVEQUERIES there is no query time. Earlier queries are unobserved.
- Action Scheduler action names are known only after execution.
- INP, long tasks and device memory are not available in all browsers.
- Sampled results are estimates.

## Code
- Not every hook callback has its own `try/catch` (HTTP, WooCommerce, cron and plugin-load markers among them). An error there would surface in the request.
- Until `wpo_state` exists (before the first enable or disable), reading it may cost one query per request on sites without a persistent object cache. This is from code reading, not measured.
- `thresholds.slow_http_ms` has no effect. `monitoring.duration_hours` does not set the CLI default.
- The dashboard does not offer deep or query-detail sampling.

## Verification
- Not tested on production or on the production stack. See [compatibility.md](compatibility.md) and [testing-checklist.md](testing-checklist.md).
- The Odoo signature is unverified.

## 1.1
- Callbacks at priority `PHP_INT_MIN` or `PHP_INT_MAX`, and callbacks added to a running hook at a later priority, are not deep-timed.
- Queries before the MU plugin loads are untimed.
- WP-CLI Action Scheduler runners are observed only with `monitoring.monitor_cli`.
- Queue wait is measured from the scheduled date. Attempt counts come only from the live queue section.
- Price and stock work is visible only through loop segments and deep profiling.
- Request-a-quote and payment flows were not tested.
- The Woostify child theme was not available for testing.
- Real Odoo matching criteria are unknown: no production access log was available.
- PHP-FPM status and Redis collection were not tested against live services.
- Server correlation and event co-occurrence show association, not cause.
