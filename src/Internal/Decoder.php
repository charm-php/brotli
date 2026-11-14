<?php

declare(strict_types=1);

namespace Charm\Brotli\Internal;

use Charm\Brotli\DecodeException;

/**
 * The RFC 7932 decoder. Internal: use Brotli::decompress().
 *
 * The bit reader is a 64-bit accumulator ($bits, $n valid bits) refilled with one unpack('V') whenever fewer than 32 bits are left
 * (so any read of up to 32 bits after a refill is satisfied). The input is padded with zero bytes; reading past its end is detected
 * in the refill path (consumed bits against 8 * length), so the hot loop has no per-bit bounds check.
 *
 * Prefix codes are two-level tables in one flat array $T: 256 root entries per tree, then sub-tables. An entry is
 * (length << 16) | symbol, or for a code longer than 8 bits in the root, (1 << 40) | (mask << 24) | sub-table offset (absolute),
 * the sub-table entries having length - 8.
 *
 * @internal
 */
final class Decoder
{
    private const LINK = 1 << 40;

    private const INS_BASE = [0, 1, 2, 3, 4, 5, 6, 8, 10, 14, 18, 26, 34, 50, 66, 98, 130, 194, 322, 578, 1090, 2114, 6210, 22594];
    private const INS_BITS = [0, 0, 0, 0, 0, 0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5, 6, 7, 8, 9, 10, 12, 14, 24];
    private const COPY_BASE = [2, 3, 4, 5, 6, 7, 8, 9, 10, 12, 14, 18, 22, 30, 38, 54, 70, 102, 134, 198, 326, 582, 1094, 2118];
    private const COPY_BITS = [0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5, 6, 7, 8, 9, 10, 24];
    private const BLOCK_BASE = [1, 5, 9, 13, 17, 25, 33, 41, 49, 65, 81, 97, 113, 145, 177, 209, 241, 305, 369, 497, 753, 1265, 2289, 4337, 8433, 16625];
    private const BLOCK_BITS = [2, 2, 2, 2, 3, 3, 3, 3, 4, 4, 4, 4, 5, 5, 5, 5, 6, 6, 7, 8, 9, 10, 11, 12, 13, 24];
    private const CL_ORDER = [1, 2, 3, 4, 0, 5, 17, 6, 16, 7, 8, 9, 10, 11, 12, 13, 14, 15];
    private const CL_LEN = [2, 2, 2, 3, 2, 2, 2, 4, 2, 2, 2, 3, 2, 2, 2, 4];
    private const CL_VAL = [0, 4, 3, 2, 0, 4, 3, 1, 0, 4, 3, 2, 0, 4, 3, 5];
    // insert&copy cells: [insert code base, copy code base, implicit distance]
    private const CELLS = [[0, 0, 1], [0, 8, 1], [0, 0, 0], [0, 8, 0], [8, 0, 0], [8, 8, 0], [0, 16, 0], [16, 0, 0], [8, 16, 0], [16, 8, 0], [16, 16, 0]];
    private const DIST_IDX = [0, 1, 2, 3, 0, 0, 0, 0, 0, 0, 1, 1, 1, 1, 1, 1];
    private const DIST_DELTA = [0, 0, 0, 0, -1, 1, -2, 2, -3, 3, -1, 1, -2, 2, -3, 3];

    /** @var list<int> */
    private static array $cmdInsBase = [];
    /** @var list<int> */
    private static array $cmdInsBits = [];
    /** @var list<int> */
    private static array $cmdCopyBase = [];
    /** @var list<int> */
    private static array $cmdCopyBits = [];
    /** @var list<int> */
    private static array $rev8 = [];
    private static ?string $dictionary = null;

    private string $src;
    private int $len;
    private int $bits = 0;
    private int $n = 0;
    private int $pos = 0;

    /** @var list<int> all prefix code tables of the current meta-block */
    private array $T = [];
    /** @var array{int, int, int} block type count of the literal, command and distance categories */
    private array $ntypes = [1, 1, 1];
    /** @var array{int, int, int} */
    private array $type = [0, 0, 0];
    /** @var array{int, int, int} */
    private array $prev = [1, 1, 1];
    /** @var array{int, int, int} */
    private array $btBase = [0, 0, 0];
    /** @var array{int, int, int} */
    private array $bcBase = [0, 0, 0];

