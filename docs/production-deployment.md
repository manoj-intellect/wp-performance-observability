# Production deployment

Nothing in this project has been deployed to production.

## Before
1. Complete [testing-checklist.md](testing-checklist.md) on staging.
2. Take a backup of `wp-content/mu-plugins/` and `wp-config.php`.
3. Keep SFTP or SSH access open for [rollback.md](rollback.md).
4. Disable overlapping profilers (`wp wpo doctor` lists them) and remove a global `SAVEQUERIES`.
5. Confirm the integration signature from an access log: `php scripts/import-access-log.php --file=<log> --summarise-agents`.
6. Estimate disk use from a short staging window. The default quota is 250 MB.

## Deploy
1. Follow [installation.md](installation.md). Upload the directory first and the root loader last.
2. Load the home, a category, a product, cart and checkout pages. Check the PHP error log.
3. Run `wp wpo doctor`.
4. Start small: `wp wpo enable --hours=1 --sample=0.01 --rum-sample=0.01`.
5. After one hour check `wp wpo status`, `wp wpo logs size`, the error log and `wp wpo report --sections=overhead,errors,completeness`.
6. Open the full window: `wp wpo enable --hours=48`.

## After
1. `wp wpo disable`
2. `wp wpo export html --last=48h`
3. Copy the export off the server, then remove the plugin or leave it disabled.

## Stop conditions
Run the emergency stop if fatal errors, 5xx responses or response times rise, checkout misbehaves, or disk runs low.

## Upgrading from 1.0
Run `wp wpo disable`, back up the old loader and directory, upload the new directory and then the loader, and run `wp wpo doctor`. Logs and `WPO_CONFIG` need no change. To roll back, restore the backup.

## Recommended production settings
- Keep deep profiling off.
- Keep database detail off, or 0.05 for a window of one hour.
- Use the default sample rates and 0.05 RUM.
- Configure Odoo matching before the window.
- Start the server collector from cron before the window.
