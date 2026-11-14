<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

use Charm\Brotli\Brotli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Cross-checks against libbrotli, in both directions. Skipped when python3 or libbrotli is missing. */
final class CliTest extends TestCase
{
    protected function setUp(): void
    {
        if (!Cli::available()) {
            $this->markTestSkipped('python3 with libbrotli is not available: cross-checks against the reference implementation skipped.');
        }
    }

    /** @return array<string, array{string}> */
    public static function names(): array
    {
        return CompressTest::names();
    }

    #[DataProvider('names')]
    public function testReferenceDecoderAcceptsOurOutput(string $name): void
    {
        $in = CompressTest::inputs()[$name];
        $out = Cli::decompress(Brotli::compress($in));
        $this->assertNotNull($out, "libbrotli rejected our stream for $name");
        $this->assertTrue($in === $out, "libbrotli returned other bytes for $name");
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function settings(): array
    {
        $s = [];
        foreach ([0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11] as $q) {
            $s["quality $q"] = ['quality' => $q];
        }
        foreach ([10, 12, 16, 18, 20, 22, 24] as $w) {
            $s["lgwin $w"] = ['quality' => 6, 'lgwin' => $w];
        }
        $s['font mode'] = ['quality' => 9, 'mode' => 2];
        $s['text mode'] = ['quality' => 11, 'mode' => 1];
        $s['lgblock 16'] = ['quality' => 9, 'lgblock' => 16];
        $s['lgblock 17, q11'] = ['quality' => 11, 'lgblock' => 17, 'lgwin' => 18];
        $s['npostfix 2, ndirect 24'] = ['quality' => 11, 'npostfix' => 2, 'ndirect' => 24];
        $s['npostfix 3, ndirect 8'] = ['quality' => 10, 'npostfix' => 3, 'ndirect' => 8];
        $s['no context modeling'] = ['quality' => 11, 'disable_literal_context_modeling' => true];
        $s['flush every 100 bytes'] = ['quality' => 5, 'flush_every' => 100];
        $s['flush every 2000 bytes, q11'] = ['quality' => 11, 'flush_every' => 2000];
        $cases = [];
        foreach ($s as $name => $p) {
            $cases[$name] = [$p];
        }
        return $cases;
    }

    /** @param array<string, mixed> $params */
    #[DataProvider('settings')]
    public function testOurDecoderOnTheReferenceCompressor(array $params): void
    {
        $failures = [];
        foreach (CompressTest::inputs() as $name => $in) {
            if (strlen($in) > 600000 && ($params['quality'] ?? 11) >= 10) {
                continue; // (slow in the reference at the top levels)
            }
            $br = Cli::compress($in, $params);
            try {
                if (Brotli::decompress($br) !== $in) {
                    $failures[] = "$name: wrong output";
                }
            } catch (\Throwable $e) {
                $failures[] = "$name: " . get_class($e) . ': ' . $e->getMessage();
            }
        }
        $this->assertSame([], $failures, json_encode($params));
    }

    public function testTheReferenceRefusesWhatWeRefuse(): void
    {
        $br = Cli::compress(Inputs::get('prose-small'), ['quality' => 5]);
        foreach ([substr($br, 0, -1), $br . "\0", '', "\x86"] as $bad) {
            $this->assertNull(Cli::decompress($bad));
            try {
                Brotli::decompress($bad);
                $this->fail('accepted');
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRandomlyDamagedStreamsGetTheSameVerdict(): void
    {
        mt_srand(2024);
        $names = ['q1-mixed', 'q5-html', 'q9-prose', 'q11-prose', 'q11-binary', 'flush1000-q5', 'post2-direct8-q11', 'nocm-q9', 'q0-prose', 'lgwin10'];
        $names = array_values(array_filter($names, static fn (string $n): bool => is_file(__DIR__ . "/fixtures/$n.br")));
        $this->assertNotEmpty($names);
        $mismatch = [];
        for ($i = 0; $i < 400; $i++) {
            $s = (string) file_get_contents(__DIR__ . '/fixtures/' . $names[$i % count($names)] . '.br');
            $n = strlen($s);
            $pos = $i % 3 === 0 ? mt_rand(0, min(60, $n - 1)) : mt_rand(0, $n - 1);
            $s[$pos] = chr(ord($s[$pos]) ^ (1 << mt_rand(0, 7)));
            $ref = Cli::decompress($s);
            try {
                $ours = Brotli::decompress($s);
            } catch (\UnexpectedValueException) {
                $ours = null;
            }
            if ($ref !== $ours) {
                $mismatch[] = "case $i: " . ($ref === null ? 'we accept what libbrotli rejects' : ($ours === null ? 'we reject what libbrotli accepts' : 'different bytes'));
            }
        }
        $this->assertSame([], $mismatch);
    }
}