    private function __construct(string $src)
    {
        $this->len = \strlen($src);
        $this->src = $src . "\0\0\0\0\0\0\0\0";
    }

    private static function init(): void
    {
        if (self::$cmdInsBase !== []) {
            return;
        }
        for ($c = 0; $c < 704; $c++) {
            [$ib, $cb] = [self::CELLS[$c >> 6][0], self::CELLS[$c >> 6][1]];
            $ic = $ib + (($c >> 3) & 7);
            $cc = $cb + ($c & 7);
            self::$cmdInsBase[] = self::INS_BASE[$ic];
            self::$cmdInsBits[] = self::INS_BITS[$ic];
            self::$cmdCopyBase[] = self::COPY_BASE[$cc];
            self::$cmdCopyBits[] = self::COPY_BITS[$cc];
        }
        for ($i = 0; $i < 256; $i++) {
            $r = 0;
            for ($b = 0; $b < 8; $b++) {
                $r |= (($i >> $b) & 1) << (7 - $b);
            }
            self::$rev8[] = $r;
        }
    }

    /** The static dictionary (resources/dictionary.bin), loaded once. */
    public static function dictionary(): string
    {
        if (self::$dictionary === null) {
            $d = \file_get_contents(\dirname(__DIR__, 2) . '/resources/dictionary.bin');
            if ($d === false || \strlen($d) !== 122784) {
                throw new \RuntimeException('resources/dictionary.bin is missing or damaged.');
            }
            self::$dictionary = $d;
        }
        return self::$dictionary;
    }

    public static function decode(string $src, ?int $maxSize): string
    {
        self::init();
        $d = new self($src);
        return $d->run($maxSize);
    }

    private function fail(string $msg): never
    {
        throw new DecodeException('Invalid Brotli stream: ' . $msg . '.');
    }

    private function fill(): void
    {
        if ($this->pos <= $this->len) {
            $this->bits |= \unpack('V', $this->src, $this->pos)[1] << $this->n;
        } elseif (($this->pos << 3) - $this->n > ($this->len << 3)) {
            throw new DecodeException('Truncated Brotli stream.');
        }
        $this->pos += 4;
        $this->n += 32;
    }

    /** Reads $k (0..32) bits. */
    private function read(int $k): int
    {
        if ($this->n < 32) {
            $this->fill();
        }
        $v = $this->bits & ((1 << $k) - 1);
        $this->bits >>= $k;
        $this->n -= $k;
        return $v;
    }

    /** Decodes a symbol with the tree whose root starts at $base in $t. */
    private function sym(array $t, int $base): int
    {
        if ($this->n < 32) {
            $this->fill();
        }
        $e = $t[$base + ($this->bits & 255)];
        if ($e >= self::LINK) {
            $this->bits >>= 8;
            $this->n -= 8;
            $e = $t[($e & 0xFFFFFF) + ($this->bits & (($e >> 24) & 127))];
        }
        $l = ($e >> 16) & 0xFF;
        $this->bits >>= $l;
        $this->n -= $l;
        return $e & 0xFFFF;
    }

    /** Consumes the zero padding up to a byte boundary; returns the byte position. */
    private function align(): int
    {
        $consumed = ($this->pos << 3) - $this->n;
        if ($consumed > ($this->len << 3)) {
            throw new DecodeException('Truncated Brotli stream.');
        }
        $pad = (-$consumed) & 7;
        if ($pad > 0 && $this->read($pad) !== 0) {
            $this->fail('non-zero padding bits');
        }
        return ($consumed + $pad) >> 3;
    }

    private function seek(int $bytePos): void
    {
        $this->pos = $bytePos;
        $this->bits = 0;
        $this->n = 0;
    }

