# Testing

## Automated
```bash
php tests/run.php
node tests/js/rum.test.mjs
tests/Integration/setup-env.sh <scratch-dir> <wp-core-dir> <plugins-dir> [theme-dir]
php tests/Integration/run.php
```
`setup-env.sh` needs `mysqld`, WP-CLI, `rsync` and PHP, and uses ports 33099 and 8099.

## Status at 2026-12-16 (1.1.0)
| Suite | Result |
| --- | --- |
| Unit | 67 of 67, 3,164 assertions |
| JavaScript | 15 of 15 |
| Integration (real WordPress, WooCommerce 11.2.1, Woostify) | 21 of 21, 483 assertions |

Guest flows (home, shop, category, filtered, search, page 2, product, cart add, cart, checkout page, cart remove, fragments) gave the same status codes, cookie names and product counts with monitoring off and on.

Not tested: wishlist and compare actions, request-a-quote, placing an order, payment, the production stack.

## Staging checklist
- [ ] `wp wpo doctor` has no failures
- [ ] Log directory is not reachable by URL
- [ ] Disabled: pages unchanged, no logs
- [ ] Home, shop, category, product, cart, checkout, account work while enabled
- [ ] Add, update and remove cart items; coupons; test order; order emails
- [ ] REST and integration sync work
- [ ] Cron and Action Scheduler run
- [ ] Beacons return 204; none from cached pages after expiry
- [ ] No personal data in a log sample
- [ ] Window expires by itself
- [ ] Each rollback step works
- [ ] Error log has no new entries
- [ ] Overhead section within budget
