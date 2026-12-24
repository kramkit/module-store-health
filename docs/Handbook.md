# KramKit Store Health & Diagnostics

Use this guide to set up monitoring, investigate a problem and decide whether a release has introduced a regression. The reference installation runs Magento Open Source 2.4.9 and PHP 8.4 with two active store views. Version 1.2.0 uses English source phrases and Magento translation functions.

## 1. Start with a baseline

Open **System → Tools → KramKit Store Health & Diagnostics** and choose **Run scan**. The report covers the installation once and then each active store view. A store ID of zero identifies the shared platform.

1. Read the scan time, origin and scheduler status. All report times are UTC. A new manual scan does not refresh the scheduler heartbeat.
2. Select **Critical** or choose **Needs attention** for critical findings and warnings. Review the suggested starting point when multiple symptoms share a possible cause.
3. Choose one store or the platform. Selecting a storefront hides platform rows. Use **All scopes** to review them together.
4. Expand a check to read the next step, compare previous evidence, open a relevant Magento tool or inspect its recent measurements. The dashboard respects the role's permissions for tool links.
5. After addressing an issue through your normal workflow, run a new scan. Check whether the original finding recovered and whether other findings changed.

| Status | Meaning | Response |
| --- | --- | --- |
| Critical | A high-priority condition was observed. | Check the evidence and affected service promptly. |
| Warning | A threshold was crossed or a setting warrants review. | Check whether the condition is expected in this environment. |
| Unknown | Evidence is missing, incomplete or too sparse. | Investigate coverage. Unknown does not resolve a previous incident. |
| Passed | The check completed within its documented limits. | Review trends when investigating a change. |

The pass rate divides passing checks by all measured checks. Unknown results stay visible and are excluded from the denominator. One critical finding still deserves attention even when the pass rate is high. Status buttons count the checks matching the current filters. Use **Reset** to return to the whole report. **Copy finding** copies the current evidence, scope, scan, next step and check ID when the browser permits clipboard access.

The default rules produce 26 platform results and nine per active store view. With all optional rules active and a qualifying sample, the module can emit 80 distinct check keys, with store-specific keys repeated for each view. A successful scan can contain critical findings. A passing configuration check cannot guarantee a successful checkout, mail delivery or external availability.

### Work through a shift

- **Inspect finding** opens the highest-priority unacknowledged issue. When all visible incidents have been acknowledged, the card points to the highest remaining severity. Acknowledging an incident keeps alerts active. Use **Pause alert** separately when needed.
- Select a scope card to focus a store or the shared platform. Select the same card again to return to all scopes. The scope cards and headline summarize the entire scan. The counters above the list reflect the current filters.
- Expand a check, then choose **Pin check**. Select **Pinned checks** in **View**, or sort with pinned checks first. The browser stores only the store and check keys on this origin. Pins are shared by users of that browser profile. Unpin a check to remove it. If storage is unavailable, pins last only on the current page.
- Choose **Compact** for a shorter scan list. Expand a row to read the complete evidence. Search accepts multiple words in any order. Press / while focused in the report to find a check, Escape in the search box to clear the text, and the up or down arrow on a row heading to move between visible results.
- **Copy visible checks** prepares a text handoff from the current filter and sort order. **Print view** expands the visible findings for printing and restores the previous expansion state afterward. These actions require export permission. The Download menu always exports the complete selected report.

## 2. Install and assign access

Use a development or staging copy first. Back up the database and application through your release process. The package root contains `registration.php`, `composer.json`, `etc` and the module source. Extract the package contents into **app/code/KramKit/StoreHealth**. Avoid a second registration if the module is already installed through Composer.

Run the commands below from the Magento root within your deployment workflow. Add the locales used by your stores when deploying static assets.

```sh
php bin/magento module:enable KramKit_StoreHealth
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
php bin/magento cache:clean
php bin/magento module:status KramKit_StoreHealth
php bin/magento setup:db:status
php bin/magento kramkit:health:check --no-save
```

