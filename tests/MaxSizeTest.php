<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

use Charm\Brotli\Brotli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MaxSizeTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function fixtures(): array
    {
        $cases = [];
        foreach (['q5-prose', 'q11-prose', 'q0-prose', 'flush1000-q5', 'flush1-tiny', 'q11-random', 'q5-empty', 'flush-empty', 'q11-runs', 'big-q5'] as $n) {
            $cases[$n] = [$n];
        }
        return $cases;
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . "/fixtures/$name.br");
    }

    private static function plainSize(string $name): int
    {
        $m = json_decode((string) file_get_contents(__DIR__ . '/fixtures/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        return $m[$name]['bytes'];
    }

    #[DataProvider('fixtures')]
    public function testExactSizePasses(string $name): void
    {
        $n = self::plainSize($name);
        $this->assertSame($n, strlen(Brotli::decompress(self::fixture($name), $n)));
        $this->assertSame($n, strlen(Brotli::decompress(self::fixture($name), $n + 1000000)));
    }

    #[DataProvider('fixtures')]
    public function testOneByteLessThrows(string $name): void
    {
        $n = self::plainSize($name);
        if ($n === 0) {
            $this->markTestSkipped('nothing to be one byte short of');
        }
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessageMatches('/limit/');
        Brotli::decompress(self::fixture($name), $n - 1);
    }

    public function testZeroLimit(): void
    {
        $this->assertSame('', Brotli::decompress(self::fixture('q5-empty'), 0));
        $this->expectException(\UnexpectedValueException::class);
        Brotli::decompress(self::fixture('q5-one'), 0);
    }

    public function testNegativeLimitIsAProgrammingError(): void
    {
        $this->expectException(\ValueError::class);
        Brotli::decompress(self::fixture('q5-one'), -1);
    }

    public function testNegativeLimitIsCheckedBeforeTheInput(): void
    {
        $this->expectException(\ValueError::class);
        Brotli::decompress('', -5);
    }

    public function testAMetaBlockOverTheLimitIsRefusedBeforeItIsDecoded(): void
    {
        // a header that declares 1 MiB and then nothing: with a small limit that is the limit error, not "truncated"
        $b = (new Bits())->put(0, 1)->put(1, 1)->put(0, 1)->put(1, 2)->put((1 << 20) - 1, 20)->bytes();
        try {
            Brotli::decompress($b, 1000);
            $this->fail('accepted');
        } catch (\UnexpectedValueException $e) {
            $this->assertStringContainsString('limit', $e->getMessage());
        }
        try {
            Brotli::decompress($b);
            $this->fail('accepted');
        } catch (\UnexpectedValueException $e) {
            $this->assertStringNotContainsString('limit', $e->getMessage());
        }
    }

    public function testNoOvershootAcrossMetaBlocks(): void
    {
        // 70 meta-blocks of about 100 bytes: with the limit set one byte under the total, the error comes before the last
        // meta-block is decoded, and a limit equal to the total passes. A hand-made stream: uncompressed meta-blocks of 100 bytes.
        $b = (new Bits())->put(0, 1);
        for ($i = 0; $i < 70; $i++) {
            $b->put(0, 1)->put(0, 2)->put(99, 16)->put(1, 1)->raw(str_repeat(chr(65 + $i % 26), 100));
        }
        $b->put(1, 1)->put(1, 1);
        $s = $b->bytes();
        $this->assertSame(7000, strlen(Brotli::decompress($s, 7000)));
        foreach ([6999, 6900, 100, 99, 0] as $limit) {
            try {
                Brotli::decompress($s, $limit);
                $this->fail("limit $limit accepted");
            } catch (\UnexpectedValueException $e) {
                $this->assertStringContainsString('limit', $e->getMessage());
            }
        }
    }
}
