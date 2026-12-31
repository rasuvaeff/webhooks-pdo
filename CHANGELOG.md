# Changelog

## Unreleased

- **Tests:** a deterministic simulation of three workers on one SQLite table: leases that run out during a delivery, crashes, retries.

## 0.2.0 — 2026-12-25

- **Breaking: needs `rasuvaeff/webhooks` ^1.0.** `save()`, `markDelivered()` and `markFailed()` of `PdoWebhookDeliveryStorage` return `bool`: whether the write landed. On MySQL and MariaDB a `save()` that changes nothing still answers `true` while the lease holds — those servers count changed rows, not matched ones, so the storage looks the lease up in that case.
- The contract suite is `rasuvaeff/webhooks-testing` ^0.2: 48 scenarios.

## 0.1.0 — 2026-12-25

- Initial release: `PdoWebhookDeliveryStorage` and `PdoNonceStorage` for `rasuvaeff/webhooks` ^0.1 on SQLite, MySQL, MariaDB and PostgreSQL over a plain `PDO` connection, and `WebhookSchema` with the DDL of both tables, whose rows `rasuvaeff/yii3-webhooks-db` reads and writes too. Keys are compared byte for byte on every database.
