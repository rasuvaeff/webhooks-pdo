<?php

declare(strict_types=1);

/**
 * Prints the DDL of the tables of deliveries and nonces for every supported
 * database, ready to paste into a migration.
 *
 * Usage: php examples/schema.php [delivery table] [nonce table]
 */

use Rasuvaeff\WebhooksPdo\WebhookSchema;

require dirname(__DIR__) . '/vendor/autoload.php';

$deliveryTable = $argv[1] ?? 'webhook_deliveries';
$nonceTable = $argv[2] ?? 'webhook_nonces';

foreach (['sqlite' => 'SQLite', 'mysql' => 'MySQL and MariaDB', 'pgsql' => 'PostgreSQL'] as $driver => $title) {
    echo "-- {$title}\n";

    foreach (WebhookSchema::forDriver($driver, $deliveryTable, $nonceTable) as $statement) {
        echo $statement, ";\n";
    }

    echo "\n";
}