    private function run(?int $maxSize): string
    {
        $wbits = 16;
        if ($this->read(1) !== 0) {
            $nn = $this->read(3);
            if ($nn !== 0) {
                $wbits = 17 + $nn;
            } else {
                $m = $this->read(3);
                if ($m === 1) {
                    $this->fail('the large-window extension (WBITS escape 1) is not part of RFC 7932 and is not supported');
                }
                $wbits = $m !== 0 ? 8 + $m : 17;
            }
        }
        $window = (1 << $wbits) - 16;

        $out = '';
        $total = 0;
        for (;;) {
            $last = $this->read(1);
            if ($last === 1 && $this->read(1) === 1) {
                break;
            }
            $nib = $this->read(2);
            if ($nib === 3) {
                if ($this->read(1) !== 0) {
                    $this->fail('reserved bit set in a metadata block');
                }
                $sb = $this->read(2);
                $skip = 0;
                for ($i = 0; $i < $sb; $i++) {
                    $b = $this->read(8);
                    if ($b === 0 && $i === $sb - 1 && $sb > 1) {
                        $this->fail('metadata length has a zero last byte');
                    }
                    $skip |= $b << (8 * $i);
                }
                if ($sb > 0) {
                    $skip++;
                }
                $p = $this->align();
                if ($p + $skip > $this->len) {
                    throw new DecodeException('Truncated Brotli stream.');
                }
                $this->seek($p + $skip);
                if ($last === 1) {
                    break; // (libbrotli accepts a last meta-block that is metadata: the stream ends after it)
                }
                continue;
            }
            $nibbles = 4 + $nib;
            $mlen = $this->read(4 * $nibbles);
            if ($nibbles > 4 && ($mlen >> (4 * ($nibbles - 1))) === 0) {
                $this->fail('meta-block length has a zero last nibble');
            }
            $mlen++;
            if ($maxSize !== null && $total + $mlen > $maxSize) {
                throw new DecodeException("Brotli output would exceed the size limit of $maxSize bytes.");
            }
            if ($last === 0 && $this->read(1) === 1) {
                $p = $this->align();
                if ($p + $mlen > $this->len) {
                    throw new DecodeException('Truncated Brotli stream.');
                }
                $out .= \substr($this->src, $p, $mlen);
                $this->seek($p + $mlen);
            } else {
                $this->readHeader($mlen);
                $out = $this->commands($mlen, $out, $window);
            }
            $total += $mlen;
            if ($last === 1) {
                break;
            }
        }

        $p = $this->align();
        if ($p < $this->len) {
            $this->fail('data after the end of the stream');
        }
        return $out;
    }

    /** NBLTYPES / NTREES style values: 1..256. */
    private function varLen(): int
    {
        if ($this->read(1) === 0) {
            return 1;
        }
        $nn = $this->read(3);
        return $nn === 0 ? 2 : 1 + (1 << $nn) + $this->read($nn);
    }

    private int $nbl = 1;
    private int $ndirect = 0;
    private int $npostfix = 0;
    /** @var list<int> */
    private array $modeOff = [];
    /** @var list<int> */
    private array $lmap = [];
    /** @var list<int> */
    private array $cmdBase = [];
    /** @var list<int> */
    private array $dmap = [];
    private int $lit0 = 0;
    private bool $litSimple = false;
    /** @var array{int, int, int} */
    private array $cnt = [0, 0, 0];

