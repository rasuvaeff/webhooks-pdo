<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Exception;

/**
 * A row of the table of deliveries does not describe a delivery: a column is
 * missing, has the wrong type, or holds a value the core rejects.
 *
 * @api
 */
final class InvalidDeliveryRowException extends \UnexpectedValueException {}
