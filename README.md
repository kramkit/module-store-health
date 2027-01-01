# KramKit Store Health & Diagnostics

> [Guided demo](https://kramkit.com/extensions/store-health/#demo) · [Screenshots](https://kramkit.com/extensions/store-health/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/store-health/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=store-health)

Version 1.2.0 · Magento 2 · MIT

Run read-only checks of Magento operations and store activity. Compare saved reports, investigate related warnings and use a scheduled heartbeat or a deployment baseline from the command line. The module writes its own history, notification state and optional aggregate response counters.

## Install from the archive

Extract the contents into `app/code/KramKit/StoreHealth` in a development installation. From the Magento root, run the following commands through the normal deployment workflow.

```sh
php bin/magento module:enable KramKit_StoreHealth
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
php bin/magento cache:clean
php bin/magento kramkit:health:check
```

Open **System → Tools → KramKit Store Health & Diagnostics**. Scheduled scans use the default Magento cron group every 15 minutes. Email, webhooks, browser and response sampling, HTTPS probes, access review, checkout review, timing baselines and product audits start off. Configure them under **Stores → Configuration → KramKit → Store Health & Diagnostics**.

## New in 1.2

- Follow a problem from first observation through escalation, acknowledgment and measured recovery. Review missing evidence and time to recovery in **Incident history**.
- Open the next issue, focus a store, pin checks, sort by recurrence, use compact rows and prepare a filtered handoff.
- Detect unusual latency relative to each store's history. A sustained slowdown keeps the original incident threshold until recovery while the preceding breach remains in the observation window.
- Review cart inactivity, canceled orders, delayed holds and dominant log error categories without collecting customer details or raw log text.
- Batch multi-store queries, load only the required report data and build per-row controls on demand.

Upgrades require the normal schema update and a refresh of generated code, routes and static assets. Keep a database backup for rollback. Existing reports remain readable. Incident tracking begins at the first saved scan under 1.2.

The [operator handbook](docs/Handbook.md) explains thresholds, privacy, CLI exit codes, production rollout and troubleshooting. See [verification](docs/Verification.md) for the tested environment and limits, [acceptance plan](docs/Plan.md) for the intended workflow, and [release notes](CHANGELOG.md) for version history.