    private function readHeader(int $mlen): void
    {
        $this->T = [];
        $this->type = [0, 0, 0];
        $this->prev = [1, 1, 1];
        $nt = [1, 1, 1];
        $cnt = [1 << 60, 1 << 60, 1 << 60];
        for ($c = 0; $c < 3; $c++) {
            $nbt = $this->varLen();
            $nt[$c] = $nbt;
            $this->ntypes[$c] = $nbt;
            if ($nbt >= 2) {
                $this->btBase[$c] = \count($this->T);
                \array_push($this->T, ...$this->readCode($nbt + 2, \count($this->T)));
                $this->bcBase[$c] = \count($this->T);
                \array_push($this->T, ...$this->readCode(26, \count($this->T)));
                $b = $this->sym($this->T, $this->bcBase[$c]);
                $cnt[$c] = self::BLOCK_BASE[$b] + $this->read(self::BLOCK_BITS[$b]);
            }
        }
        $this->cnt = $cnt;
        $this->npostfix = $this->read(2);
        $this->ndirect = $this->read(4) << $this->npostfix;
        $this->modeOff = [];
        for ($i = 0; $i < $nt[0]; $i++) {
            $this->modeOff[] = $this->read(2) << 9;
        }

        $ntreesL = $this->varLen();
        $mapL = $ntreesL >= 2 ? $this->contextMap(64 * $nt[0], $ntreesL) : \array_fill(0, 64 * $nt[0], 0);
        $ntreesD = $this->varLen();
        $mapD = $ntreesD >= 2 ? $this->contextMap(4 * $nt[2], $ntreesD) : \array_fill(0, 4 * $nt[2], 0);

        $ltb = [];
        for ($i = 0; $i < $ntreesL; $i++) {
            $ltb[] = \count($this->T);
            \array_push($this->T, ...$this->readCode(256, \count($this->T)));
        }
        $this->cmdBase = [];
        for ($i = 0; $i < $nt[1]; $i++) {
            $this->cmdBase[] = \count($this->T);
            \array_push($this->T, ...$this->readCode(704, \count($this->T)));
        }
        $dtb = [];
        $dalpha = 16 + $this->ndirect + (48 << $this->npostfix);
        for ($i = 0; $i < $ntreesD; $i++) {
            $dtb[] = \count($this->T);
            \array_push($this->T, ...$this->readCode($dalpha, \count($this->T)));
        }
        $this->lmap = [];
        foreach ($mapL as $v) {
            $this->lmap[] = $ltb[$v];
        }
        $this->dmap = [];
        foreach ($mapD as $v) {
            $this->dmap[] = $dtb[$v];
        }
        $this->litSimple = $nt[0] === 1 && $ntreesL === 1;
        $this->lit0 = $ltb[0];
    }

    /** @return list<int> */
    private function contextMap(int $size, int $ntrees): array
    {
        $map = \array_fill(0, $size, 0);
        $rle = 0;
        if ($this->read(1) === 1) {
            $rle = $this->read(4) + 1;
        }
        $tab = $this->readCode($ntrees + $rle, 0);
        $i = 0;
        while ($i < $size) {
            $c = $this->sym($tab, 0);
            if ($c === 0) {
                $i++;
            } elseif ($c <= $rle) {
                $reps = (1 << $c) + $this->read($c);
                if ($i + $reps > $size) {
                    $this->fail('context map run past the end of the map');
                }
                $i += $reps;
            } else {
                $map[$i++] = $c - $rle;
            }
        }
        if ($this->read(1) === 1) {
            $mtf = \range(0, 255);
            for ($i = 0; $i < $size; $i++) {
                $idx = $map[$i];
                $v = $mtf[$idx];
                $map[$i] = $v;
                if ($idx > 0) {
                    \array_splice($mtf, $idx, 1);
                    \array_unshift($mtf, $v);
                }
            }
        }
        return $map;
    }

