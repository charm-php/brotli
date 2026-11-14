<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

use Charm\Brotli\Brotli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Damaged streams (fixed seeds): truncations and bit flips. The only allowed outcomes are \UnexpectedValueException or a returned string;
 * a PHP warning or notice anywhere is a failure (the error handler below turns it into an exception that is not a \UnexpectedValueException).
 */
final class CorruptionTest extends TestCase
{
    private const ITERATIONS = 1500;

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

    /** @return array<string, array{string, int}> */
    public static function streams(): array
    {
        return [
            'q1 mixed' => ['q1-mixed', 1],
            'q5 html' => ['q5-html', 2],
            'q9 prose' => ['q9-prose', 3],
            'q11 prose' => ['q11-prose', 4],
            'q11 binary, NPOSTFIX 2' => ['post2-direct4-binary', 5],
            'many meta-blocks (flush every 333 bytes)' => ['flush333-q9', 6],
            'q11 without context modeling' => ['nocm-q11', 7],
            'uncompressed meta-blocks' => ['q11-random', 8],
        ];
    }

    #[DataProvider('streams')]
    public function testDamagedReferenceStreams(string $fixture, int $seed): void
    {
        $this->damage((string) file_get_contents(__DIR__ . "/fixtures/$fixture.br"), $seed, self::ITERATIONS);
    }

    public function testDamagedStreamsFromOurCompressor(): void
    {
        $this->damage(Brotli::compress(Inputs::get('prose-small')), 9, self::ITERATIONS);
    }

    private function damage(string $br, int $seed, int $iterations): void
    {
        mt_srand($seed);
        $n = strlen($br);
        $allowed = 0;
        for ($i = 0; $i < $iterations; $i++) {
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
                    $p = mt_rand(0, min(80, $n - 1)); // headers and trees
                    $s[$p] = chr(ord($s[$p]) ^ (1 << mt_rand(0, 7)));
                    break;
                default:
                    for ($k = mt_rand(2, 6); $k--;) {
                        $p = mt_rand(0, $n - 1);
                        $s[$p] = chr(mt_rand(0, 255));
                    }
            }
            try {
                Brotli::decompress($s, 1 << 22);
            } catch (\UnexpectedValueException) {
                // refused: fine
            }
            $allowed++;
        }
        $this->assertSame($iterations, $allowed);
    }

    public function testEveryTruncationOfASmallStreamIsRefused(): void
    {
        $streams = [
            (string) file_get_contents(__DIR__ . '/fixtures/q11-one.br'),
            (string) file_get_contents(__DIR__ . '/fixtures/flush1-tiny.br'),
            (string) file_get_contents(__DIR__ . '/fixtures/q5-one.br'),
            Brotli::compress(Inputs::get('tiny')),
            Brotli::compress(Inputs::get('prose-small')),
        ];
        foreach ($streams as $f => $br) {
            for ($n = 0; $n < strlen($br); $n++) {
                try {
                    $out = Brotli::decompress(substr($br, 0, $n));
                    $this->fail("stream $f cut to $n of " . strlen($br) . ' bytes decoded (to ' . strlen($out) . ' bytes)');
                } catch (\UnexpectedValueException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function testRandomBytesNeverWarn(): void
    {
        mt_srand(99);
        for ($i = 0; $i < 3000; $i++) {
            $s = '';
            for ($k = mt_rand(1, 60); $k--;) {
                $s .= chr(mt_rand(0, 255));
            }
            try {
                Brotli::decompress($s, 1 << 20);
            } catch (\UnexpectedValueException) {
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testCallersErrorHandlerIsRestored(): void
    {
        $handler = static function (): bool {
            return false;
        };
        restore_error_handler();
        $prev = set_error_handler($handler);
        try {
            Brotli::decompress("\x06");
            try {
                Brotli::decompress("\xff");
            } catch (\UnexpectedValueException) {
            }
            $cur = set_error_handler(static fn (): bool => false);
            restore_error_handler();
            $this->assertSame($handler, $cur);
        } finally {
            restore_error_handler();
            set_error_handler(static function (int $no, string $str, string $file, int $line): never {
                throw new \ErrorException($str, 0, $no, $file, $line);
            });
        }
    }
}
