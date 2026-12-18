# Security and privacy

## Not logged
Query strings, request or response bodies, headers, cookie values, IP addresses, user agents, user ids in request records, names, emails, cart, order or payment data, SQL values, error message quoted values.

## Logged
Sanitised paths, route patterns, AJAX action names, query parameter names for shop filters, status, timings, coarse auth level and device category, plugin and callback names, relative file paths.

Paths keep product and category slugs. Number, hash, token, email-like and order-key segments are replaced. A personal value in an ordinary-looking path segment would be kept; review `routes.patterns` if your URLs carry names.

The audit trail (`state/audit.jsonl`) stores the acting user id.

## Controls
- Logs live outside the web root. A public directory is refused unless `storage.allow_public_dir` is true.
- Records are scrubbed for personal key names before writing.
- Dashboard actions need `manage_options` (configurable) and a nonce.
- Force-profile tokens are HMACs that rotate daily.
- No data leaves the server. No CDN.

## Public endpoint
The beacon endpoint is unauthenticated by design; anyone can submit false telemetry. Limits: active window, schema validation, size cap, rate limits, deduplication. Per-client limits and deduplication need a persistent object cache. The client address comes from `CF-Connecting-IP`, `X-Real-IP`, `X-Forwarded-For`, then `REMOTE_ADDR`; if the origin is reachable directly, these can be spoofed and only the global limit holds. The address is hashed in memory and never written.

## Consent
RUM sets no identifiers that outlive a page view. Whether your policy still needs consent is a legal decision; use `rum.consent`.

## Handling exports
Reports contain operational detail. Keep them private and delete them after use.

## 1.1 notes
- Integration records hold which signal types matched, never the header value, API key or IP address.
- `header_equals` values in `WPO_CONFIG` are secrets; `config list` redacts them.
- The `action_queue` section runs SELECT queries only and never changes scheduled actions.