The Composer manifest requires PHP 8.2 or newer in the 8.x line and Magento framework 103.0.7 or later in the 103.x line. Always use an application-supported PHP version. Check your exact edition, extensions and release before rollout.

When upgrading, refresh generated classes, the route cache and static assets during deployment. Version 1.2 adds one incident table to 1.1. Earlier upgrades also add browser aggregates and compact report data. Existing JSON and compressed reports remain readable. New incident history starts on the first saved scan under 1.2. Restore the matching database backup if rolling back. The module requires PHP cURL, OpenSSL, zlib and mbstring.

Under **System → Permissions → User Roles**, grant only the actions each team needs. The diagnostics viewer sees results across all monitored stores. Scope filters control display and do not enforce role boundaries.

| Resource | Access |
| --- | --- |
| View diagnostics across all stores | Read reports, technical findings and order counts. |
| Run diagnostics | Save a fresh scan from the Admin. |
| Download a diagnostic report | Download the entire selected scan as JSON, spreadsheet CSV or printable HTML. Filters affect only the screen. |
| Acknowledge and return incidents for review | Mark an open incident reviewed or return it to the shared queue. Also requires view permission. |
| Pause and resume individual alerts | Pause email and webhook changes for one store and check. |
| Read the scheduled health summary via API | Grant a monitoring integration read-only access to aggregate counts and freshness. |
| Configure KramKit Store Health | Set the recipient, thresholds, schedule and sampling. |

Assign the viewer permission together with actions performed from the dashboard. Sign out and back in after changing role permissions.

## 3. Choose the monitoring policy

Open **Stores → Configuration → KramKit → Store Health & Diagnostics**. Use **Default Config** for the schedule, email address and shared infrastructure. Sales and sampling settings support website and store-view overrides using normal Magento inheritance.

| Setting | Default | Interpretation |
| --- | --- | --- |
| Schedule scans | Yes | The default Magento cron group schedules scans. |
| Scan interval | 15 minutes | Choose 5, 15, 30 or 60 minutes. Allow queued jobs to refresh after a change. |
| Show a card on the Admin dashboard | Yes | Show the latest report totals for all stores to authorized viewers. The card performs one summary read. |
| Days to keep reports | 14 | Choose 1–90 days. Cleanup runs on each saved scan. |
| Email for status changes | Empty | Choose up to five comma-separated addresses. The first is visible. Others are blind copied. |
| HTTPS webhook | Empty | Use a public HTTPS receiver on port 443. The Admin encrypts the saved URL. |
| Repeat unresolved alerts after (hours) | 0 | Choose 1–168 hours or keep 0 for change-only alerts. |
| Daily email hour (UTC) | Empty | Choose 0–23. The first scheduled scan at or after that UTC hour sends the daily summary. |
| Planned maintenance begins and ends (UTC) | Empty | Set a one-time warning pause. Use YYYY-MM-DD HH:MM and a maximum duration of seven days. |
| Only send critical alerts | No | When enabled, warning-only incidents are skipped and a previously notified critical issue can still generate an improvement notice. |
| Minimum free disk space | 15% | Warn below the threshold and mark critical below half the threshold. |
| Cron delay | 15 minutes | Check the last execution, pending jobs and long-running jobs. |
| Database queue message limit | 500 | Warn above the limit. The supported range is 1–10,000. |
| Indexer delay | 60 minutes | Flag prolonged working states and pending views with an old update time. |
| Review carts and order holds | No | Compare inactive cart counts and review delayed holds and canceled orders. |
| Detect unusual slowdowns | No | Compare enabled timing measurements against up to 12 recent scheduled scans for the same store. |
| Warn after no orders | Off | Choose 1–168 hours per store. Account for overnight and weekend gaps. |
| Product quality sample size | 0 | Choose 1–200 to audit the highest product IDs assigned to this website. The default skips product attribute loading. |
| Order volume drop | 60% | Compare against both reference periods. Set 0 to disable the decline rule. |
| Pending payment age | 120 minutes | Count recent orders still in pending payment past the limit. |
| Unsent order email age | 30 minutes | Count orders flagged for email without recorded success past the limit. |
| Sample storefront GET requests | 0% | Start at 1% on a busy store and review write volume before increasing it. |
| Slow response limit | 1,500 ms | Warn if the sample mean exceeds the limit or at least one in five sampled responses was slow. |
| 404 warning rate | 5% | Warn at or above the configured percentage. |
| Sample browser visits | 0% | Enable separately from server GET sampling. Use 1–100% on selected store views. |
| Check public HTTPS availability | No | Request response headers from the secure base URL during a scan. |
| Certificate warning period | 21 days | Choose 1–120 days. At the default, expiry within seven days is critical. |
| Time to first byte limit | 1,500 ms | Warn at the limit or above. Choose 100–10,000 ms. |
| Review Admin access settings and activity | No | Inspect native two-factor module status, lockout, session lifetime and aggregate account activity. |

