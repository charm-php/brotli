<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

use Charm\Brotli\{Brotli, Decoder, Encoder};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The incremental Decoder: chunking never changes the result; the same verdicts and limits as decompress(). */
final class StreamDecoderTest extends TestCase
{
    protected function setUp(): void
    {
        set_error_handler(static function (int $no, string $str, string $file, int $line): never {
            throw new \ErrorException($str, 0, $no, $file, $line);
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . "/fixtures/$name.br");
    }

    /** @return array<string, array{string, string}> every fixture with every split pattern */
    public static function fixtures(): array
    {
        $m = json_decode((string) file_get_contents(__DIR__ . '/fixtures/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $cases = [];
        foreach ($m as $name => $_) {
            foreach (Chunks::PATTERNS as $p) {
                $cases["$name, $p"] = [$name, $p];
            }
        }
        return $cases;
    }

    #[DataProvider('fixtures')]
    public function testEveryFixtureDecodesToThePlaintextWhateverTheChunking(string $name, string $pattern): void
    {
        $br = self::fixture($name);
        $m = json_decode((string) file_get_contents(__DIR__ . '/fixtures/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $want = Inputs::get($m[$name]['input']);
        $this->assertTrue($want === Chunks::decode(Chunks::split($br, $pattern, crc32($name)), null), "$name through $pattern");
    }

    public function testOutputArrivesBeforeTheEndOfTheInput(): void
    {
        // a stream of many meta-blocks: most of the output is returned by decode(), not held until finish()
        $br = self::fixture('flush333-q9');
        $d = new Decoder();
        $got = 0;
        foreach (str_split($br, 997) as $c) {
            $got += strlen($d->decode($c));
        }
        $rest = strlen($d->finish());
        $this->assertGreaterThan(20000, $got);
        $this->assertSame(strlen(Inputs::get('mixed-small')), $got + $rest);
    }

    public function testALongMetaBlockIsDecodedWhileItsInputArrives(): void
    {
        $br = self::fixture('big-q1');
        $d = new Decoder();
        $half = '';
        foreach (str_split(substr($br, 0, intdiv(strlen($br), 2)), 65536) as $c) {
            $half .= $d->decode($c);
        }
        $this->assertGreaterThan(200000, strlen($half), 'the output of the first half of the input should not wait for the whole meta-block');
    }

    public function testEmptyInputIsIncompleteLikeDecompress(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        (new Decoder())->finish();
    }

    public function testEmptyChunksAloneAreIncomplete(): void
    {
        $d = new Decoder();
        $this->assertSame('', $d->decode(''));
        $this->assertSame('', $d->decode(''));
        $this->expectException(\UnexpectedValueException::class);
        $d->finish();
    }

    public function testFinishResetsTheDecoderForAnotherStream(): void
    {
        $d = new Decoder();
        for ($i = 0; $i < 3; $i++) {
            $out = $d->decode(self::fixture('q5-prose')) . $d->finish();
            $this->assertTrue(Inputs::get('prose') === $out);
        }
    }

    public function testFinishAfterAnIncompleteStreamThrowsAndResets(): void
    {
        $d = new Decoder();
        $br = self::fixture('q5-prose');
        $d->decode(substr($br, 0, 100));
        try {
            $d->finish();
            $this->fail('accepted a truncated stream');
        } catch (\UnexpectedValueException) {
        }
        $this->assertTrue(Inputs::get('prose') === $d->decode($br) . $d->finish());
    }

    public function testBytesAfterTheEndThrowAsSoonAsTheyAreSeen(): void
    {
        $br = self::fixture('q5-prose');
        $d = new Decoder();
        $d->decode($br);
        $this->expectException(\UnexpectedValueException::class);
        $d->decode('x');
    }

    public function testBytesAfterTheEndInTheSameChunkThrow(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        (new Decoder())->decode(self::fixture('q5-prose') . 'x');
    }

    public function testBytesAfterTheEndThrowWhenTheStreamEndsInTheChunk(): void
    {
        $br = self::fixture('q5-prose');
        $d = new Decoder();
        $d->decode(substr($br, 0, -3));
        $this->expectException(\UnexpectedValueException::class);
        $d->decode(substr($br, -3) . 'junk');
    }

    public function testEmptyChunksAfterTheEndAreFine(): void
    {
        $d = new Decoder();
        $out = $d->decode(self::fixture('q5-prose'));
        $this->assertSame('', $d->decode(''));
        $this->assertTrue(Inputs::get('prose') === $out . $d->finish());
    }

    public function testLargeWindowExtensionIsRefusedLikeDecompress(): void
    {
        $b = (new Bits())->put(1, 1)->put(0, 3)->put(1, 3)->put(3, 2)->bytes(); // WBITS escape with m == 1
        $this->assertNull(Chunks::oneShot($b));
        foreach (Chunks::PATTERNS as $p) {
            $this->assertNull(Chunks::decode(Chunks::split($b, $p)));
        }
    }

    public function testNegativeMaxSizeIsAProgrammingError(): void
    {
        $this->expectException(\ValueError::class);
        new Decoder(-1);
    }

    // ---- corruption

    /** @return array<string, array{string, int}> */
    public static function damaged(): array
    {
        return [
            'q1 mixed' => ['q1-mixed', 1],
            'q5 html' => ['q5-html', 2],
            'q11 prose' => ['q11-prose', 4],
            'q11 binary, NPOSTFIX 2' => ['post2-direct4-binary', 5],
            'many meta-blocks' => ['flush333-q9', 6],
            'uncompressed meta-blocks' => ['q11-random', 8],
            'lgwin10' => ['lgwin10-q11', 9],
        ];
    }

    #[DataProvider('damaged')]
    public function testDamagedStreamsGetTheVerdictOfDecompressWhateverTheChunking(string $fixture, int $seed): void
    {
        $br = self::fixture($fixture);
        $n = strlen($br);
        mt_srand($seed);
        for ($i = 0; $i < 200; $i++) {
            $s = $br;
            switch ($i % 4) {
                case 0:
                    $s = substr($s, 0, mt_rand(0, $n - 1));
                    break;
                case 1:
                    $p = mt_rand(0, $n - 1);
                    $s[$p] = chr(ord($s[$p]) ^ (1 << mt_rand(0, 7)));
                    break;
                case 2:
                    $p = mt_rand(0, min(80, $n - 1));
                    $s[$p] = chr(ord($s[$p]) ^ (1 << mt_rand(0, 7)));
                    break;
                default:
                    $s .= chr(mt_rand(0, 255));
            }
            $want = Chunks::oneShot($s);
            $pattern = Chunks::PATTERNS[$i % 5 === 1 && strlen($s) > 20000 ? 2 : $i % 5];
            $got = Chunks::decode(Chunks::split($s, $pattern, $seed * 1000 + $i));
            $this->assertSame($want === null, $got === null, "case $i of $fixture ($pattern): the verdicts differ");
            if ($want !== null) {
                $this->assertTrue($want === $got, "case $i of $fixture ($pattern): different output");
            }
        }
    }

    public function testEveryTruncationOfSmallStreamsThrows(): void
    {
        foreach (['q5-one', 'flush1-tiny', 'q11-runs', 'prose-small-q11'] as $f) {
            $br = self::fixture($f);
            for ($k = 0; $k < min(strlen($br), 400); $k++) {
                $this->assertNull(Chunks::decode(Chunks::split(substr($br, 0, $k), 'random', $k)), "$f cut at $k");
            }
        }
    }

    // ---- maxSize

    /** @return array<string, array{string}> */
    public static function limited(): array
    {
        $cases = [];
        foreach (['q5-prose', 'q11-prose', 'flush1000-q5', 'flush1-tiny', 'q11-random', 'q5-empty', 'flush-empty', 'q11-runs', 'big-q5'] as $n) {
            $cases[$n] = [$n];
        }
        return $cases;
    }

    #[DataProvider('limited')]
    public function testMaxSizeThroughTheDecoder(string $name): void
    {
        $m = json_decode((string) file_get_contents(__DIR__ . '/fixtures/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $n = $m[$name]['bytes'];
        $br = self::fixture($name);
        foreach (['random', '4097'] as $p) {
            $chunks = Chunks::split($br, $p, 3);
            $this->assertSame($n, strlen((string) Chunks::decode($chunks, $n)));
            $this->assertSame($n, strlen((string) Chunks::decode($chunks, $n + 1000000)));
            if ($n > 0) {
                $this->assertNull(Chunks::decode($chunks, $n - 1));
            }
        }
    }

    public function testABombFedInSmallChunksIsRefusedAtTheHeader(): void
    {
        // a header that declares a 16 MiB meta-block, then nothing: refused as soon as its length is known
        $b = (new Bits())->put(0, 1)->put(0, 1)->put(2, 2)->put((1 << 24) - 1, 24)->bytes();
        $before = memory_get_usage();
        $d = new Decoder(1000);
        $fed = 0;
        try {
            foreach (str_split($b . str_repeat("\0", 100), 1) as $byte) {
                $fed++;
                $d->decode($byte);
            }
            $this->fail('accepted');
        } catch (\UnexpectedValueException $e) {
            $this->assertStringContainsString('limit', $e->getMessage());
        }
        $this->assertLessThanOrEqual(strlen($b), $fed);
        $this->assertLessThan(1 << 20, memory_get_usage() - $before);
    }

    public function testNoOvershootAcrossMetaBlocks(): void
    {
        // uncompressed meta-blocks of 100 bytes: with the limit one byte under the total, the error comes at the last one
        $b = (new Bits())->put(0, 1);
        for ($i = 0; $i < 70; $i++) {
            $b->put(0, 1)->put(0, 2)->put(99, 16)->put(1, 1)->raw(str_repeat(chr(65 + $i % 26), 100));
        }
        $s = $b->put(1, 1)->put(1, 1)->bytes();
        foreach ([7000, 7000 + 5] as $limit) {
            $this->assertSame(7000, strlen((string) Chunks::decode(Chunks::split($s, 'random', 2), $limit)));
        }
        foreach ([6999, 6900, 99, 0] as $limit) {
            $d = new Decoder($limit);
            $out = 0;
            try {
                foreach (str_split($s, 50) as $c) {
                    $out += strlen($d->decode($c));
                }
                $d->finish();
                $this->fail("limit $limit accepted");
            } catch (\UnexpectedValueException $e) {
                $this->assertStringContainsString('limit', $e->getMessage());
                $this->assertLessThanOrEqual($limit, $out, 'output past the limit was returned');
            }
        }
    }

    // ---- memory

    public function testMemoryStaysNearTheWindowForAStreamOf64MiB(): void
    {
        // a compressed stream of 64 MiB of output (a 20 KB random pattern repeated, one meta-block per MiB; window 4 MiB), decoded in 64 KiB chunks
        $pattern = random_bytes(20000);
        $enc = new Encoder();
        $br = '';
        for ($i = 0; $i < 64; $i++) {
            $br .= $enc->encode(substr(str_repeat($pattern, 60), 0, 1 << 20));
        }
        $br .= $enc->finish();
        unset($enc);
        $this->assertLessThan(4 << 20, strlen($br));
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_peak_usage();
        $d = new Decoder();
        $total = 0;
        foreach (str_split($br, 65536) as $c) {
            $o = $d->decode($c);
            $total += strlen($o);
        }
        $total += strlen($d->finish());
        $this->assertSame(64 << 20, $total);
        $this->assertLessThan(32 << 20, memory_get_peak_usage() - $base, 'peak memory of the decoder over 64 MiB of output');
    }

    public function testMemoryWithATinyWindowAndUncompressedMetaBlocks(): void
    {
        // WBITS 10 (1 KiB window), 64 uncompressed meta-blocks of 1 MiB, fed in 64 KiB pieces and never held whole by the test
        $d = new Decoder();
        memory_reset_peak_usage();
        $base = memory_get_peak_usage();
        $total = 0;
        $block = str_repeat('0123456789abcdef', 1 << 16);
        $first = (new Bits())->put(1, 1)->put(0, 3)->put(2, 3); // WBITS 10
        for ($i = 0; $i < 64; $i++) {
            $head = ($i === 0 ? $first : new Bits())->put(0, 1)->put(1, 2)->put((1 << 20) - 1, 20)->put(1, 1)->bytes();
            $piece = $head . $block;
            foreach (str_split($piece, 65536) as $c) {
                $total += strlen($d->decode($c));
            }
        }
        $total += strlen($d->decode((new Bits())->put(1, 1)->put(1, 1)->bytes()));
        $total += strlen($d->finish());
        $this->assertSame(64 << 20, $total);
        $this->assertLessThan(16 << 20, memory_get_peak_usage() - $base);
    }

    public function testRoundTripThroughTheStreamingPair(): void
    {
        $in = Inputs::get('mixed');
        $enc = new Encoder();
        $dec = new Decoder();
        $out = '';
        foreach (str_split($in, 1234) as $c) {
            $out .= $dec->decode($enc->encode($c));
        }
        $out .= $dec->decode($enc->finish()) . $dec->finish();
        $this->assertTrue($in === $out);
        $this->assertTrue($in === Brotli::decompress(Brotli::compress($in)));
    }
}
