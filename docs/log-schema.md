# Log schema (version 1)

JSON Lines. Path: `<log dir>/<stream>/<stream>-YYYY-MM-DD[.N].jsonl` (UTC). Directories 0750, files 0640.

Every record has `schema`, `stream`, `ts`. Server-side streams add `rid`, `class`, `route`, `sr` (sample rate), `mode`, `dev`, and when known `pt` (page type), `int` (integration), `blog`.

| Stream | Fields after the header |
| --- | --- |
| requests | `kind`, `method`, `path`, `status`, `end`, `slow`, `timing`, `auth`, `cpu_ms`, `mem_*`, `files_*`, `active_plugins`, `php`, `wp`, `deep`, `db_detailed`, per-collector summaries (`plugins`, `lifecycle`, `hooks`, `database`, `http`, `cache`, `woocommerce`, `errors`), `overhead`, `collectors`; sometimes `action`, `family`, `rest_route`, `error` |
| lifecycle | `stages`, `named`, `segments`, `observed_ms`, `measured_ms`, `overhead` |
| plugins | `items`, `named`, `mu_untimed`, `estimate` |
| hooks | `hooks`, `profile`, `inventory`; deep mode: `callbacks`, `owner_ms`, `deep_markers`, `inclusive` |
| database | `timing`, `observed`, `unobserved`, `time_ms`, `fingerprints`, `slow`, `duplicates`, `ops` |
| external-http | `calls`, `count`, `ms` |
| woocommerce | `present`, `version`, `hpos`, `pairs`, `counts`, `loop`, `family` |
| cron | `events`, `actions`, `batches` |
| integrations | `integration`, `method`, `status`, `ms`, `mem_peak`, `queries`, `tracking_sr` |
| errors | `type`, `component`, `file`, `line`, `message`, `memory`, `timeout` |
| browser-rum | `nid`, `pt`, `route`, `path`, `sr`, `tier`, `tier_basis`, `corr`, `t`, `vis`, `nav`, `cwv`, `lt`, `res`, `dom`, `err`, `dev` |
| server | `source`, `interval_s`, `cores`, `load1/5/15`, `cpu_pct`, `iowait_pct`, `mem_used_pct`, `swap_used_pct`, `fpm_*`, `mysql_*` |

`reports/` holds saved reports and snapshots. `state/` holds `usage.json`, `suspended.json`, `audit.jsonl`, `rum-rate.json`, `maintenance.lock` and the `DISABLED` flag.

A record over `limits.max_record_bytes` has its lists halved and `truncated: true`; if still too big only header keys remain.

`kind: summary` records are excluded from population statistics. Samples are in `samples/logs/`.

## Added in 1.1 (additive, schema stays 1)
| Stream | New fields |
| --- | --- |
| hooks | `callbacks[]`: `class`, `method`, `excl_ms`, `queries`, `db_ms`, `mem`, `http_n`, `http_ms`, `parent`, `exited`; `callbacks_total`, `callbacks_skipped`, `deep_overhead_ms` |
| database | per fingerprint `component`, `category`, `n_plus_one` |
| external-http | `kind`, `topic`, `int` |
| woocommerce | product loop detail (summary `product_loops` in requests) |
| cron | `executions[]`, `dropped`, `runner_ms`, `scheduled`, `runs` |
| integrations | `direction`, `confidence`, `signals`, `db_ms`, `http_n`, `http_ms`, `as_scheduled`, `category` |
| browser-rum | `cache`; third-party size and time; OS |
| server | every numeric key the collector writes |

A missing or `null` value means not measured, not zero. In older logs, Action Scheduler rows that hold a per-request sum count toward totals only.
