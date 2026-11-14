<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

use Charm\Brotli\Internal\{Decoder, Tables};
use PHPUnit\Framework\TestCase;

final class TablesTest extends TestCase
{
    public function testDictionaryIsTheRfcDictionary(): void
    {
        $d = Decoder::dictionary();
        $this->assertSame(122784, strlen($d));
        $this->assertSame('20e42eb1b511c21806d4d227d07e5dd06877d8ce7b3a817f378f313653f35c70', hash('sha256', $d));
        $this->assertSame($d, Decoder::dictionary());
    }

    public function testDictionaryLayoutMatchesTheSizeTable(): void
    {
        $at = 0;
        for ($len = 4; $len <= 24; $len++) {
            $this->assertSame($at, Tables::OFFSETS[$len], "offset of the words of length $len");
            $at += $len << Tables::SIZE_BITS[$len];
        }
        $this->assertSame(122784, $at);
    }

    public function testTransformTableShape(): void
    {
        $this->assertCount(121, Tables::TRANSFORMS);
        $this->assertSame(['', 0, ''], Tables::TRANSFORMS[0]);
        $this->assertSame(['', 0, ' '], Tables::TRANSFORMS[1]);
        $this->assertSame([' ', 0, ' '], Tables::TRANSFORMS[2]);
        $this->assertSame(['', 12, ''], Tables::TRANSFORMS[3]);
        $this->assertSame(['', 10, ' '], Tables::TRANSFORMS[4]);
        $types = array_unique(array_column(Tables::TRANSFORMS, 1));
        sort($types);
        $this->assertSame(array_values(array_diff(range(0, 20), [19])), $types, "all types but OmitFirst8, which the RFC does not use");
        $this->assertCount(2048, Tables::CONTEXT_LOOKUP);
    }

    public function testTablesAreTheGeneratedOnes(): void
    {
        $t = json_decode((string) file_get_contents(__DIR__ . '/tools/tables.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($t['sizeBitsByLength'], Tables::SIZE_BITS);
        $this->assertSame($t['offsetsByLength'], Tables::OFFSETS);
        $this->assertSame($t['contextLookup'], Tables::CONTEXT_LOOKUP);
        $latin1 = static function (string $s): string {
            $o = '';
            foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
                $o .= chr(strlen($ch) === 1 ? ord($ch) : ((ord($ch[0]) & 0x1F) << 6 | (ord($ch[1]) & 0x3F)));
            }
            return $o;
        };
        $this->assertSame(
            array_map(static fn (array $x): array => [$latin1($x[0]), $x[1], $latin1($x[2])], $t['transforms']),
            Tables::TRANSFORMS,
            'src/Internal/Tables.php is stale: run tests/tools/generate-tables.php',
        );
        $this->assertSame(["\xC2\xA0", 0, ''], Tables::TRANSFORMS[102], 'prefixes are bytes, not UTF-8 text');
    }
}