    /**
     * Reads a prefix code of the given alphabet size and returns its table (root and sub-tables; links are absolute for a table that
     * will be placed at $base).
     *
     * @return list<int>
     */
    private function readCode(int $alpha, int $base): array
    {
        $hskip = $this->read(2);
        if ($hskip === 1) {
            $nsym = $this->read(2) + 1;
            $w = 0;
            for ($x = $alpha - 1; $x > 0; $x >>= 1) {
                $w++;
            }
            $syms = [];
            for ($i = 0; $i < $nsym; $i++) {
                $s = $this->read($w);
                if ($s >= $alpha) {
                    $this->fail('prefix code symbol out of range');
                }
                if (\in_array($s, $syms, true)) {
                    $this->fail('duplicate symbol in a simple prefix code');
                }
                $syms[] = $s;
            }
            if ($nsym === 1) {
                return \array_fill(0, 256, $syms[0]);
            }
            $lens = \array_fill(0, $alpha, 0);
            if ($nsym === 2) {
                $l = [1, 1];
            } elseif ($nsym === 3) {
                $l = [1, 2, 2];
            } else {
                $l = $this->read(1) === 1 ? [1, 2, 3, 3] : [2, 2, 2, 2];
            }
            foreach ($syms as $i => $s) {
                $lens[$s] = $l[$i];
            }
            return self::build($lens, $alpha, $base);
        }

        $cl = \array_fill(0, 18, 0);
        $space = 32;
        $num = 0;
        for ($i = $hskip; $i < 18; $i++) {
            if ($this->n < 32) {
                $this->fill();
            }
            $v4 = $this->bits & 15;
            $l = self::CL_LEN[$v4];
            $this->bits >>= $l;
            $this->n -= $l;
            $v = self::CL_VAL[$v4];
            $cl[self::CL_ORDER[$i]] = $v;
            if ($v !== 0) {
                $space -= 32 >> $v;
                $num++;
                if ($space <= 0) {
                    break;
                }
            }
        }
        if ($num !== 1 && $space !== 0) {
            $this->fail('invalid code length code lengths');
        }
        if ($num === 1) {
            $tab = \array_fill(0, 256, \array_search(1, \array_map(static fn (int $x): int => $x > 0 ? 1 : 0, $cl), true));
        } else {
            $tab = self::build($cl, 18, 0);
        }

        $lens = \array_fill(0, $alpha, 0);
        $sym = 0;
        $prev = 8;
        $rep = 0;
        $repLen = 0;
        $space = 32768;
        while ($sym < $alpha && $space > 0) {
            if ($this->n < 32) {
                $this->fill();
            }
            $e = $tab[$this->bits & 255];
            $l = $e >> 16;
            $this->bits >>= $l;
            $this->n -= $l;
            $c = $e & 0xFFFF;
            if ($c < 16) {
                $rep = 0;
                $lens[$sym++] = $c;
                if ($c !== 0) {
                    $prev = $c;
                    $space -= 32768 >> $c;
                }
            } else {
                $xb = $c === 16 ? 2 : 3;
                $nl = $c === 16 ? $prev : 0;
                if ($repLen !== $nl) {
                    $rep = 0;
                    $repLen = $nl;
                }
                $old = $rep;
                if ($rep > 0) {
                    $rep = ($rep - 2) << $xb;
                }
                $rep += $this->read($xb) + 3;
                $delta = $rep - $old;
                if ($sym + $delta > $alpha) {
                    $this->fail('code lengths run past the alphabet');
                }
                if ($nl !== 0) {
                    for ($k = 0; $k < $delta; $k++) {
                        $lens[$sym++] = $nl;
                    }
                    $space -= $delta << (15 - $nl);
                } else {
                    $sym += $delta;
                }
            }
        }
        if ($space !== 0) {
            $this->fail('prefix code is not complete');
        }
        return self::build($lens, $alpha, $base);
    }

    /**
     * Builds the two-level decoding table of a complete canonical code.
     *
     * @param list<int> $lens code length per symbol
     * @return list<int>
     */
    private static function build(array $lens, int $alpha, int $base): array
    {
        $cnt = \array_fill(0, 16, 0);
        foreach ($lens as $l) {
            $cnt[$l]++;
        }
        $cnt[0] = 0;
        $next = [0];
        $code = 0;
        for ($l = 1; $l <= 15; $l++) {
            $code = ($code + $cnt[$l - 1]) << 1;
            $next[$l] = $code;
        }
        $rev8 = self::$rev8;
        $root = \array_fill(0, 256, 0);
        $long = [];
        $subMax = [];
        for ($s = 0; $s < $alpha; $s++) {
            $l = $lens[$s];
            if ($l === 0) {
                continue;
            }
            $c = $next[$l]++;
            $r = (($rev8[$c & 255] << 8) | $rev8[$c >> 8]) >> (16 - $l);
            if ($l <= 8) {
                $e = ($l << 16) | $s;
                for ($i = $r; $i < 256; $i += 1 << $l) {
                    $root[$i] = $e;
                }
            } else {
                $long[] = [$r, $l, $s];
                $p = $r & 255;
                if (!isset($subMax[$p]) || $subMax[$p] < $l) {
                    $subMax[$p] = $l;
                }
            }
        }
        if ($long === []) {
            return $root;
        }
        $sub = [];
        $off = [];
        foreach ($subMax as $p => $ml) {
            $size = 1 << ($ml - 8);
            $off[$p] = \count($sub);
            for ($i = 0; $i < $size; $i++) {
                $sub[] = 0;
            }
            $root[$p] = self::LINK | (($size - 1) << 24) | ($base + 256 + $off[$p]);
        }
        foreach ($long as [$r, $l, $s]) {
            $p = $r & 255;
            $size = 1 << ($subMax[$p] - 8);
            $e = (($l - 8) << 16) | $s;
            for ($i = $r >> 8; $i < $size; $i += 1 << ($l - 8)) {
                $sub[$off[$p] + $i] = $e;
            }
        }
        return \array_merge($root, $sub);
    }