An invalid saved threshold is rejected in the Admin. Invalid rule values supplied outside the Admin fall back to their documented defaults.

## 4. Diagnose a problem

### Orders fell after a release

Read **Order volume** and **Order volume decline** together. The current window covers the last 24 hours. The references cover the preceding 24 hours and the same 24-hour window one week earlier. Both need at least ten orders for the decline rule. A warning requires the decline to reach the configured percentage against the lower of the two reference counts.

For example, 40 orders now against 100 yesterday and 130 a week earlier trigger the default 60% rule. Against 50 yesterday and 130 a week earlier, the decline against the lower reference is 20%. Counts include all order states. They measure order creation, including orders later canceled, and do not represent paid revenue.

Review store-specific payment and carrier settings, checkout errors, promotions and traffic. Method counts describe enabled configuration entries. Eligibility may depend on the cart, customer, destination and gateway. The homepage check looks for an active CMS assignment for the store or all stores. Product assignments are checked at website level. Neither verifies salability or the rendered page.

### Check inactive carts and orders awaiting review

Enable **Review carts and order holds** for a store. Two aggregate queries cover carts and orders created in the last seven days. The report compares nonempty active carts last updated 24–48 hours ago with carts last updated 48–72 hours ago. The older window needs at least ten carts. A warning requires both a doubling and at least ten more carts. Cleanup timing, customer returns, bots and traffic mix can affect these counts. Check the underlying cart experience before drawing conclusions about abandonment.

The canceled order count describes current state. The hold check warns when orders on hold or in payment review have gone at least 24 hours without an update. Review payment and fulfillment operations through authorized Magento tools. No shopper or order identifiers enter these checks.

### Check an import before sending traffic to new products

Set **Product quality sample size** on the store view you want to inspect. Start with 25 and run a scan. Choose **Catalog** and expand the warnings. Each finding includes the count of affected products and up to three numeric product IDs. Use those IDs in **Catalog → Products**, check the store-specific values, correct the source of the import and repeat the scan.

The module selects the highest assigned product IDs first, then keeps enabled products individually visible in the catalog or search. The coverage result explains how many qualified. Hidden variations may take up much of the ID window. An import that updates existing products in place may lie outside the window. Results describe the sample only.

- Check product names, SKUs, URL keys, descriptions and short descriptions for empty values. Blank HTML and nonbreaking spaces are treated as empty.
- Check custom meta titles and descriptions. Repeated nonempty descriptions and URL keys are detected within the eligible sample. A fallback template or a custom URL strategy may make an exception intentional.
- Check the base, small and thumbnail image roles and category assignments. A configured role does not prove that the underlying file exists. Category assignment does not establish visibility in a particular navigation tree.
- For simple, virtual and downloadable products, check nonpositive or missing regular prices, special prices at or above regular prices and reversed special-price date ranges. These checks use stored attributes. Confirm the final cart price separately, particularly for promotions and alternative pricing models.

