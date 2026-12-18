# Performance benchmarks

## Method (1.1.0, 2026-12-16)
`scripts/benchmark.sh` against a local test site, sequential requests (`ab -c 1`), 150 requests per scenario per round after 10 warm-up requests, three rounds, scenarios interleaved. PHP built-in server with OPcache on a 6-thread developer workstation with a load average near 2.5. It is not production hardware and has no page cache, Redis or Cloudflare. No run had non-2xx responses.

## Median of three p50 values (ms)
First run:

| Scenario | Category page | Cart fragments |
| --- | --- | --- |
| absent | 253 | 116 |
| disabled | 233 | 116 |
| unsampled | 236 | 116 |
| standard sampling (default rates) | 238 | 116 |
| every request sampled | 248 | 122 |
| plus database detail on every request | 259 | 125 |
| browser monitoring (RUM rate 1, server rate 0) | 233 | 116 |

Second run, for deep profiling:

| Scenario | Category page | Cart fragments |
| --- | --- | --- |
| absent | 238 | 120 |
| every request sampled | 239 | 121 |
| plus deep profiling on every request | 256 | 131 |

## Reading
- Disabled, unsampled, standard sampling and browser injection are not separable from noise.
- A full profile costs a few ms. The plugin's own figure was 6.7 ms p50 (fragments).
- Database detail adds roughly 3 to 11 ms to a full profile.
- Deep profiling adds roughly 10 to 17 ms. Use it on staging.
- The category page varies by up to 28 ms between rounds with the plugin absent. Treat differences of that size as inconclusive and repeat on staging.
- Browser-side script cost and beacon ingestion were not benchmarked: `ab` runs no JavaScript.

## Report memory
Measured on 1.0: additional memory while building a report: 37.6 MB at 60,000 records and 39.4 MB at 150,000 records. A further check with lifecycle records and mixed sample rates was not completed.

## Reproduce
```bash
scripts/benchmark.sh --wp-path=/path/to/test-wp --url=http://127.0.0.1:8099/product-category/solar-panels/
```
The script refuses non-local URLs.
