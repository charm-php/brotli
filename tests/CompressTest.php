<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

use Charm\Brotli\Brotli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CompressTest extends TestCase
{
    /** @return array<string, string> */
    public static function inputs(): array
    {
        $in = [];
        foreach (['empty', 'one', 'tiny', 'prose', 'prose-small', 'html', 'mixed', 'numbers', 'random', 'binary', 'runs', 'utf8'] as $n) {
            $in[$n] = Inputs::get($n);
        }
        $in['zeros 100000'] = str_repeat("\0", 100000);
        $in['byte ramp'] = str_repeat(implode('', array_map('chr', range(0, 255))), 40);
        $in['two symbols'] = str_repeat("ab", 777) . 'c';
        $in['three symbols'] = str_repeat("abcab", 333);
        $in['four symbols'] = implode('', array_map(static fn (int $i): string => 'abcd'[($i * $i) % 4 ^ ($i >> 3) % 3 & 3], range(0, 3999)));
        $in['all bytes, skewed'] = implode('', array_map(static fn (int $i): string => chr(intdiv((($i * 7919) % 65536) ** 2, 16777216) % 256), range(0, 9999)));
        $in['2 MB text'] = substr(Inputs::get('big'), 0, 2000000);
        return $in;
    }

    /** @return array<string, array{string}> */
    public static function names(): array
    {
        $cases = [];
        foreach (array_keys(self::inputs()) as $n) {
            $cases[$n] = [$n];
        }
        return $cases;
    }

    #[DataProvider('names')]
    public function testRoundTrip(string $name): void
    {
        $in = self::inputs()[$name];
        $br = Brotli::compress($in);
        $this->assertTrue($in === Brotli::decompress($br), "round trip of $name");
    }

    public function testCompressesRepetitiveInput(): void
    {
        $in = self::inputs()['prose'];
        $this->assertLessThan(strlen($in) * 0.6, strlen(Brotli::compress($in)));
        $this->assertLessThan(30, strlen(Brotli::compress(str_repeat('abc', 100000))));
    }

    public function testIncompressibleInputIsStoredWithSmallOverhead(): void
    {
        $in = self::inputs()['random'];
        $br = Brotli::compress($in);
        $this->assertLessThan(strlen($in) + 10, strlen($br));
    }

    public function testEmptyInput(): void
    {
        $this->assertSame('', Brotli::decompress(Brotli::compress('')));
        $this->assertLessThan(4, strlen(Brotli::compress('')));
    }

    public function testInputOverOneMetaBlockHasSeveral(): void
    {
        // 16 MiB + a little: two meta-blocks (the second refers back into the first)
        $in = str_repeat(Inputs::get('prose-small'), 2900) . 'end';
        $this->assertGreaterThan(1 << 24, strlen($in));
        $br = Brotli::compress($in);
        $this->assertTrue($in === Brotli::decompress($br));
    }

    public function testIncompressibleSecondMetaBlockIsStored(): void
    {
        mt_srand(77);
        $tail = '';
        for ($i = 0; $i < 70000; $i++) {
            $tail .= chr(mt_rand(0, 255));
        }
        $in = str_repeat('a', (1 << 24)) . $tail; // block 1: one run; block 2: random, stored, then the empty last block
        $br = Brotli::compress($in);
        $this->assertTrue($in === Brotli::decompress($br));
        $this->assertGreaterThan(70000, strlen($br));
    }
}