A sample with eligible individually priced products adds 17 results per store. The sample is off by default to avoid extra product loading on each scan. When enabled, product IDs may appear in reports and notification emails. Product text, SKU values and price amounts are excluded from findings.

### Order emails and indexes are delayed

Start with the scheduler. The activity check excludes the diagnostic job itself. No other recorded execution in the 24-hour window is critical. Late, failed, missed and running counts use that same schedule window. A small sample of recent failing job codes helps locate the affected job.

Pending payments and unsent order emails use orders created in the last seven days. The email check includes queued, unsuccessful and retrying records whose send flag is set. Check the email switch, transport and provider logs. Magento can record success before a provider completes delivery.

For scheduled indexes, a pending changelog entry and an old view update suggest a delay. The timestamp belongs to the view and cannot establish the exact age of a pending change. At most 200 enabled views are inspected. Queue counts cover the MySQL message transport. A capped result is a lower bound. Monitor RabbitMQ or other external brokers separately.

### Disk space or errors are increasing

The disk check measures the filesystem containing Magento's var directory. Check both the percentage and available GiB. Separate database, media and remote volumes may need independent monitoring.

The log checks inspect the last 128 KiB of each of system.log and exception.log. They count recognizable records at ERROR or higher for the previous 24 hours. A partial clean sample, missing file or unsupported format can yield Unknown. Symbolic links are skipped. A log reaching 512 MiB raises a size warning. Raw messages and stack traces stay out of reports.

The sample classifies recent errors into database and locks, search, payment, cache, outbound email, filesystem, PHP or other. A record counts toward one category. The report shows the most frequent category and a next step. Three records in the same leading category flag repetition. Five recent errors within ten minutes flag a burst. Pattern matches provide an investigative lead. Distinct failures can fall into the same group.

The table footprint reports metadata estimates for a fixed set of operational tables, including indexes. Estimates can change when database statistics refresh. Compare several scans before planning maintenance. The module never deletes business data, rotates logs, reindexes products or flushes a cache.

### The storefront is slow

Optional sampling counts Magento frontend GET responses that reach the response event. It measures application time up to that event. A sample increments a five-minute aggregate using one database statement. A response inside an open database transaction is skipped. The server sample stores counters only. It also tracks built-in page cache hits among observed lookups. A zero hit count after 20 known lookups triggers a warning. A reverse proxy may serve most requests without reaching Magento.

The report uses the last 12 complete five-minute intervals. Performance and 404 rates need 20 samples. A sampled 5xx result is critical even at low traffic. A low sampling rate can miss rare errors. This measurement excludes browser rendering, edge-cache hits, upstream failures and exceptions that bypass the response event. A change to the slow threshold can mix old and new classifications for up to an hour.

### Measure what visitors experience

Enable **Sample browser visits** for a test store and refresh full-page and edge caches. Start at a low rate. An asynchronous first-party script loads on CMS home and content pages, product pages and category pages when enabled. It samples visits in the browser. At the first page hide, a selected visit sends at most one same-origin POST. The script omits request credentials and the referrer. No script is added by default. Review local privacy requirements and integrate with any required consent controls before enabling collection.

The browser sends integer measurements and a single error indicator. It sends no page address, exception text, keystrokes, stack, customer ID or element selector. Ordinary web infrastructure still receives connection metadata. Magento can create an anonymous session or send response cookies. The script ignores those cookies. The module excludes its beacon route from Magento customer visit counts.

| Signal | Good through | Critical above |
| --- | ---: | ---: |
| Largest Contentful Paint | 2,500 ms | 4,000 ms |
| Interaction to Next Paint | 200 ms | 500 ms |
| Cumulative Layout Shift | 0.1 | 0.25 |
| Browser time to first byte | 800 ms | 1,800 ms |

