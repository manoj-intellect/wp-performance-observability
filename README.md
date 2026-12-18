# WP Performance Observability

Time-boxed, sampled performance monitoring for WordPress and WooCommerce, as a must-use plugin. It only observes. Logs are JSON Lines files outside the web root; nothing is sent to external services.

**Status:** 1.1.0, not yet released or deployed. See [progress](docs/progress.md).

## What it measures
Request time, CPU and memory; WordPress lifecycle; plugin load intervals; hooks; database queries; outgoing HTTP; cache indicators; WooCommerce; cron and Action Scheduler; integration traffic (Odoo); browser Core Web Vitals.

## Quick start
```bash
wp wpo doctor
wp wpo enable --hours=48
wp wpo status
wp wpo report --last=48h
wp wpo disable
```
Monitoring is off until enabled and stops by itself. Emergency stop: `define( 'WPO_DISABLE', true );`.

Install: [docs/installation.md](docs/installation.md).

## Documentation
| Topic | Documents |
| --- | --- |
| Operate | [installation](docs/installation.md), [production deployment](docs/production-deployment.md), [rollback](docs/rollback.md), [configuration](docs/configuration.md), [CLI](docs/cli-commands.md), [troubleshooting](docs/troubleshooting.md), [server monitoring](docs/server-monitoring.md) |
| Understand | [architecture](docs/architecture.md), [request lifecycle](docs/request-lifecycle.md), [collectors](docs/collectors.md), [log schema](docs/log-schema.md), [browser RUM](docs/browser-rum.md), [hooks and filters](docs/hooks-and-filters.md) |
| Assess | [security and privacy](docs/security-and-privacy.md), [compatibility](docs/compatibility.md), [benchmarks](docs/performance-benchmarks.md), [limitations](docs/known-limitations.md), [testing](docs/testing-checklist.md), [optimisation](docs/optimisation-analysis.md) |
| Project | [environment analysis](docs/environment-analysis.md), [development plan](docs/development-plan.md), [progress](docs/progress.md), [future enhancements](docs/future-enhancements.md) |

## Licence
GPL-2.0-or-later.
