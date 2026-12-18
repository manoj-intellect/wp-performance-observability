# Server monitoring (optional)

`scripts/collect-server-metrics.sh` appends one snapshot per interval to the `server` stream. It only reads: `/proc`, `df`, `ps`, an optional localhost PHP-FPM status URL, and optionally `mysqladmin extended-status` and `redis-cli INFO`/`PING`.

```bash
./collect-server-metrics.sh --log-dir=/path/performance-logs --interval=60 --hours=48 \
  [--fpm-status-url=http://127.0.0.1/fpm-status] [--mysql] [--redis] \
  [--retention-days=7] [--max-file-mb=25] [--once]
```

The log directory must exist (enable monitoring once). Minimum interval is 10 seconds. Run it in `tmux` or `screen`; stop with Ctrl+C. Unavailable values are `null`.

The `server_correlation` report section gives Pearson r against mean sampled request time per minute, from 10 overlapping minutes. Correlation is not causation.

On managed hosting without root, use the provider's graphs for anything the script cannot read.

## Cron setup
```
* * * * * /path/collect-server-metrics.sh --log-dir=/path/performance-logs --once --mysql --redis
```
Run it as a user that can write the log directory and that PHP can read. Put a Redis password in `REDISCLI_AUTH`. Never expose the PHP-FPM status page publicly; the script accepts a localhost URL only.

PHP-FPM status and Redis collection were not tested against live services.