The report estimates the 75th percentile from seven histogram bands per metric over the current UTC hour and the preceding 23 hours. Each metric needs 20 measurements. Results between the two limits are warnings. Missing browser support and missing interactions reduce coverage. The numeric value is the upper bound of a band. The open-ended highest band has no numeric upper bound. These local samples are estimates and can differ from public field reports.

A page with an observed script error or unhandled promise rejection counts once. After 20 reports, rates from 1% trigger a warning and rates from 5% are critical. The script can miss early errors and failed page loads. The receiver accepts a bounded JSON body of up to 128 bytes and checks the store, origin, request headers and numeric ranges. Each accepted measurement uses one atomic update. At most 3,600 visits per store per UTC hour contribute to the counters. Untrusted clients can submit false samples. Apply a rate limit to the beacon route at the edge for inbound traffic control.

### Detect a slowdown before an absolute threshold is crossed

Enable **Detect unusual slowdowns** alongside at least one source of timings. The module compares application response time, HTTPS latency and browser LCP, INP and TTFB independently by store. It reads up to 12 scheduled snapshots from the preceding 48 hours in one query. Manual and CLI scans can evaluate the baseline but cannot train it. At least six positive numeric observations of a signal are needed.

The alert limit equals the recent median plus the largest of 50 ms, 30% of that median or three median absolute deviations. The limit rounds up to a tenth of a millisecond. A stable 200 ms history therefore warns at 260 ms. The number in each baseline finding is the limit. The current timing is shown in its evidence. Browser values are histogram bounds and adjacent scans can share underlying observations.

A scheduled warning holds its threshold while recent scheduled history contains that breach as the most recent measured baseline result. An unknown observation cannot close an incident. A measured value below the held limit allows recovery. If all relevant evidence ages out of the window, the module needs fresh observations to establish the limit again. A disabled or missing source cannot prove recovery.

### Check the secure storefront and access policy

The optional HTTPS probe runs for every enabled view, including manual and CLI scans. It issues a GET to the configured secure base URL, verifies TLS and stops at the final response headers. A redirect is a warning. HTTP 4xx or 5xx, failure to obtain a response and TLS failure are critical. A restricted destination or unsupported environment is unknown. The certificate becomes critical at half the selected warning period rounded down, limited to 1–7 days. Expiry is unknown if the client cannot read the verified leaf certificate.

Only public DNS names with an HTTPS path on port 443 are eligible. No embedded credentials, query strings, IP literals or fragments are permitted. DNS answers are validated and pinned. The client follows no redirect and uses no proxy. Each transfer has a 1.5 second connect limit and three second transfer limit. System DNS lookup occurs separately and can take longer. Latency is measured from the Magento host. Multiple stores add sequential network time. A host blocked from reaching its public address can give a misleading result. Monitor outages independently from outside the application.

**Review Admin access settings and activity** reports the native two-factor module state, lockout settings, sessions over an hour, active accounts, current lockouts, active accounts created in the past 24 hours and active accounts with no recorded login for more than 90 days. No account names or addresses enter the report. An enabled module does not establish enrollment. Review identity-provider controls separately.

## 5. Compare scans and manage alerts

The dashboard uses saved evidence. Opening it does not initiate a new scan. The chart shows issue counts across up to 48 reports ending at the selected scan. Choose a bar, pick a date from the ID suggestions or enter retained report IDs in **History and comparison**. Without an explicit comparison ID, the preceding scan is used. A missing check appears separately from a recovery.

The comparison tracks Magento and PHP versions, deployment mode, enabled module names, identifiable non-core Composer module release versions, the full-page cache selection, asynchronous email, store theme IDs, HTTPS flags and diagnostic thresholds. It does not inspect arbitrary files or capture a complete configuration. A simultaneous change is a lead to investigate. The scan origin matters because command-line PHP and web PHP can have different settings.

Use **Worsened** and **Recovered** to isolate status changes. **Recurring issues** requires warnings or critical findings in three or more consecutive saved scans, including manual runs. The streak looks back up to 12 scans. Missing observations interrupt it. A slower timing requires an increase of at least 30% and 50 ms against the chosen baseline. Review the sample sizes, measurement bands and traffic mix before attributing a slowdown to a release.

