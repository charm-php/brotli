<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

use Charm\Brotli\Brotli;
use PHPUnit\Framework\TestCase;

/** Streams built by hand: the corners of the format that the reference compressor rarely or never writes. */
final class DecompressTest extends TestCase
{
    private static function stream(): Bits
    {
        return (new Bits())->put(0, 1); // WBITS 16
    }

    private static function lastEmpty(Bits $b): string
    {
        return $b->put(1, 1)->put(1, 1)->bytes();
    }

    public function testEmptyStreams(): void
    {
        $this->assertSame('', Brotli::decompress("\x06"));
        $this->assertSame('', Brotli::decompress("\x3b"));
        $this->assertSame('', Brotli::decompress(self::lastEmpty(self::stream())));
    }

    /** @return array<string, array{int, int}> WBITS encodings: [value of the bits, number of bits] */
    public static function windowBits(): array
    {
        return ['16' => [0, 1], '17' => [0b0000001, 7], '18' => [0b0011, 4], '19' => [0b0101, 4], '20' => [0b0111, 4], '21' => [0b1001, 4], '22' => [0b1011, 4],
            '23' => [0b1101, 4], '24' => [0b1111, 4], '10' => [0b0100001, 7], '11' => [0b0110001, 7], '15' => [0b1110001, 7]];
    }

    /** Every WBITS form is accepted; the large-window escape is not. */
    public function testWindowBitsForms(): void
    {
        foreach (self::windowBits() as $name => [$v, $n]) {
            $b = (new Bits())->put($v, $n);
            $this->assertSame('', Brotli::decompress(self::lastEmpty($b)), "WBITS $name");
        }
    }

    public function testLargeWindowEscapeIsRefusedByName(): void
    {
        // WBITS: 1, 000, 001 (m == 1)
        $b = (new Bits())->put(1, 1)->put(0, 3)->put(1, 3);
        try {
            Brotli::decompress(self::lastEmpty($b));
            $this->fail('accepted');
        } catch (\UnexpectedValueException $e) {
            $this->assertStringContainsString('large-window', $e->getMessage());
        }
    }

    public function testEmptyInputIsInvalid(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        Brotli::decompress('');
    }

    public function testBytesAfterTheEndThrow(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessageMatches('/after the end/');
        Brotli::decompress("\x06\x00");
    }

    public function testNonZeroPaddingAfterTheLastMetaBlockThrows(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        Brotli::decompress("\x86");
    }

    public function testMetadataBlocks(): void
    {
        // no skip bytes
        $b = self::stream()->put(0, 1)->put(3, 2)->put(0, 1)->put(0, 2)->align();
        $this->assertSame('', Brotli::decompress(self::lastEmpty($b)));
        // one skip byte: 5 bytes of metadata
        $b = self::stream()->put(0, 1)->put(3, 2)->put(0, 1)->put(1, 2)->put(4, 8)->raw('hello');
        $this->assertSame('', Brotli::decompress(self::lastEmpty($b)));
        // two skip bytes: 300 bytes
        $b = self::stream()->put(0, 1)->put(3, 2)->put(0, 1)->put(2, 2)->put(299 & 255, 8)->put(299 >> 8, 8)->raw(str_repeat('m', 300));
        $this->assertSame('', Brotli::decompress(self::lastEmpty($b)));
        // a metadata block can also be the last meta-block (libbrotli accepts that; RFC 7932 does not forbid it)
        $b = self::stream()->put(1, 1)->put(0, 1)->put(3, 2)->put(0, 1)->put(1, 2)->put(1, 8)->raw('hi');
        $this->assertSame('', Brotli::decompress($b->bytes()));
        // metadata between an uncompressed meta-block and the end
        $b = self::stream()->put(0, 1)->put(0, 2)->put(2, 16)->put(1, 1)->raw('abc')
            ->put(0, 1)->put(3, 2)->put(0, 1)->put(1, 2)->put(0, 8)->raw('z');
        $this->assertSame('abc', Brotli::decompress(self::lastEmpty($b)));
    }

    /** @return array<string, array{string}> */
    public static function badMetadata(): array
    {
        $m = static fn (): Bits => (new Bits())->put(0, 1)->put(0, 1)->put(3, 2);
        return [
            'reserved bit set' => [self::lastEmpty($m()->put(1, 1)->put(0, 2))],
            'last byte of the length is zero' => [self::lastEmpty($m()->put(0, 1)->put(2, 2)->put(5, 8)->put(0, 8)->raw(str_repeat('x', 6)))],
            'non-zero padding' => [self::lastEmpty($m()->put(0, 1)->put(0, 2)->put(1, 1))],
            'metadata past the end of the data' => [$m()->put(0, 1)->put(1, 2)->put(9, 8)->raw('abc')->bytes()],
            'bytes after a last metadata block' => [(new Bits())->put(0, 1)->put(1, 1)->put(0, 1)->put(3, 2)->put(0, 1)->put(0, 2)->bytes() . "\0"],
        ];
    }

