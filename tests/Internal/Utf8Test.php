<?php

declare(strict_types=1);

namespace Rasuvaeff\WebhooksPdo\Tests\Internal;

use Rasuvaeff\WebhooksPdo\Internal\Utf8;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(Utf8::class)]
final class Utf8Test
{
    #[DataProvider('validProvider')]
    public function leavesValidTextAlone(string $text): void
    {
        Assert::same(Utf8::valid($text), $text);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'markup and entities' => ['<b a="1" b=\'2\'>&amp; &lt; &quot; &#039; &</b>'];
        yield 'every length of a character' => ['aя€😀'];
        yield 'control bytes' => ["a\0b\x07\n"];
    }

    #[DataProvider('invalidProvider')]
    public function replacesWhatIsNotUtf8(string $text, string $expected): void
    {
        Assert::same(Utf8::valid($text), $expected);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'a character cut in half' => ["при\xD0", "при\u{FFFD}"];
        yield 'another encoding' => ["a\xE8b<", "a\u{FFFD}b<"];
    }

    #[DataProvider('cutProvider')]
    public function cutsBetweenCharacters(string $text, int $bytes, string $expected): void
    {
        Assert::same(Utf8::cut($text, $bytes), $expected);
    }

    /**
     * @return iterable<string, array{string, positive-int, string}>
     */
    public static function cutProvider(): iterable
    {
        yield 'shorter' => ['abc', 4, 'abc'];
        yield 'exactly' => ['abя', 4, 'abя'];
        yield 'at a boundary' => ['яя', 2, 'я'];
        yield 'inside a character of two bytes' => ['яя', 3, 'я'];
        yield 'inside a character of four bytes' => ['a😀b', 4, 'a'];
        yield 'nothing fits' => ['😀', 3, ''];
        yield 'plain' => ['abc', 2, 'ab'];
    }
}