Expanded checks build their trend links on demand from up to 12 recent observations. Trend records over 512 KiB are skipped. The same limit applies to full legacy reports without a separate trend record. Their complete reports remain accessible by ID.

Only scheduled scans deliver alerts. Email and webhooks are optional and have independent delivery state. The first delivery includes qualifying existing issues. Later scans compare with the last successfully submitted status for each store and check. Unchanged issues are suppressed unless reminders are enabled. A failed transport does not advance that state. Unknown and absent checks never produce a recovery. A new destination inherits its channel's existing state. Only a successful email handoff or a 2xx webhook response advances that channel. If one fails, the other is still attempted. The next scheduled scan reevaluates outstanding changes. A delivery error can leave a saved scan and an error in the Magento cron log.

The webhook receives JSON batches of up to 200 changes. It includes numeric scope IDs in the keys and omits titles, evidence, credentials, recipient addresses and customer data. Use a receiver that accepts this payload and treats retries idempotently.

```json
{"scan_id":42,"created_at":"2026-03-01 09:00:00","changes":{"2:https_status":"critical"}}
```

The optional daily email includes complete counts and up to ten additional visible issues, alongside any due notifications. Individual pauses suppress detail. During planned maintenance, the module holds new warnings and warning reminders. Critical alerts, critical reminders, improvements from critical, recovery notices and the scheduled summary continue. The end time is exclusive. A warning that clears within the window produces no delayed incident.

Use **Pause alert** on the newest report for one hour, one day or seven days. Checks continue during the pause. Resume manually or let the pause expire. At the next scheduled scan, an outstanding change is compared with the last delivered status. Check that the general sender and mail transport work before relying on alerts.

### Follow an incident to recovery

Open **Incident history**. Each store and check can have one open incident. A saved warning or critical result starts an episode. Further problem observations update the last-seen time and count. The first, last and recovery scan links open the corresponding finding when the report is still retained. A label replaces an expired link.

- **Needs review** lists current problems without acknowledgment. **Acknowledge** records a shared timestamp. Use **Return to review** to undo this status. An escalation from warning to critical clears the acknowledgment. A stale action cannot acknowledge a different scan or a new episode.
- **Missing evidence** lists open issues absent or unknown in the latest saved report. The issue stays open until a measured pass or the retention limit. Unknown results do not increment the problem count.
- **Recovered** includes only episodes with a measured pass. A later recurrence starts a new episode. Mean observed time to recovery averages elapsed minutes between the first problem observation and the confirming pass. This interval includes measurement gaps and cannot establish actual downtime.
- The search and scope apply to the totals and list. State tabs narrow the list further. The ledger displays up to 25 episodes per page. Scheduled, Admin and saved CLI scans update it. A no-save check leaves it unchanged.

A delivery warning on the report names a failed channel and the last failure time. The marker clears after that channel next submits a notification successfully. An alert might no longer be due by the next scan. Check the transport independently if a warning persists.

## 6. Monitor through the CLI

Use the Magento filesystem owner. The first command saves a baseline. The others demonstrate no-save checks, store filtering, a scheduler heartbeat and Prometheus text output.

```sh
php bin/magento kramkit:health:check
php bin/magento kramkit:health:check --no-save --json
php bin/magento kramkit:health:check --no-save --store=2 --fail-on=warning
php bin/magento kramkit:health:check --latest --max-age=45 --json
php bin/magento kramkit:health:check --latest --prometheus
```

**Store filtering** applies to the reported results and exit status. A fresh saved scan always covers every active store. Store 0 selects only shared checks. A positive ID includes that store and shared checks.

**Heartbeat monitoring** should run independently of Magento cron. The latest option reads only a scheduled scan. A recent manual scan cannot hide a stalled scheduler. Monitor both the process exit and the output. If Magento cannot start or its database is unavailable, an independent uptime check is still needed.

