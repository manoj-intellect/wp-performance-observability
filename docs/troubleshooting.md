# Troubleshooting

Start with `wp wpo status` and `wp wpo doctor`.

| Symptom | Check |
| --- | --- |
| No logs | Status reason: `disabled`, `expired`, `emergency`, `config_enabled_without_expiry`, `window_exceeds_max_hours`. Then directory permissions, quota and low disk. |
| "Log directory is not usable" | Set `WPO_LOG_DIR` to an absolute path outside the web root, writable by PHP. |
| Logs stopped mid-window | Over quota or low disk: `wp wpo logs rotate`. The state is rechecked at maintenance. |
| Files owned by the wrong user | Run WP-CLI as the PHP user. |
| Collector `suspended` | `wp wpo collectors list` shows the reason; `wp wpo collectors reset`. |
| No browser data | RUM rate, `--no-rum`, WP Rocket delay JS, consent setting, cached HTML older than the window, endpoint status (see [browser-rum.md](browser-rum.md)). |
| Beacon 403 | Page and endpoint hosts differ. |
| No query times | Needs SAVEQUERIES: `wp wpo enable --db-detailed=0.1`. |
| Deep profiling refused | `hooks.deep.enabled`, plus `allow_production` on production. |
| Token empty | `AUTH_KEY` and `AUTH_SALT` are placeholders or too short. |
| Cron missing | Cron rate, and that the server cron calls `wp-cron.php` rather than `wp cron event run` (CLI is not monitored by default). |
| Odoo report empty | Set `integrations.odoo.match` from an access log. |
| Zero deep-profiled requests | `wp wpo health`; see [collectors.md](collectors.md). |
| Server correlation empty | The external collector is not running: [server-monitoring.md](server-monitoring.md). |
| Product loop section empty | Full-page cache, low sampling, or a template that runs no loop hooks. |
| Memory peaks above 250 MB | `--sections=memory_outliers,lifecycle_memory`, with database detail off, since SAVEQUERIES raises memory. |
| "INSUFFICIENT" rows | Longer window or higher sampling. |
| `[wp-performance-observability] ... failed` in the error log | Run `wp wpo disable`, keep the line, investigate. |
