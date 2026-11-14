<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

use Charm\Brotli\Internal\Decoder;
use PHPUnit\Framework\TestCase;

/** All 121 transforms on words of assorted shapes against libbrotli's BrotliTransformDictionaryWord (tests/fixtures/transforms.json). */
final class TransformTest extends TestCase
{
    public function testEveryTransformOfEveryWord(): void
    {
        $f = json_decode((string) file_get_contents(__DIR__ . '/fixtures/transforms.json'), true, 512, JSON_THROW_ON_ERROR);
        $wrong = [];
        $n = 0;
        foreach ($f['results'] as $key => $hex) {
            [$tid, $w] = array_map('intval', explode(':', $key));
            $word = (string) hex2bin($f['words'][$w]);
            if (bin2hex(Decoder::transform($word, $tid)) !== $hex) {
                $wrong[] = "transform $tid of " . $f['words'][$w];
            }
            $n++;
        }
        $this->assertSame(121 * count($f['words']), $n);
        $this->assertSame([], $wrong);
    }

    public function testUppercaseRules(): void
    {
        // transform 9: UppercaseFirst; 44: UppercaseAll (no prefix, no suffix)
        $this->assertSame('Hello', Decoder::transform('hello', 9));
        $this->assertSame("\xC3\x89cole", Decoder::transform("\xC3\xA9cole", 9)); // é -> É: the second byte of a 2-byte sequence
        $this->assertSame("\xC3", Decoder::transform("\xC3", 9), 'a write past the end of the word is dropped');
        $this->assertSame('HELLO WORLD', Decoder::transform('hello world', 44));
    }
}
