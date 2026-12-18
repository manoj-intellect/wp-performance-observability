# WP-CLI commands

| Command | Purpose |
| --- | --- |
| `wp wpo status` | State, window, sampling, storage. |
| `wp wpo enable` | Open a window. |
| `wp wpo disable [--emergency]` | Close it. |
| `wp wpo config list [--filter=]` / `config validate` | Effective configuration; validation. |
| `wp wpo collectors list` / `collectors reset` | Collector state; clear suspensions. |
| `wp wpo doctor` | Environment checks. |
| `wp wpo logs list [--stream=]` / `logs size` | Log files and sizes. |
| `wp wpo logs rotate [--dry-run]` | Run retention, quota and disk checks. |
| `wp wpo logs cleanup [--all] [--include-reports] [--dry-run] [--yes]` | Delete logs. Without `--all` it behaves like `rotate`. |
| `wp wpo token` | Today's force-profile token. |
| `wp wpo hooks inventory [--hook=]` | Callbacks as loaded in the CLI process. |
| `wp wpo report` | Build a report. |
| `wp wpo export <csv\|json\|markdown\|html> [--output=]` | Write a report file. |
| `wp wpo snapshot save <name>` / `snapshot list` | Store metrics for comparison. |
| `wp wpo compare` | Compare snapshots, windows, device tiers or page types. |
| `wp wpo recommendations` | Indicators and opportunities. Changes nothing. |

## enable
`--hours=48 --sample= --rum-sample= --no-rum --deep= --db-detailed= --rate=class=rate,... --label= --clear-emergency`

`--sample` applies to every class except login and cli. Enabling clears collector suspensions.

## Window and filters (report, export, snapshot, recommendations)
`--last=24h|7d|90m|2w`, or `--from=` and `--to=` (UTC).

`--type --page-type --device --device-tier --endpoint --plugin --hook --integration --auth --cache-status --slow-only --min-samples`

## report
`--sections=a,b --group-by=page|route|class|device|device-tier|hour|endpoint|plugin|hook --slow-ms= --format=text|markdown|html|json|csv --save --list-sections`

## compare
```bash
wp wpo snapshot save before --last=48h
wp wpo snapshot save after --last=48h
wp wpo compare --before=before --after=after
wp wpo compare --before=2026-12-01..2026-12-03 --after=2026-12-08..2026-12-10
wp wpo compare --device-tier=low,high --last=48h
wp wpo compare --page=product,product_category --last=48h
```

## Force one profile
Open a page with `?wpo_profile=<token>` while monitoring is active. The token is valid for the current UTC day and needs real `AUTH_KEY`/`AUTH_SALT` values. Forced requests are excluded from population statistics. Add `&wpo_deep=1` for deep hook timing when the configuration allows it.

## Dashboard
Tools > Performance Observability: overview (enable, stop, emergency stop), report and download, doctor, logs. Deep and query-detail sampling are CLI only.

## Added in 1.1
```bash
wp wpo health --last=48h
wp wpo report --sections=callbacks,callback_endpoints,unexpected_callbacks,plugin_cost
wp wpo report --sections=database
wp wpo report --sections=server_correlation
wp wpo report --sections=integrations,integration_endpoints --integration=odoo
wp wpo report --sections=product_loops
wp wpo report --sections=cron,scheduled_actions,action_queue
wp wpo report --sections=browser,cwv_distribution
wp wpo report --sections=memory_outliers,lifecycle_memory,collector_health
```
Extra filters: `--request-id=`, `--min-duration=<ms>`, `--callback=`, `--action-hook=`. `wp wpo report --list-sections` lists all section ids.
