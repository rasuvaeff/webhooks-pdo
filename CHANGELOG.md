# Changelog

## 0.1.0 — 2026-12-25

- Initial release: `PdoWebhookDeliveryStorage` and `PdoNonceStorage` for `rasuvaeff/webhooks` ^0.1 on SQLite, MySQL, MariaDB and PostgreSQL over a plain `PDO` connection, and `WebhookSchema` with the DDL of both tables, whose rows `rasuvaeff/yii3-webhooks-db` reads and writes too. Keys are compared byte for byte on every database.
