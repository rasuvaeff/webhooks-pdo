# Changelog

## 0.2.1 — 2026-12-31

- **Fixed:** an error text the database refuses made a webhook go out for ever. A receiver's response cut inside a character, or longer than 65,535 bytes on MySQL and MariaDB, made `save()` and `markFailed()` throw, so the attempt never counted. The text is made to fit the column now: invalid UTF-8 becomes U+FFFD, on PostgreSQL a NUL byte too, and MySQL and MariaDB get the first 65,535 bytes (#7).
- **Fixed:** on SQLite a refused `COMMIT` ("database is locked") left the transaction open: everything the process wrote afterwards joined it and was lost with the connection. The transaction is rolled back now, and an error of the rollback no longer replaces the failure that caused it (#7).
- **Fixed:** on PostgreSQL an id, an event, a URL or a nonce with a NUL byte was cut at the byte without an error, so a new nonce could be refused as a replay. Such a value is refused with `InvalidArgumentException` (#7).
- **Fixed:** with emulated prepares on PostgreSQL a statement the driver refused counted as done: `save()` returned `true` with nothing stored, and a new nonce was reported as a replay. That is a `PDOException` now (#7).
- **Fixed:** `claimReady()` could answer with an empty list after five lost rounds while deliveries were ready. It tries up to 100 times; inside the caller's transaction the limit stays at five (#7).
- **Tests:** a deterministic simulation of three workers on one SQLite table: leases that run out during a delivery, crashes, retries.

## 0.2.0 — 2026-12-25

- **Breaking: needs `rasuvaeff/webhooks` ^1.0.** `save()`, `markDelivered()` and `markFailed()` of `PdoWebhookDeliveryStorage` return `bool`: whether the write landed. On MySQL and MariaDB a `save()` that changes nothing still answers `true` while the lease holds — those servers count changed rows, not matched ones, so the storage looks the lease up in that case.
- The contract suite is `rasuvaeff/webhooks-testing` ^0.2: 48 scenarios.

## 0.1.0 — 2026-12-25

- Initial release: `PdoWebhookDeliveryStorage` and `PdoNonceStorage` for `rasuvaeff/webhooks` ^0.1 on SQLite, MySQL, MariaDB and PostgreSQL over a plain `PDO` connection, and `WebhookSchema` with the DDL of both tables, whose rows `rasuvaeff/yii3-webhooks-db` reads and writes too. Keys are compared byte for byte on every database.
