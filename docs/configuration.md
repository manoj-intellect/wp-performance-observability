# Configuration

Define `WPO_CONFIG` in `wp-config.php`. Set only the keys you change. Associative arrays merge; lists replace the whole default list. A full example is in `config/sample-production-config.php`.

Precedence, lowest first: `config/defaults.php`, `WPO_CONFIG`, runtime state from `wp wpo enable` (monitoring and sampling keys only, while active), `WPO_DISABLE`. `WPO_LOG_DIR` overrides `storage.log_dir`.

Check with `wp wpo config list [--filter=sampling.]` and `wp wpo config validate`.

Rates are 0 to 1. Times are milliseconds unless the name says otherwise. `config/defaults.php` documents every key.

| Key | Default | Meaning |
| --- | --- | --- |
| `monitoring.enabled` | false | Force monitoring on from configuration. Needs `expires_at`. |
| `monitoring.expires_at` | 0 | Unix time, used with `enabled`. |
| `monitoring.duration_hours` | 48 | Not read by `wp wpo enable`, which defaults to 48. |
| `monitoring.max_hours` | 168 | Longest window accepted. |
| `monitoring.auto_expiry` | true | Close windows automatically. |
| `monitoring.monitor_cli` | false | Profile WP-CLI processes. |
| `sampling.rates.*` | 0.05 | Per class. integration 0.10; cron and action_scheduler 0.25; admin 0.02; login and cli 0. |
| `sampling.rum` | 0.05 | Share of page views sending a beacon. |
| `sampling.deep` | 0 | Share of full profiles with per-callback timing. |
| `sampling.database_detailed` | 0 | Share of full profiles with query detail. |
| `sampling.slow_summary` / `error_summary` | true | One-line record for unsampled slow or failing requests. |
| `sampling.integration_tracking` | 1.0 | Share of integration requests recorded. |
| `thresholds.slow_request_ms` | 1500 | |
| `thresholds.slow_query_ms` | 50 | |
| `thresholds.slow_http_ms` | 1000 | Declared but not used by any code. |
| `thresholds.slow_hook_ms` | 100 | |
| `limits.collector_budget_ms` | 25 | Over 4x this suspends the collector. |
| `limits.request_budget_ms` | 75 | Total monitor overhead budget. |
| `limits.memory_budget_bytes` | 8388608 | Cap on encoded records per request. |
| `limits.max_events` | 200 | Records per request. |
| `limits.max_record_bytes` | 65536 | |
| `limits.suspend_seconds` | 3600 | |
| `storage.log_dir` | '' | Absolute private path. |
| `storage.allow_public_dir` | false | Permit a directory inside the web root. Not recommended. |
| `storage.max_file_bytes` | 26214400 | Then a new part file. |
| `storage.max_total_bytes` | 262144000 | Writing stops at this size. |
| `storage.retention_days` | 7 | |
| `storage.min_free_disk_bytes` | 524288000 | Writing stops below this. |
| `storage.maintenance_interval` | 600 | Seconds. |
| `storage.lock_timeout_ms` | 50 | |
| `collectors.<id>.enabled` | true for built-ins | See [collectors.md](collectors.md). |
| `lifecycle.stages` | list | Hooks timed as stages. |
| `hooks.selected` | list | Hooks timed and inventoried. |
| `hooks.deep.enabled` / `allow_production` / `hooks` | false / false / 16 hooks | Per-callback timing. |
| `database.mode` | basic | `detailed` allows query detail. |
| `database.define_savequeries` | true | |
| `database.max_fingerprints` / `max_slow_queries` | 25 / 10 | |
| `http.attribute_caller` / `max_calls` | true / 50 | |
| `woocommerce.counters` / `count_meta_access` | true / false | Meta counting is expensive. |
| `sampling.memory_summary` | true | One-line record for unsampled high-memory requests. |
| `thresholds.high_memory_mb` | 200 | |
| `hooks.deep.targets.classes` / `routes` | [] / [] | Limit deep profiling to request classes or route substrings. |
| `hooks.deep.max_invocations` / `max_overhead_ms` / `max_reported` | 20000 / 50 / 100 | Per-request budget. |
| `database.attribute_component` / `n_plus_one_threshold` | true / 10 | Detailed requests only. |
| `cron.max_executions` | 100 | Execution records per request. |
| `rum.segment_rates` | [] | See [browser-rum.md](browser-rum.md). |
| `reporting.rum_min_samples` | 100 | |
| `reporting.peak_hours_utc` | 4 to 13 | Set to your store's busy hours. |
| `reporting.expected_contexts` | map | Owner to request classes; used by `unexpected_callbacks`. |
| `ajax_families` | map | Action to family; `prefix*` allowed. |
| `integrations.<name>` | odoo | `enabled`, `label`, `match.path_regex`, `user_agent_contains`, `rest_user_ids`, `header_present`. |
| `routes.patterns` / `max_length` | list / 160 | Path grouping. |
| `rum.*` | see [browser-rum.md](browser-rum.md) | |
| `correlation.server_timing` | true | `Server-Timing` header on frontend responses. |
| `admin.enabled` / `capability` | true / `manage_options` | |
| `reporting.reservoir_size` | 20000 | Samples kept per distribution. |
| `reporting.min_samples` | 30 | Below this a figure is flagged. |
| `reporting.dashboard_max_records` | 300000 | |
| `reporting.dashboard_window_hours` | 48 | Default report window. |
| `privacy.sensitive_fields` | list | Parameter names never logged. |

## Integration matching (Odoo)
Run `php scripts/import-access-log.php --file=<log> --summarise-api` on an access log first. It prints method, route, client family and status counts without IP addresses.

```php
define( 'WPO_CONFIG', array(
	'integrations' => array(
		'odoo' => array(
			'match' => array(
				'api_key_suffix'  => array( 'LAST7CH' ),               // WooCommerce > Settings > Advanced > REST API shows the last 7 characters.
				'ip_ranges'       => array( '203.0.113.10/32' ),
				'trusted_proxies' => array( '10.0.0.0/8' ),            // Only then is a forwarded client address believed.
				'rest_user_ids'   => array(),
				'require'         => array( 'rest_route_regex' => '#^/wc/#' ),
			),
			'outgoing_hosts' => array( 'erp.example.com' ),
		),
	),
) );
```
Any rule marks a request; `require` only narrows. Confidence is high for an authenticated user, API key or header value, or two signals; medium for one user agent, IP or header; otherwise low. Do not treat all WooCommerce REST traffic as Odoo.
