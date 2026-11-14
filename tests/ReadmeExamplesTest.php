<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

use Charm\Brotli\{Brotli, Decoder, Encoder};
use PHPUnit\Framework\TestCase;

/** The PHP example of the README marked `<!-- example: usage -->` is run; the signature listing is checked against the class. */
final class ReadmeExamplesTest extends TestCase
{
    private static function readme(): string
    {
        return (string) file_get_contents(__DIR__ . '/../README.md');
    }

    public function testUsageExampleRuns(): void
    {
        $this->assertSame(1, preg_match('/<!-- example: usage -->\n```php\n(.*?)\n```/s', self::readme(), $m));
        $data = Inputs::get('prose-small');
        $compressedPage = Brotli::compress($data);
        $uncompressedSize = strlen($data);
        $code = $m[1];
        (static function () use ($code, $data, $compressedPage, $uncompressedSize): void {
            eval($code);
        })();
        $this->addToAssertionCount(1);
    }

    public function testUsageExampleRefusesALargerPageAsTheCommentSays(): void
    {
        $this->assertSame(1, preg_match('/<!-- example: usage -->\n```php\n(.*?)\n```/s', self::readme(), $m));
        $data = Inputs::get('prose-small');
        $code = str_replace('// corrupt or truncated data', 'throw $e; // corrupt or truncated data', $m[1]);
        $compressedPage = Brotli::compress($data);
        $uncompressedSize = strlen($data) - 1;
        $this->expectException(\UnexpectedValueException::class);
        (static function () use ($code, $data, $compressedPage, $uncompressedSize): void {
            eval($code);
        })();
    }

    /** Runs the README example marked `<!-- example: $name -->` with the file names replaced by temporary files. */
    private static function runFileExample(string $name, string $nameFrom, string $nameTo, string $from, string $to): void
    {
        self::assertSame(1, preg_match('/<!-- example: ' . $name . ' -->\n```php\n(.*?)\n```/s', self::readme(), $m));
        $code = str_replace(["'$nameFrom'", "'$nameTo'"], ['$from', '$to'], $m[1]);
        (static function () use ($code, $from, $to): void {
            eval($code);
        })();
    }

    public function testStreamingDecodeExampleRuns(): void
    {
        $dir = sys_get_temp_dir();
        $br = tempnam($dir, 'brex');
        $txt = tempnam($dir, 'brex');
        try {
            $data = Inputs::get('mixed');
            file_put_contents($br, Brotli::compress($data));
            self::runFileExample('stream-decode', 'data.br', 'data.txt', $br, $txt);
            $this->assertTrue($data === file_get_contents($txt));
        } finally {
            @unlink($br);
            @unlink($txt);
        }
    }

    public function testStreamingEncodeExampleRuns(): void
    {
        $dir = sys_get_temp_dir();
        $br = tempnam($dir, 'brex');
        $txt = tempnam($dir, 'brex');
        try {
            $data = Inputs::get('mixed');
            file_put_contents($txt, $data);
            self::runFileExample('stream-encode', 'data.txt', 'data.br', $txt, $br);
            $this->assertTrue($data === Brotli::decompress((string) file_get_contents($br)));
        } finally {
            @unlink($br);
            @unlink($txt);
        }
    }

    public function testSignatureListingNamesRealMethods(): void
    {
        $this->assertSame(1, preg_match('/```php\nnamespace Charm\\\\Brotli;\n\n(.*?)\n```/s', self::readme(), $listing));
        $classes = ['Brotli' => Brotli::class, 'Decoder' => Decoder::class, 'Encoder' => Encoder::class];
        preg_match_all('/final class (\w+)[^\n]*\n\{(.*?)\n\}/s', $listing[1], $blocks, PREG_SET_ORDER);
        $this->assertSame(array_keys($classes), array_column($blocks, 1));
        $count = 0;
        foreach ($blocks as [, $class, $body]) {
            preg_match_all('/public (static )?function (\w+)\(([^)]*)\)(?:: (\??\w+))?;/', $body, $f, PREG_SET_ORDER);
            $methods = array_filter((new \ReflectionClass($classes[$class]))->getMethods(\ReflectionMethod::IS_PUBLIC), static fn ($m) => !str_starts_with($m->name, '__'));
            $ctor = (new \ReflectionClass($classes[$class]))->getConstructor();
            $declared = count($f);
            $this->assertSame(count($methods) + ($ctor !== null ? 1 : 0), $declared, "$class: the listing and the class have different public methods");
            foreach ($f as $mm) {
                [, $static, $name, $params] = $mm;
                $ret = $mm[4] ?? '';
                $rm = new \ReflectionMethod($classes[$class], $name);
                $this->assertSame($static === 'static ', $rm->isStatic());
                $this->assertSame($name === '__construct' ? '' : $ret, $name === '__construct' ? '' : (string) $rm->getReturnType());
                $this->assertSame($params === '' ? 0 : count(explode(',', $params)), $rm->getNumberOfParameters());
                $count++;
            }
        }
        $this->assertSame(9, $count);
        $this->assertSame(1, preg_match('/\n## Errors\n/', self::readme()));
    }
}
