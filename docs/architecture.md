# Architecture

WP Performance Observability is a must-use plugin. It observes; it never changes what WordPress, WooCommerce, the theme or other plugins do. Everything in this document is in service of three rules from the brief: production safety first, monitoring only, minimal overhead.

## Components

```
wp-content/mu-plugins/
├── wp-performance-observability.php          Root loader (timing reference, emergency disable, fail-open require)
└── wp-performance-observability/
    ├── bootstrap.php                          Autoloader, constants, Plugin::boot()
    ├── config/defaults.php                    Every setting with its default
    ├── config/sample-production-config.php    Commented WPO_CONFIG example
    ├── assets/js/wpo-rum.js                   Browser RUM (no dependencies, no CDN)
    ├── assets/css/admin.css                   Dashboard styles (own screen only)
    └── src/
        ├── Core/          Plugin, Config, State, RequestContext, Services, CollectorRegistry, Manager, Clock
        ├── Sampling/      RequestClassifier, Sampler
        ├── Profilers/     BoundaryTracker, LifecycleProfiler, PluginLoadProfiler, HookProfiler
        ├── Collectors/    Request, Database, Http, Cache, Error (+ AbstractCollector)
        ├── Integrations/  WooCommerceCollector, CronCollector, IntegrationRegistry, RouteIntegration
        ├── Storage/       PathGuard, StorageManager, JsonlWriter
        ├── Logging/       Logger (buffer, header, redaction, single flush)
        ├── Security/      Redactor, RateLimiter
        ├── Support/       RouteNormaliser, Device, PageType, SqlFingerprint, Ownership, Json, Autoloader
        ├── Frontend/      RumInjector
        ├── Rest/          CollectEndpoint, RumValidator, RumIngestor
        ├── Reporting/     LogReader, Filter, Dataset, Distribution, ReportBuilder, RootCause,
        │                  OptimisationAnalyser, Comparison, Renderers/Renderer
        ├── CLI/           Commands (wp wpo …)
        └── Admin/         Dashboard (Tools > Performance Observability)
```

## Layers

1. **Loader.** It records `hrtime`, wall time, memory, query count, `getrusage()` and the included-file count before anything else. Then it checks the emergency switches and requires the bootstrap inside `try/catch`. A failure is written once to the PHP error log and the site carries on.
2. **Decision.** `Plugin::init()` loads the configuration (defaults, then `WPO_CONFIG`, then runtime state) and the autoloaded `wpo_state` option. It evaluates the emergency flag and window expiry. If monitoring is not active, only the management surfaces (WP-CLI, dashboard, REST route that answers `410`) are registered. Nothing else is hooked.
3. **Classification and sampling.** `RequestClassifier` sorts the request into a class (frontend, wc_ajax, ajax, rest, wc_rest, wc_store_api, cron, action_scheduler, admin, login, xmlrpc, cli, other). It normalises the route without query strings. `Sampler` makes one random decision per request from the class rate. The outcome is `summary` (default), `full`, or `forced` (valid HMAC token).
4. **Collection.** Only `full` and `forced` requests start collectors. Profilers use boundary markers: callbacks at `PHP_INT_MIN` and `PHP_INT_MAX` on selected hooks. They never wrap or replace other callbacks. Each collector runs inside `try/catch` with a time budget. A collector that throws or overruns is suspended for `limits.suspend_seconds`.
5. **Finalisation.** It runs at `shutdown` (`PHP_INT_MAX`), or from `wp_php_error_message` when WordPress handles a fatal error. Collectors return a summary block and optional per-stream records. The logger merges the request header into each record, redacts it, caps its size and writes all records in one flush.
6. **Storage.** JSONL files go to one directory per stream with daily file names and size-based parts. Writes are append-only with `flock` (bounded wait). The directory is outside the web root. Quotas, retention and free-disk checks run at most every `storage.maintenance_interval` seconds.
7. **Browser RUM.** On sampled page views the deferred script measures Core Web Vitals and navigation timing. It sends one beacon to `/wp-json/wpo/v1/collect`. The endpoint validates, rate limits, deduplicates and writes to the `browser-rum` stream.
8. **Reporting.** Reports are built offline from the logs, by WP-CLI or the dashboard. They never run on the frontend. They use weighted statistics (weight = 1 / sample rate) and bounded reservoirs.

## Design decisions

| Decision | Reason |
| --- | --- |
| MU plugin, not a regular plugin | Loads before regular plugins, so plugin load times can be measured. It cannot be deactivated by accident from the plugins screen. |
| Disabled by default, time-boxed windows | A forgotten monitor must not run for months. `monitoring.auto_expiry` closes the window; `max_hours` caps it. |
| State in one autoloaded option | No extra query per request. It is written only by an administrator action. |
| Boundary markers, not callback wrapping | Wrapping changes callback identity, which `remove_action` and some plugins rely on. Markers leave the callback list untouched apart from our own entries. |
| JSONL files, not database tables | No writes to the shop database, no schema, no autoload growth. Files are easy to rotate, copy and delete. |
| One flush per request | Bounded I/O. Records are buffered in memory with `limits.max_events` and `limits.max_record_bytes` caps. |
| SAVEQUERIES only on sampled detailed requests | Query detail costs memory on every query. It is defined only when the request is sampled for detail and only if no one else defined it. |
| No external services | Data never leaves the server. The RUM script is served locally. |
| Offline reporting | Report cost never lands on a customer request. |

## Failure model

- Boot, finalisation, collector `start()`/`collect()` and boundary-tracker listeners run inside `try/catch`. `Plugin::fail()` writes at most one line per request to the PHP error log. Not every hook callback has its own `try/catch` (for example the HTTP, WooCommerce and cron markers); see [known-limitations.md](known-limitations.md).
- Logging failures (directory missing, lock timeout, disk low, quota hit) drop records. They never raise errors. The last result is available to `wp wpo doctor`.
- Collector budget overruns and exceptions suspend the collector, persisted under `state/suspended.json`. Hook profiling is suspended when marker overhead exceeds half of `limits.request_budget_ms`.
- Emergency stops are a constant, an environment variable, a flag file or deleting the loader. All four work without database access.

## Extension points

Extensions register collectors on `wpo_register_collectors`, integrations on `wpo_register_integrations`, and report sections on `wpo_register_report_types`. See [hooks-and-filters.md](hooks-and-filters.md).
