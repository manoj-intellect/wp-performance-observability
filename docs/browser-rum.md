# Browser RUM

`assets/js/wpo-rum.js`: ES5, no dependencies, no cookies or storage. It sends one beacon per sampled page view when the page is hidden or unloaded. It stops at the window's expiry, even on cached HTML.

## Metrics
Simplified versions of the web-vitals definitions; expect small differences.

| Metric | Method |
| --- | --- |
| TTFB, FCP, DCL, load, DNS, TCP | Navigation and paint timing |
| LCP | Last candidate before first input |
| CLS | Largest session window (gap under 1 s, window under 5 s) |
| INP | Worst interaction, ignoring one outlier per 50 (Chromium and supporting browsers) |
| Long tasks | Count, total, max; `tbt_est` = blocking time after FCP (Chromium) |
| Resources | Count, KB and time per type; third-party count |
| Errors | Count only |

## Device tiers
| Tier | Rule (memory and cores known) |
| --- | --- |
| low | memory ≤ 2 GB, or cores ≤ 2, or memory ≤ 3 with cores ≤ 4, or 2G network |
| high | memory ≥ 8 and cores ≥ 8 |
| medium | everything else |

With one hint only, the same limits apply to that hint and `tier_basis` says which. Safari and Firefox do not expose device memory.

## Correlation
`Server-Timing` carries the request id and time. A beacon whose server time is older than `rum.cached_age_seconds` is `cached_response`, otherwise `direct`; without the header it is `uncorrelated`.

## Endpoint
`POST /wp-json/wpo/v1/collect`: 204 accepted or duplicate, 400 invalid, 403 cross-site, 410 inactive or RUM off, 413 too large, 429 rate limited, 503 storage.

## Settings
| Key | Default |
| --- | --- |
| `rum.enabled` | true |
| `rum.max_body_bytes` / `max_metrics` | 8192 / 100 |
| `rum.global_per_minute` / `client_per_minute` | 600 / 20 |
| `rum.dedupe_seconds` | 1800 |
| `rum.early_reject` / `early_ingest` | true / false |
| `rum.consent` | `none`, `complianz`, `cookie:<name>`, `function:<name>` |
| `rum.wp_rocket_exclusions` | false |
| `rum.collect_resources` / `max_resources` | true / 400 |

With WP Rocket "Delay JavaScript", enable the exclusion or sessions without interaction send nothing.

## Segment sampling
The highest matching rate replaces `sampling.rum`.
```php
'rum' => array( 'segment_rates' => array(
	'tier' => array( 'low' => 0.2 ),
	'page' => array( 'product_category' => 0.1 ),
) ),
```
Keys: `page`, `device` (mobile, tablet, desktop), `tier` (low, medium, high, unknown), `net` (slow-2g, 2g, 3g, 4g), `nav` (navigate, reload, back_forward, prerender), `cache` (cached, uncached). Browser sampling is independent of PHP sampling.

Recommended start: 0.05 overall; raise only the segments that stay below 100 samples.

## Page cache
Pages cached before a window opened do not carry the script, and pages cached during an earlier window carry an expired one. After enabling, purge WP Rocket, Varnish and Cloudflare if you want samples at once. The plugin does not purge for you.
