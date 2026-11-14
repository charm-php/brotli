<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

use Charm\Brotli\{Brotli, Decoder, Encoder};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The incremental Encoder: deterministic output whatever the chunking, flush(), reuse, and the reference decoder. */
final class StreamEncoderTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function inputs(): array
    {
        $cases = [];
        foreach (['empty', 'one', 'tiny', 'prose-small', 'html', 'mixed', 'random', 'binary', 'runs', 'utf8'] as $n) {
            $cases[$n] = [$n];
        }
        return $cases;
    }

    /** @param list<string> $chunks */
    private static function encode(array $chunks, bool $flush = false, int $seed = 1): string
    {
        $e = new Encoder();
        $out = '';
        mt_srand($seed);
        foreach ($chunks as $c) {
            $out .= $e->encode($c);
            if ($flush && mt_rand(0, 2) === 0) {
                $out .= $e->flush();
            }
        }
        return $out . $e->finish();
    }

    #[DataProvider('inputs')]
    public function testOutputDoesNotDependOnTheChunking(string $name): void
    {
        $in = Inputs::get($name);
        $want = self::encode([$in]);
        foreach (Chunks::PATTERNS as $p) {
            $this->assertTrue($want === self::encode(Chunks::split($in, $p, 5)), "$name through $p");
        }
        $this->assertTrue($want === Brotli::compress($in), 'compress() is an Encoder given everything, then finish()');
        $this->assertTrue($in === Brotli::decompress($want));
    }

    public function testChunkingInvarianceAcrossMetaBlockBoundaries(): void
    {
        $in = Inputs::get('big');
        $this->assertGreaterThan(2 * \Charm\Brotli\Internal\Encoder::META, strlen($in));
        $want = self::encode([$in]);
        foreach ([[1 << 20], [(1 << 20) + 1], [999983], [4 << 20]] as [$size]) {
            $this->assertTrue($want === self::encode(str_split($in, $size)), "chunks of $size");
        }
        $this->assertTrue($in === Brotli::decompress($want));
    }

    #[DataProvider('inputs')]
    public function testFlushAtRandomPointsDecodesEverywhere(string $name): void
    {
        $in = Inputs::get($name);
        for ($seed = 1; $seed <= 4; $seed++) {
            $br = self::encode(Chunks::split($in, 'random', $seed), true, $seed);
            $this->assertTrue($in === Brotli::decompress($br), "$name, seed $seed: decompress()");
            $this->assertTrue($in === Chunks::decode(Chunks::split($br, 'random', $seed)), "$name, seed $seed: Decoder");
            if (Cli::available()) {
                $this->assertTrue($in === Cli::decompress($br), "$name, seed $seed: libbrotli");
            }
        }
    }

    public function testEverythingReturnedByFlushDecodesToTheInputSoFar(): void
    {
        $in = Inputs::get('mixed');
        $e = new Encoder();
        $returned = '';
        $given = 0;
        foreach (str_split($in, 7001) as $c) {
            $returned .= $e->encode($c) . $e->flush();
            $given += strlen($c);
            // a Decoder fed everything returned so far outputs all the input given so far, before the stream is ended
            $d = new Decoder();
            $this->assertTrue(substr($in, 0, $given) === $d->decode($returned) . self::unfinished($d), "after $given bytes");
        }
        $this->assertTrue($in === Brotli::decompress($returned . $e->finish()));
    }

    /** What a decoder holds back without the end of the stream: nothing (finish() would throw, as the stream is not ended). */
    private static function unfinished(Decoder $d): string
    {
        try {
            $d->finish();
            return "\0finished";
        } catch (\UnexpectedValueException) {
            return '';
        }
    }

    public function testFlushWithNothingBufferedReturnsNothing(): void
    {
        $e = new Encoder();
        $this->assertSame('', $e->flush());
        $e->encode('abc');
        $this->assertNotSame('', $e->flush());
        $this->assertSame('', $e->flush());
        $this->assertSame('', $e->flush());
    }

    public function testFinishResetsTheEncoder(): void
    {
        $e = new Encoder();
        $first = $e->encode('hello hello hello') . $e->finish();
        $second = $e->encode('hello hello hello') . $e->finish();
        $this->assertSame($first, $second);
        $this->assertSame('hello hello hello', Brotli::decompress($second));
    }

    public function testEmptyInput(): void
    {
        $e = new Encoder();
        $this->assertSame('', $e->encode(''));
        $br = $e->finish();
        $this->assertSame('', Brotli::decompress($br));
        $this->assertSame(Brotli::compress(''), $br);
        $this->assertSame('', Chunks::decode([$br]));
    }

    public function testEncodeReturnsBytesOnlyWhenAMetaBlockIsWritten(): void
    {
        $e = new Encoder();
        $this->assertSame('', $e->encode(str_repeat('a', 1000)));
        $out = $e->encode(random_bytes(1 << 20));
        $this->assertGreaterThan(1000000, strlen($out));
    }

    public function testReferenceDecoderAcceptsTheStream(): void
    {
        if (!Cli::available()) {
            $this->markTestSkipped('python3 with libbrotli is not available');
        }
        foreach (['mixed', 'html', 'random', 'empty'] as $n) {
            $in = Inputs::get($n);
            $this->assertTrue($in === Cli::decompress(self::encode(Chunks::split($in, 'random', 3))), $n);
        }
    }
}
