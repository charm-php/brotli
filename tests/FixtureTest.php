<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

use Charm\Brotli\Brotli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The decoder on streams written by libbrotli (committed in tests/fixtures; no Python or libbrotli is needed to run this). */
final class FixtureTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{string}> */
    public static function fixtures(): array
    {
        $cases = [];
        foreach (self::manifest() as $name => $_) {
            $cases[$name] = [$name];
        }
        return $cases;
    }

    #[DataProvider('fixtures')]
    public function testGeneratedPlaintextIsTheOneTheFixtureWasMadeFrom(string $name): void
    {
        $m = self::manifest()[$name];
        $plain = Inputs::get($m['input']);
        $this->assertSame($m['bytes'], strlen($plain));
        $this->assertSame($m['sha256'], hash('sha256', $plain), 'tests/Inputs.php no longer generates the fixture plaintext');
    }

    #[DataProvider('fixtures')]
    public function testDecodesToThePlaintext(string $name): void
    {
        $br = file_get_contents(__DIR__ . "/fixtures/$name.br");
        $this->assertNotFalse($br);
        $this->assertTrue(Inputs::get(self::manifest()[$name]['input']) === Brotli::decompress($br), "$name.br decoded to other bytes");
    }

    public function testFixtureSetCoversTheSettingsThatMatter(): void
    {
        $m = self::manifest();
        $have = array_keys($m);
        for ($q = 0; $q <= 11; $q++) {
            $this->assertContains("q$q-prose", $have);
        }
        for ($w = 10; $w <= 24; $w++) {
            $this->assertContains("lgwin$w", $have);
        }
        foreach (['mode0', 'mode1', 'mode2', 'lgblock16-q11', 'lgblock24-q11', 'nocm-q11', 'flush1-tiny', 'flush-empty', 'q11-empty', 'q0-one', 'q11-random',
            'big-q11', 'post3-direct24', 'post1-direct30', 'q11-utf8'] as $name) {
            $this->assertContains($name, $have);
        }
        $this->assertGreaterThan(2000000, $m['big-q1']['bytes']);
    }

    public function testRandomDataIsStoredInUncompressedMetaBlocks(): void
    {
        // libbrotli stores incompressible data: the stream is about as long as the data
        $m = self::manifest()['q11-random'];
        $this->assertLessThan($m['bytes'] + 30, $m['size']);
        $this->assertGreaterThan($m['bytes'], $m['size']);
    }
}
