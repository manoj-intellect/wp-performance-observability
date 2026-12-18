# Optimisation analysis

The plugin changes nothing. `wp wpo recommendations` and the report sections `findings` and `recommendations` list candidates from measured data, each with impact, dependencies, risks, approach, tests and rollback.

| Candidate | Raised when |
| --- | --- |
| Request-specific plugin loading | Endpoint p50 ≥ 300 ms with enough samples |
| Cart fragments | Enough `get_refreshed_fragments` samples |
| Slow hooks | Hook p75 ≥ 100 ms |
| Product loop | Per-item p50 ≥ 10 ms |
| Action Scheduler and WP-Cron | p95 ≥ 2 s or any failure |
| Page cache | ≥ 50 guest views without a bypass cookie |
| Integration scheduling | Peak per minute ≥ 20 and ≥ 3x the mean |
| Conditional assets | p50 ≥ 30 scripts or ≥ 400 KB JavaScript |

Indicator thresholds are in [collectors.md](collectors.md).

## Working method
1. Save a snapshot.
2. Make one change on staging, in a separate plugin, with a way back.
3. Run the listed tests.
4. Measure over a comparable window and `wp wpo compare`.
5. Treat differences within day-to-day variation as inconclusive.

No findings from production data exist yet.
