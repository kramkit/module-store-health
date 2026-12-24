# Verification for 1.2.0

## Reference environment

The test installation ran Magento Open Source 2.4.9 in developer mode with PHP 8.4.18, a local MySQL-compatible database and two active store views using Hyvä and Luma. The default profile returned 26 platform checks and nine checks per store. A scheduled scan recorded 31 passes, nine warnings, one critical disk-space finding and three unknowns. The diagnostic command returned exit code 1 for the disk finding. The three unknowns were CLI OPcache and insufficient order history in both stores.

A process-local extended profile enabled the optional checks. It returned 128 results across 80 distinct keys without saving the scan or changing merchant configuration. The HTTPS client used a simulated successful response. Missing browser samples produced unknown results.

## Matched performance measurements

| Workload | Version | Median (ms) | p95 (ms) | SQL per run | HTML bytes |
| --- | --- | ---: | ---: | ---: | ---: |
| No-save scan | 1.1.0 | 6.5000 | 9.979 | 15 | — |
| No-save scan | 1.2.0 | 5.0985 | 7.054 | 12 | — |
| Report template | 1.1.0 | 3.8385 | 4.412 | 5 | 114,003 |
| Report template | 1.2.0 | 3.1985 | 3.539 | 4 | 80,908 |

Median elapsed time fell by 21.6% for collection and 16.7% for report rendering. Both workloads used 20% fewer SQL calls. Report HTML shrank by 29.0% before transfer compression.

Each workload used ten matched process pairs, alternating which release ran first. Every process ran three warmups and ten measured iterations, giving 100 measured observations per version per workload. The measurement file contains 120 warmups and 400 measured rows. Median values average the two central observations. The 95th percentile uses nearest rank. Timing used a monotonic clock with the database query profiler enabled for both releases.

The scanner loaded each release's probe list on the same Magento installation with default settings. Timings included lock acquisition, collection and release. The Admin test used the Magento PHP template engine, each version's block and template, the same saved 44-check report and prior history in a connection-local temporary table. It included report queries and HTML generation. These measurements exclude application startup, history writes, notification delivery, network probes, browser layout and JavaScript. Repeat on representative data with the intended store count, traffic, cache modes and optional probes before capacity planning.

## Functional checks

- PHPUnit 12.5.50 passed 66 tests with 590 assertions. Three Node tests passed for browser sampling and one-time delivery. PHP lint, JavaScript parser checks, Composer validation, Magento schema validation for 22 XML files and PHPStan level 5 passed.
- The five module tables matched the declared schema after the additive incident upgrade. The report read legacy and recent scans, compared retained reports and handled a missing report. A scheduled invocation wrote the current report and its incident records. CLI JSON, Prometheus output and a regression-only comparison ran against the installation.
- Storefront, catalog and sales batches matched the individual results for two stores with different thresholds. Each batch executed one query. The database returned execution plans for all three queries.
- Temporary database tables isolated the lifecycle tests. Repeated observations retained acknowledgment, escalation cleared it, stale review requests failed and missing evidence left the incident open. A passing result closed the episode. A later recurrence opened a separate row. Search matched a title containing a non-ASCII character. A successful email update left a webhook failure visible until the webhook channel recovered.
- A timing simulation used six scheduled samples, three manual scans and 14 successive slow measurements. The alert limit stayed fixed through the slowdown. Tests also covered missing evidence and recovery.
- Magento rendered the dashboard, report and incident history, loaded seven module permissions and resolved the report and review routes. Direct calls exercised CSV, HTML and JSON exports. The native email template built a transport with a blind copy without sending mail.
- An isolated browser preview used rendered components and inert Admin actions. Checks covered filtering, pinning, sorting all 44 titles, keyboard navigation, compact mode, expansion, reset and the incident list. The report fit a 375-pixel viewport without horizontal scrolling. The standalone guide's example and chapter navigation worked.

## Limits

Local two-factor enrollment could not send its setup email. Authenticated browser submissions, a full authenticated REST exchange, live webhooks, mail delivery, public TLS handshakes, production compilation and other platform versions remain unverified. A pending table owned by another extension prevented an installation-wide clean schema result. Full storefront field data requires real visitor samples.

## Repeat the focused tests

From the Magento root with development dependencies installed, run the tests and review the reported health separately.

```sh
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap app/bootstrap.php app/code/KramKit/StoreHealth/Test/Unit
node --test app/code/KramKit/StoreHealth/Test/Frontend/browser.test.js
php bin/magento kramkit:health:check --no-save --json
php bin/magento kramkit:health:check --latest --max-age=45 --prometheus
```