    /** Decodes the commands of one compressed meta-block (header already read), appending to $out. */
    private function commands(int $mlen, string $out, int $window): string
    {
        $src = $this->src;
        $len = $this->len;
        $bits = $this->bits;
        $n = $this->n;
        $pos = $this->pos;
        $T = $this->T;
        $lut = Tables::CONTEXT_LOOKUP;
        $insB = self::$cmdInsBase;
        $insX = self::$cmdInsBits;
        $cpB = self::$cmdCopyBase;
        $cpX = self::$cmdCopyBits;
        $dIdx = self::DIST_IDX;
        $dDelta = self::DIST_DELTA;
        $lmap = $this->lmap;
        $dmap = $this->dmap;
        $cmdBase = $this->cmdBase;
        $modeOff = $this->modeOff;
        $litSimple = $this->litSimple;
        $lit0 = $this->lit0;
        $ndirect = $this->ndirect;
        $npostfix = $this->npostfix;
        $postMask = (1 << $npostfix) - 1;
        [$cntL, $cntI, $cntD] = $this->cnt;
        $typeL = $typeI = $typeD = 0;
        $lb = 0;
        $lm = $modeOff[0];
        $cb = $cmdBase[0];
        $ring = [16, 15, 11, 4];
        $ri = 3;
        if ($this->ringInit !== null) {
            $ring = $this->ringInit;
            $ri = $this->ringIdx;
        }
        $outLen = \strlen($out);
        $remaining = $mlen;

        while ($remaining > 0) {
            // ---- command symbol
            if ($cntI === 0) {
                $this->bits = $bits;
                $this->n = $n;
                $this->pos = $pos;
                $cntI = $this->switchBlock(1);
                $bits = $this->bits;
                $n = $this->n;
                $pos = $this->pos;
                $typeI = $this->type[1];
                $cb = $cmdBase[$typeI];
            }
            --$cntI;
            if ($n < 32) {
                if ($pos <= $len) {
                    $bits |= \unpack('V', $src, $pos)[1] << $n;
                } elseif (($pos << 3) - $n > ($len << 3)) {
                    throw new DecodeException('Truncated Brotli stream.');
                }
                $pos += 4;
                $n += 32;
            }
            $e = $T[$cb + ($bits & 255)];
            if ($e >= self::LINK) {
                $bits >>= 8;
                $n -= 8;
                $e = $T[($e & 0xFFFFFF) + ($bits & (($e >> 24) & 127))];
            }
            $l = ($e >> 16) & 0xFF;
            $bits >>= $l;
            $n -= $l;
            $cmd = $e & 0xFFFF;

            // ---- insert and copy lengths
            $x = $insX[$cmd];
            $ins = $insB[$cmd];
            if ($x !== 0) {
                if ($n < 32) {
                    if ($pos <= $len) {
                        $bits |= \unpack('V', $src, $pos)[1] << $n;
                    } elseif (($pos << 3) - $n > ($len << 3)) {
                        throw new DecodeException('Truncated Brotli stream.');
                    }
                    $pos += 4;
                    $n += 32;
                }
                $ins += $bits & ((1 << $x) - 1);
                $bits >>= $x;
                $n -= $x;
            }
            $x = $cpX[$cmd];
            $copy = $cpB[$cmd];
            if ($x !== 0) {
                if ($n < 32) {
                    if ($pos <= $len) {
                        $bits |= \unpack('V', $src, $pos)[1] << $n;
                    } elseif (($pos << 3) - $n > ($len << 3)) {
                        throw new DecodeException('Truncated Brotli stream.');
                    }
                    $pos += 4;
                    $n += 32;
                }
                $copy += $bits & ((1 << $x) - 1);
                $bits >>= $x;
                $n -= $x;
            }
            if ($ins > $remaining) {
                $this->fail('insert length past the end of the meta-block');
            }

            // ---- literals
            if ($ins > 0) {
                $remaining -= $ins;
                if ($litSimple) {
                    // (one tree, one block type: no contexts)
                    for ($i = 0; $i < $ins; ++$i) {
                        if ($n < 32) {
                            if ($pos <= $len) {
                                $bits |= \unpack('V', $src, $pos)[1] << $n;
                            } elseif (($pos << 3) - $n > ($len << 3)) {
                                throw new DecodeException('Truncated Brotli stream.');
                            }
                            $pos += 4;
                            $n += 32;
                        }
                        $e = $T[$lit0 + ($bits & 255)];
                        if ($e >= self::LINK) {
                            $bits >>= 8;
                            $n -= 8;
                            $e = $T[($e & 0xFFFFFF) + ($bits & (($e >> 24) & 127))];
                        }
                        $l = ($e >> 16) & 0xFF;
                        $bits >>= $l;
                        $n -= $l;
                        $out .= \chr($e & 0xFFFF);
                    }
                    $outLen += $ins;
                } else {
                    $p1 = $outLen > 0 ? \ord($out[$outLen - 1]) : 0;
                    $p2 = $outLen > 1 ? \ord($out[$outLen - 2]) : 0;
                    $left = $ins;
                    $outLen += $ins;
                    while ($left > 0) {
                        if ($cntL === 0) {
                            $this->bits = $bits;
                            $this->n = $n;
                            $this->pos = $pos;
                            $cntL = $this->switchBlock(0);
                            $bits = $this->bits;
                            $n = $this->n;
                            $pos = $this->pos;
                            $typeL = $this->type[0];
                            $lb = $typeL << 6;
                            $lm = $modeOff[$typeL];
                        }
                        $k = $left < $cntL ? $left : $cntL;
                        $cntL -= $k;
                        $left -= $k;
                        for ($i = 0; $i < $k; ++$i) {
                            if ($n < 32) {
                                if ($pos <= $len) {
                                    $bits |= \unpack('V', $src, $pos)[1] << $n;
                                } elseif (($pos << 3) - $n > ($len << 3)) {
                                    throw new DecodeException('Truncated Brotli stream.');
                                }
                                $pos += 4;
                                $n += 32;
                            }
                            $e = $T[$lmap[$lb + ($lut[$lm + $p1] | $lut[$lm + 256 + $p2])] + ($bits & 255)];
                            if ($e >= self::LINK) {
                                $bits >>= 8;
                                $n -= 8;
                                $e = $T[($e & 0xFFFFFF) + ($bits & (($e >> 24) & 127))];
                            }
                            $l = ($e >> 16) & 0xFF;
                            $bits >>= $l;
                            $n -= $l;
                            $p2 = $p1;
                            $p1 = $e & 0xFFFF;
                            $out .= \chr($p1);
                        }
                    }
                }
                if ($remaining === 0) {
                    break;
                }
            }

            // ---- distance
            if ($cmd < 128) {
                $dcode = 0;
                $d = $ring[$ri];
            } else {
                if ($cntD === 0) {
                    $this->bits = $bits;
                    $this->n = $n;
                    $this->pos = $pos;
                    $cntD = $this->switchBlock(2);
                    $bits = $this->bits;
                    $n = $this->n;
                    $pos = $this->pos;
                    $typeD = $this->type[2];
                }
                --$cntD;
                if ($n < 32) {
                    if ($pos <= $len) {
                        $bits |= \unpack('V', $src, $pos)[1] << $n;
                    } elseif (($pos << 3) - $n > ($len << 3)) {
                        throw new DecodeException('Truncated Brotli stream.');
                    }
                    $pos += 4;
                    $n += 32;
                }
                $e = $T[$dmap[($typeD << 2) + ($copy > 4 ? 3 : $copy - 2)] + ($bits & 255)];
                if ($e >= self::LINK) {
                    $bits >>= 8;
                    $n -= 8;
                    $e = $T[($e & 0xFFFFFF) + ($bits & (($e >> 24) & 127))];
                }
                $l = ($e >> 16) & 0xFF;
                $bits >>= $l;
                $n -= $l;
                $dcode = $e & 0xFFFF;
                if ($dcode < 16) {
                    $d = $ring[($ri - $dIdx[$dcode]) & 3] + $dDelta[$dcode];
                    if ($d < 1) {
                        $this->fail('invalid distance (last-distance code leads to a non-positive distance)');
                    }
                } elseif ($dcode < 16 + $ndirect) {
                    $d = $dcode - 15;
                } else {
                    $x = $dcode - $ndirect - 16;
                    $nb = 1 + ($x >> ($npostfix + 1));
                    if ($n < 32) {
                        if ($pos <= $len) {
                            $bits |= \unpack('V', $src, $pos)[1] << $n;
                        } elseif (($pos << 3) - $n > ($len << 3)) {
                            throw new DecodeException('Truncated Brotli stream.');
                        }
                        $pos += 4;
                        $n += 32;
                    }
                    $extra = $bits & ((1 << $nb) - 1);
                    $bits >>= $nb;
                    $n -= $nb;
                    $d = ((((2 + (($x >> $npostfix) & 1)) << $nb) - 4 + $extra) << $npostfix) + ($x & $postMask) + $ndirect + 1;
                }
            }

            // ---- copy
            $maxd = $outLen < $window ? $outLen : $window;
            if ($d <= $maxd) {
                if ($copy > $remaining) {
                    $this->fail('copy length past the end of the meta-block');
                }
                if ($d >= $copy) {
                    $out .= \substr($out, $outLen - $d, $copy);
                } else {
                    $out .= \substr(\str_repeat(\substr($out, $outLen - $d, $d), \intdiv($copy, $d) + 1), 0, $copy);
                }
                $outLen += $copy;
                $remaining -= $copy;
                if ($dcode !== 0) {
                    $ri = ($ri + 1) & 3;
                    $ring[$ri] = $d;
                }
            } else {
                if ($copy < 4 || $copy > 24) {
                    $this->fail('invalid static dictionary reference length');
                }
                $wid = $d - $maxd - 1;
                $nb = Tables::SIZE_BITS[$copy];
                $tid = $wid >> $nb;
                if ($tid >= 121) {
                    $this->fail('invalid static dictionary transform');
                }
                $w = \substr(self::dictionary(), Tables::OFFSETS[$copy] + ($wid & ((1 << $nb) - 1)) * $copy, $copy);
                $w = self::transform($w, $tid);
                $wl = \strlen($w);
                if ($wl > $remaining) {
                    $this->fail('static dictionary word past the end of the meta-block');
                }
                $out .= $w;
                $outLen += $wl;
                $remaining -= $wl;
            }
        }

        $this->bits = $bits;
        $this->n = $n;
        $this->pos = $pos;
        $this->ringInit = $ring;
        $this->ringIdx = $ri;
        return $out;
    }

