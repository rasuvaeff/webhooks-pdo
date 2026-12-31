<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Internal;

/**
 * UTF-8 repairs without ext-mbstring.
 *
 * @internal
 */
final readonly class Utf8
{
    /**
     * Every invalid sequence replaced with U+FFFD; valid text comes back as is.
     */
    public static function valid(string $text): string
    {
        return htmlspecialchars_decode(htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
    }

    /**
     * At most $bytes bytes of a valid UTF-8 text, never ending inside a character.
     *
     * @param positive-int $bytes
     */
    public static function cut(string $text, int $bytes): string
    {
        // what is left of a character cut in half is dropped
        return htmlspecialchars_decode(
            htmlspecialchars(substr($text, 0, $bytes), ENT_NOQUOTES | ENT_IGNORE, 'UTF-8'),
            ENT_NOQUOTES,
        );
    }
}