**Release comparison** uses an earlier saved scan ID. Replace 123 with the baseline from your environment. Use the same execution context on both sides.

```sh
php bin/magento kramkit:health:check --no-save --compare=123 --regressions-only --fail-on=warning --json
```

| Exit | Meaning |
| --- | --- |
| 0 | No result met the selected failure condition. A regression-only comparison can pass with unchanged existing issues. |
| 1 | At least one finding met the failure threshold. Critical is the default. Warning includes critical. Unknown includes every non-passing status. |
| 2 | The command could not evaluate reliably, a scheduled scan was absent or stale, arguments were invalid, or the regression comparison lost coverage. |

With regression-only mode, a check that disappears or becomes unknown after a known result counts as lost coverage. Review expected scope changes before accepting a new baseline. Without that mode, comparison adds context while the ordinary absolute thresholds still apply.

Prometheus output uses numeric levels 0 for passed, 1 for unknown, 2 for warning and 3 for critical. Measurements carry a unit label. The timestamp and stale gauge identify old reports. Only replace a collector file after validating the output. An exit of 1 can accompany valid metrics. The module adds no public monitoring endpoint.

### Enforce a latency budget

```sh
php bin/magento kramkit:health:check --no-save --compare=123 --regressions-only --max-slowdown=30 --json
```

Choose 1–1,000 percent. The gate checks mean application time, HTTPS latency and browser LCP, INP and TTFB for the same store and signal. It requires a measurable positive baseline and an increase of at least 50 ms. A breach returns 1 even if the status stayed green. An absent baseline timing or missing previously measured timing returns 2. Compare like traffic windows. Histogram values represent upper bounds.

### Read the heartbeat from a monitor

Use an authorized Magento integration over HTTPS with the dedicated heartbeat permission. Request **GET /rest/V1/kramkit/health/heartbeat** through your normal authenticated Magento API client. The service reads only the most recent scheduled summary. It returns an enabled flag, interval in minutes, age in seconds, overdue flag, status counts and the measured pass percentage. Age is −1 before the first scheduled scan. A percentage of −1 means there are no measured results. An enabled schedule is overdue after three intervals or if no scheduled scan exists. The CLI uses the same default age limit and accepts an explicit override. Also alert on a disabled schedule, an unreachable endpoint and authentication failures.

## 7. Data, maintenance and extensions

The module stores report rows in **kramkit_health_scan**, incident history in **kramkit_health_incident**, notification state in **kramkit_health_alert** and optional aggregate counters in **kramkit_health_traffic** and **kramkit_health_browser**. Magento table prefixes are respected. Traffic and browser buckets older than 48 hours and reports beyond retention are removed in batches of up to 1,000 per table per saved scan. Recovered incidents expire from the time of recovery. Open incidents expire after the retention period without a fresh problem observation. Expiry is separate from confirmed recovery. Old inactive alert states are pruned. Open notification states are kept to avoid duplicate alerts. Pausing all saved scans also pauses cleanup.

Reports include technical facts, store IDs and business counts. The Admin download omits the full enabled-module and package inventories. CLI comparison can name changed modules. Review every report before sharing. Grant access only to trusted staff. No diagnostic endpoint or third-party analytics account is required.

To extend the check set, implement **KramKit\StoreHealth\Api\ProbeInterface** in a separate module. Register the provider in the **probes** array of **KramKit\StoreHealth\Model\Collector** through Magento dependency injection. Return an empty list for inapplicable scopes. Use a unique lowercase check key, one of the four statuses, translatable evidence and guidance, and an optional numeric value with a stable unit. Return only non-sensitive information. Never put raw exceptions, customer records or credentials into a finding.

Before removing the module, stop scheduled scans, turn off sampling and preserve any needed reports. Review declarative schema changes and back up the five tables before running a deployment that disables or removes the module. A schema upgrade can remove module-owned data. Restore the matching code and database backup together if rollback is needed.
