# Examples

| Script | Shows | Needs server? |
|---|---|---|
| `delivery_queue.php` | deliveries queued, claimed, attempted and finished, one of them after a retry; then a nonce accepted once by `ReplayGuard` | No |
| `schema.php` | the DDL of both tables for SQLite, MySQL/MariaDB and PostgreSQL, ready for a migration | No |

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/delivery_queue.php
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/schema.php
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/schema.php app.deliveries app.nonces
```
