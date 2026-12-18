# Compatibility

Declared minimums: PHP 7.4, WordPress 6.2.

| Component | Status |
| --- | --- |
| PHP 8.5, WordPress 7.1.4, WooCommerce 11.2.1, HPOS on | Exercised on the local test site |
| PHP 7.4 to 8.4 | Declared, not tested |
| WordPress 6.2 to 7.0 | Declared, not tested |
| Multisite | Designed for (records carry `blog`), not tested |
| Redis / Object Cache Pro | Handled in code, not tested against a live server |
| Varnish, Cloudflare, WP Rocket | Handled in code, not tested |
| Woostify, TI Wishlist, WPC Compare and Quick View | Copied into the test site when available |

Do not run alongside other profilers (Deep Monitor, Query Monitor, `st-timing`, `wc-cart-profiler` and similar): timings inflate. `wp wpo doctor` detects the known ones.
