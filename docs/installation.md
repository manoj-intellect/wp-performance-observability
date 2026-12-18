# Installation

Test on staging first. Production steps are in [production-deployment.md](production-deployment.md).

## Requirements
- PHP 7.4 or later, WordPress 6.2 or later. See [compatibility.md](compatibility.md).
- Write access to `wp-content/mu-plugins/` and to a private directory outside the web root.
- WP-CLI for reports and management (the dashboard covers the basics).

## Steps
1. From the release package, copy the contents of `mu-plugins/` into `wp-content/mu-plugins/`. The result must be:
   - `wp-content/mu-plugins/wp-performance-observability.php`
   - `wp-content/mu-plugins/wp-performance-observability/`

   The root file is required. WordPress does not load PHP files in MU sub-directories by itself.
2. Optionally rename the loader to `0-wp-performance-observability.php` so that it loads before other MU plugins and can time them.
3. Set the log directory in `wp-config.php`, above "That's all, stop editing!":
   ```php
   define( 'WPO_LOG_DIR', '/absolute/private/path/performance-logs' );
   ```
   Without it the plugin uses `<parent of ABSPATH>/private_html/performance-logs` if that `private_html` directory is writable, else `<parent of ABSPATH>/performance-logs`.
4. Run `wp wpo doctor` and resolve every `fail`.
5. Run `wp wpo disable` once. This creates the autoloaded `wpo_state` option (see [known-limitations.md](known-limitations.md)).
6. Run `wp wpo config validate`.

Monitoring stays off until `wp wpo enable`.

## First window
```bash
wp wpo enable --hours=2 --label=smoke-test
wp wpo status
wp wpo logs list
wp wpo report --last=2h
wp wpo disable
```
