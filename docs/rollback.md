# Rollback

Use the first step that works. None of them changes site data.

| Step | Command or action | Effect |
| --- | --- | --- |
| 1. Stop the window | `wp wpo disable` | No collection. Management surfaces stay. |
| 2. Emergency flag | `wp wpo disable --emergency` | Blocks re-enabling until `wp wpo enable --clear-emergency`. |
| 3. Constant | `define( 'WPO_DISABLE', true );` in `wp-config.php` | The loader returns before loading anything else. |
| 4. Environment | `WPO_DISABLE=1` | Same as the constant. |
| 5. Delete the loader | Remove `wp-content/mu-plugins/wp-performance-observability.php` | The plugin cannot load. |

## Complete removal
1. Export any reports you need.
2. `wp wpo logs cleanup --all --include-reports`
3. `wp option delete wpo_state`
4. Delete the loader and the `wp-performance-observability/` directory.
5. Delete the log directory (it keeps `state/`, including the audit trail).
6. Remove `WPO_LOG_DIR`, `WPO_CONFIG` and `WPO_DISABLE` from `wp-config.php`.

## Back to 1.0.0
Restore the backed-up loader and directory. 1.1 log fields are additive. Remove the server collector cron line if the old script is restored.