    public function testBadMetadataBlocks(): void
    {
        foreach (self::badMetadata() as $name => [$s]) {
            try {
                Brotli::decompress($s);
                $this->fail("accepted: $name");
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUncompressedMetaBlocks(): void
    {
        $b = self::stream()->put(0, 1)->put(0, 2)->put(4, 16)->put(1, 1)->raw('hello')
            ->put(0, 1)->put(0, 2)->put(2 - 1, 16)->put(1, 1)->raw('!?');
        $this->assertSame('hello!?', Brotli::decompress(self::lastEmpty($b)));
    }

    public function testUncompressedMetaBlockErrors(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        // MLEN 5 but only 3 bytes follow
        Brotli::decompress(self::stream()->put(0, 1)->put(0, 2)->put(4, 16)->put(1, 1)->raw('abc')->bytes());
    }

    public function testMlenWithZeroLastNibbleIsAnError(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        // MNIBBLES 5, MLEN - 1 = 0x00010 has a zero last nibble
        Brotli::decompress(self::stream()->put(0, 1)->put(1, 2)->put(0x00010, 20)->put(1, 1)->raw(str_repeat('a', 17))->bytes());
    }

    /**
     * A last meta-block of $mlen bytes with one block type per category, NPOSTFIX 0, NDIRECT 0, context mode 0 and one tree each;
     * the three trees and the commands are written by the callbacks.
     */
    private static function metaBlock(int $mlen, callable $trees): Bits
    {
        $b = self::stream()->put(1, 1)->put(0, 1)->put(0, 2)->put($mlen - 1, 16);
        $b->put(0, 3)->put(0, 2)->put(0, 4)->put(0, 2)->put(0, 1)->put(0, 1);
        $trees($b);
        return $b;
    }

    /** a simple prefix code: NSYM symbols of $w bits */
    private static function simple(Bits $b, int $w, array $syms, int $treeSelect = 0): void
    {
        $b->put(1, 2)->put(count($syms) - 1, 2);
        foreach ($syms as $s) {
            $b->put($s, $w);
        }
        if (count($syms) === 4) {
            $b->put($treeSelect, 1);
        }
    }

    public function testSimpleCodesWithOneToFourSymbols(): void
    {
        // the insert&copy symbol 160: cell 2, insert code 4 (4 literals), copy code 0; it takes no bits as the only symbol
        // literals are coded with a simple code of 1, 2, 3 or 4 symbols
        // NSYM 1: "aaaa", zero bits per literal
        $s = self::metaBlock(4, static function (Bits $b): void {
            self::simple($b, 8, [0x61]);
            self::simple($b, 10, [160]);
            self::simple($b, 6, [0]);
        })->bytes();
        $this->assertSame('aaaa', Brotli::decompress($s));

        // NSYM 2: lengths 1, 1; codes by symbol value: 'a' = 0, 'b' = 1 (the symbols may be given in any order)
        $s = self::metaBlock(4, static function (Bits $b): void {
            self::simple($b, 8, [0x62, 0x61]);
            self::simple($b, 10, [160]);
            self::simple($b, 6, [0]);
            $b->code('0')->code('1')->code('1')->code('0');
        })->bytes();
        $this->assertSame('abba', Brotli::decompress($s));

        // NSYM 3: lengths 1, 2, 2 in the order given: 'c' (first) = 0, then 'a' = 10, 'b' = 11 (ties by symbol value)
        $s = self::metaBlock(4, static function (Bits $b): void {
            self::simple($b, 8, [0x63, 0x62, 0x61]);
            self::simple($b, 10, [160]);
            self::simple($b, 6, [0]);
            $b->code('0')->code('10')->code('11')->code('0');
        })->bytes();
        $this->assertSame('cabc', Brotli::decompress($s));

        // NSYM 4, tree-select 0: lengths 2, 2, 2, 2: a = 00, b = 01, c = 10, d = 11
        $s = self::metaBlock(4, static function (Bits $b): void {
            self::simple($b, 8, [0x64, 0x61, 0x63, 0x62], 0);
            self::simple($b, 10, [160]);
            self::simple($b, 6, [0]);
            $b->code('00')->code('01')->code('10')->code('11');
        })->bytes();
        $this->assertSame('abcd', Brotli::decompress($s));

        // NSYM 4, tree-select 1: lengths 1, 2, 3, 3 in the order given: 'd' = 0, 'c' = 10, then 'a' = 110, 'b' = 111
        $s = self::metaBlock(4, static function (Bits $b): void {
            self::simple($b, 8, [0x64, 0x63, 0x62, 0x61], 1);
            self::simple($b, 10, [160]);
            self::simple($b, 6, [0]);
            $b->code('110')->code('111')->code('10')->code('0');
        })->bytes();
        $this->assertSame('abcd', Brotli::decompress($s));
    }

    public function testSimpleCodeErrors(): void
    {
        $bad = [
            'symbol outside the alphabet' => static function (Bits $b): void {
                self::simple($b, 8, [0x61]);
                self::simple($b, 10, [900]);
                self::simple($b, 6, [0]);
            },
            'duplicate symbol' => static function (Bits $b): void {
                self::simple($b, 8, [0x61, 0x61]);
                self::simple($b, 10, [160]);
                self::simple($b, 6, [0]);
            },
            'last distance symbol' => static function (Bits $b): void {
                self::simple($b, 8, [0x61]);
                self::simple($b, 10, [160]);
                self::simple($b, 6, [63]);
                // (63 is the last symbol of the distance alphabet: accepted)
            },
        ];
        $this->assertSame('aaaa', Brotli::decompress(self::metaBlock(4, $bad['last distance symbol'])->bytes()));
        foreach (['symbol outside the alphabet', 'duplicate symbol'] as $name) {
            try {
                Brotli::decompress(self::metaBlock(4, $bad[$name])->bytes());
                $this->fail("accepted: $name");
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Two literal block types (the second unused) and two literal trees: the tree for a literal is chosen by the context map
     * (context mode 0, LSB6: the low six bits of the previous byte). 'a' & 63 = 33 maps to tree 1 (always 'b'), everything else to
     * tree 0 (always 'a'): the output alternates "abab...". With $imtf the map is written as move-to-front indices.
     */
    private static function contextMapStream(bool $imtf, int $mlen): string
    {
        $b = self::stream()->put(1, 1)->put(0, 1)->put(0, 2)->put($mlen - 1, 16);
        // NBLTYPESL = 2: bit 1, 3 bits n = 0 (value 2); block type code (alphabet 4) and block count code (alphabet 26): one symbol each
        $b->put(1, 1)->put(0, 3);
        self::simple($b, 2, [1]);
        self::simple($b, 5, [3]); // block count symbol 3: base 13, 2 extra bits
        $b->put(3, 2); // first block: 16 literals
        $b->put(0, 1)->put(0, 1); // NBLTYPESI = NBLTYPESD = 1
        $b->put(0, 2)->put(0, 4); // NPOSTFIX, NDIRECT
        $b->put(0, 2)->put(0, 2); // context modes of the two literal block types
        // NTREESL = 2: bit 1, 3 bits n = 0 (value 2)
        $b->put(1, 1)->put(0, 3);
        // context map for 128 entries: RLEMAX = 6
        $b->put(1, 1)->put(5, 4);
        if (!$imtf) {
            // zeros x33 (s = 5: 32 + 1), value 1 (symbol 1 + 6 = 7), zero, zeros x93 (s = 6: 64 + 29)
            self::simple($b, 3, [0, 5, 6, 7], 0); // alphabet 2 + 6 = 8: 3 bits; codes 00, 01, 10, 11 by symbol value
            $b->code('01')->put(1, 5)->code('11')->code('00')->code('10')->put(29, 6);
        } else {
            // indices: zeros x33, 1 (the value 1 moves to the front), 1 (value 0 is at index 1), zeros x93
            self::simple($b, 3, [7, 5, 6]); // lengths 1, 2, 2: 7 = 0, 5 = 10, 6 = 11
            $b->code('10')->put(1, 5)->code('0')->code('0')->code('11')->put(29, 6);
        }
        $b->put($imtf ? 1 : 0, 1);
        $b->put(0, 1); // NTREESD = 1
        self::simple($b, 8, [0x61]); // literal tree 0
        self::simple($b, 8, [0x62]); // literal tree 1
        self::simple($b, 10, [160]); // the only command: cell 2, insert code 4 (four literals), copy code 0
        self::simple($b, 6, [0]);
        return $b->bytes();
    }

    public function testRleContextMapWithAndWithoutMoveToFront(): void
    {
        // (the insert length of symbol 160 is 4, so four literals per meta-block of MLEN 4)
        foreach ([false, true] as $imtf) {
            $this->assertSame('abab', Brotli::decompress(self::contextMapStream($imtf, 4)), $imtf ? 'IMTF' : 'plain');
        }
    }
}