    /** @var list<int>|null the distance ring buffer carried to the next meta-block */
    private ?array $ringInit = null;
    private int $ringIdx = 3;

    private function switchBlock(int $c): int
    {
        $code = $this->sym($this->T, $this->btBase[$c]);
        $last = $this->type[$c];
        $t = $code === 0 ? $this->prev[$c] : ($code === 1 ? $last + 1 : $code - 2);
        if ($t >= $this->ntypes[$c]) {
            $t -= $this->ntypes[$c];
        }
        $this->prev[$c] = $last;
        $this->type[$c] = $t;
        $b = $this->sym($this->T, $this->bcBase[$c]);
        return self::BLOCK_BASE[$b] + $this->read(self::BLOCK_BITS[$b]);
    }

    public static function transform(string $w, int $tid): string
    {
        [$prefix, $type, $suffix] = Tables::TRANSFORMS[$tid];
        if ($type !== 0) {
            $wl = \strlen($w);
            if ($type <= 9) {
                $w = $wl > $type ? \substr($w, 0, $wl - $type) : '';
            } elseif ($type >= 12) {
                $w = \substr($w, \min($type - 11, $wl));
            } else {
                $i = 0;
                while ($i < $wl) {
                    $b = \ord($w[$i]);
                    if ($b < 0xC0) {
                        if ($b >= 97 && $b <= 122) {
                            $w[$i] = \chr($b ^ 32);
                        }
                        $i += 1;
                    } elseif ($b < 0xE0) {
                        if ($i + 1 < $wl) {
                            $w[$i + 1] = \chr(\ord($w[$i + 1]) ^ 32);
                        }
                        $i += 2;
                    } else {
                        if ($i + 2 < $wl) {
                            $w[$i + 2] = \chr(\ord($w[$i + 2]) ^ 5);
                        }
                        $i += 3;
                    }
                    if ($type === 10) {
                        break;
                    }
                }
            }
        }
        return $prefix . $w . $suffix;
    }
}
