# Request lifecycle

1. **Loader.** Records time, memory, queries, CPU and file count. Returns at once if `WPO_DISABLE` is set.
2. **Decision.** Loads configuration and state, checks the emergency flag and window expiry. Inactive: only management surfaces and the collect route are registered.
3. **Classification.** frontend, wc_ajax, ajax, action_scheduler, rest, wc_rest, wc_store_api, rum_collect, cron, xmlrpc, login, admin or cli. Beacon requests are never profiled.
4. **Sampling.** One random decision per request: `summary`, `full` or `forced`. Integration requests use the `integration` rate.
5. **Collection.** `full` and `forced` start collectors. Extension collectors register at `plugins_loaded` (`PHP_INT_MIN`).
6. **Finalisation.** At `shutdown` (`PHP_INT_MAX`), or from `wp_php_error_message` for a handled fatal. Runs once.
7. **Write.** Header merged, keys scrubbed, size capped, one append per stream.
8. **Maintenance.** Full requests run retention and quota checks when due.

Unsampled requests write a line only when slow or failing (or for integration tracking).

## Why hook timing is safe
- Boundary markers are filters at `PHP_INT_MIN` and `PHP_INT_MAX` that return the value unchanged.
- Deep mode inserts marker entries around each callback inside its priority array. Callback keys, functions, priorities and argument counts are untouched. Markers are removed when the outermost run of the hook ends.
- Deep mode needs `hooks.deep.enabled`, and in a `production` environment also `allow_production`.

Residual effects: marker entries are visible to code that inspects `$wp_filter`; extra dispatches add time; a callback at an extreme priority may run outside the measured boundary. Use deep mode on staging.

A hook that ends with `exit` or `wp_die()` never reaches its end marker. The frame is closed as incomplete.
