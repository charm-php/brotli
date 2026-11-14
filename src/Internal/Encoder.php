<?php

declare(strict_types=1);

namespace Charm\Brotli\Internal;

/**
 * The compressor. Internal: use Brotli::compress() or the Encoder class.
 *
 * One stream with WBITS 22. The input is cut into meta-blocks of META bytes (1 MiB); flush() ends the current one early. Each meta-block
 * uses one block type per category, one prefix code per category (NTREES 1), NPOSTFIX 0 and NDIRECT 0, with LZ77 commands from a greedy
 * hash-chain match finder over that meta-block (distance codes 0-3 use the last four distances, which carry over between meta-blocks).
 * A meta-block that would not shrink is stored uncompressed.
 *
 * @internal
 */
final class Encoder
{
    /** Input bytes per meta-block. */
    public const META = 1 << 20;
    private const WINDOW = (1 << 22) - 16;
    private const MAX_CHAIN = 24;
    private const MAX_MATCH = 1 << 24;

    private const INS_BASE = [0, 1, 2, 3, 4, 5, 6, 8, 10, 14, 18, 26, 34, 50, 66, 98, 130, 194, 322, 578, 1090, 2114, 6210, 22594];
    private const INS_BITS = [0, 0, 0, 0, 0, 0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5, 6, 7, 8, 9, 10, 12, 14, 24];
    private const COPY_BASE = [2, 3, 4, 5, 6, 7, 8, 9, 10, 12, 14, 18, 22, 30, 38, 54, 70, 102, 134, 198, 326, 582, 1094, 2118];
    private const COPY_BITS = [0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5, 6, 7, 8, 9, 10, 24];
    // [insert group (code >> 3)][copy group (code >> 3)] => cell
    private const CELL = [[2, 3, 6], [4, 5, 8], [7, 9, 10]];
    private const CL_ORDER = [1, 2, 3, 4, 0, 5, 17, 6, 16, 7, 8, 9, 10, 11, 12, 13, 14, 15];
    // code length code length => [bits, number of bits] (see the decoder's 4-bit lookup)
    private const CL_ENC = [[0, 2], [7, 4], [3, 3], [2, 2], [1, 2], [15, 4]];

    private string $buf = '';
    private int $acc = 0;
    private int $nacc = 0;
    /** input not yet in a meta-block */
    private string $pending = '';
    private bool $started = false;
    /** meta-block bits were written since the last flush (so a flush has something to complete) */
    private bool $dirty = false;
    /** @var array{dist: list<int>} */
    private array $state = ['dist' => [16, 15, 11, 4]];

    public function __construct()
    {
    }

    /** Compresses a whole input into one stream. */
    public static function encode(string $data): string
    {
        $e = new self();
        return $e->push($data) . $e->end();
    }

    private function start(): void
    {
        if (!$this->started) {
            $this->started = true;
            $this->put(1, 1);
            $this->put(5, 3); // WBITS 22
        }
    }

    /** Adds input; returns the bytes that became final. */
    public function push(string $chunk): string
    {
        $this->pending .= $chunk;
        while (\strlen($this->pending) > self::META) {
            $this->block(\substr($this->pending, 0, self::META), false);
            $this->pending = \substr($this->pending, self::META);
        }
        return $this->take();
    }

    /** Ends the current meta-block and byte-aligns (an empty metadata meta-block), so everything given so far can be decoded. */
    public function flush(): string
    {
        if ($this->pending === '' && !$this->dirty) {
            return '';
        }
        $this->start();
        if ($this->pending !== '') {
            $this->block($this->pending, false);
            $this->pending = '';
        }
        $this->put(0, 1); // ISLAST
        $this->put(3, 2); // MNIBBLES = 0 (metadata)
        $this->put(0, 1); // reserved
        $this->put(0, 2); // MSKIPBYTES = 0
        $this->alignBytes();
        $this->dirty = false;
        return $this->take();
    }

    /** Ends the stream: the last meta-block and the final byte. */
    public function end(): string
    {
        $this->start();
        $data = $this->pending;
        $this->pending = '';
        if ($data === '') {
            $this->put(3, 2); // ISLAST, ISLASTEMPTY
        } else {
            $this->block($data, true);
        }
        $this->alignBytes();
        return $this->take();
    }

    /** The complete bytes written so far (the bits of a byte still being filled stay). */
    private function take(): string
    {
        $b = $this->buf;
        $this->buf = '';
        return $b;
    }

    /** Writes one meta-block for $data: compressed, or stored when that is not smaller. */
    private function block(string $data, bool $isLast): void
    {
        $this->start();
        $this->dirty = true;
        $sb = \strlen($this->buf);
        $sa = $this->acc;
        $sn = $this->nacc;
        $saveState = $this->state;
        $this->compressedBlock($data, 0, \strlen($data), $isLast, $this->state);
        $size = \strlen($this->buf) - $sb + 1;
        if ($size >= \strlen($data) + 4) {
            $this->buf = \substr($this->buf, 0, $sb);
            $this->acc = $sa;
            $this->nacc = $sn;
            $this->state = $saveState; // (distance ring: a stored block leaves it as it was)
            $this->storedBlock($data, 0, \strlen($data));
            if ($isLast) {
                $this->put(3, 2); // ISLAST, ISLASTEMPTY
            }
        }
    }

    private function put(int $v, int $k): void
    {
        $this->acc |= $v << $this->nacc;
        $this->nacc += $k;
        if ($this->nacc >= 32) {
            $this->buf .= \pack('V', $this->acc & 0xFFFFFFFF);
            $this->acc >>= 32;
            $this->nacc -= 32;
        }
    }

    private function alignBytes(): void
    {
        $pad = (-$this->nacc) & 7;
        $this->put(0, $pad);
        $k = $this->nacc >> 3;
        for ($i = 0; $i < $k; $i++) {
            $this->buf .= \chr(($this->acc >> (8 * $i)) & 255);
        }
        $this->acc = 0;
        $this->nacc = 0;
    }

    private function putMlen(int $mlen): void
    {
        $v = $mlen - 1;
        $nib = 4;
        while (($v >> (4 * $nib)) !== 0) {
            $nib++;
        }
        $this->put($nib - 4, 2);
        $this->put($v, 4 * $nib);
    }

    private function storedBlock(string $data, int $start, int $end): void
    {
        $this->put(0, 1); // ISLAST
        $this->putMlen($end - $start);
        $this->put(1, 1); // ISUNCOMPRESSED
        $this->alignBytes();
        $this->buf .= \substr($data, $start, $end - $start);
    }

    /** @param array{dist: list<int>} $state */
    private function compressedBlock(string $data, int $start, int $end, bool $isLast, array &$state): void
    {
        $n = \strlen($data);
        // ---- LZ77
        $hbits = 15;
        while ($hbits < 17 && (1 << $hbits) < $end - $start) {
            $hbits++;
        }
        $hmask = (1 << $hbits) - 1;
        $wsz = 1 << 12;
        while ($wsz < 1 << 20 && $wsz < $end) {
            $wsz <<= 1;
        }
        $wmask = $wsz - 1;
        $maxDist = \min($wsz - 1, self::WINDOW);
        $head = \array_fill(0, $hmask + 1, -1);
        $prevArr = \array_fill(0, $wsz, -1);

        $cIns = [];
        $cCopy = [];
        $cDcode = [];
        $cDextra = [];
        [$r3, $r2, $r1, $r0] = $state['dist']; // last = r0
        $litFreq = \array_fill(0, 256, 0);
        $cmdFreq = \array_fill(0, 704, 0);
        $distFreq = \array_fill(0, 64, 0);
        $cmdSym = [];
        $implicit = [];
        $insBase = self::INS_BASE;
        $copyBase = self::COPY_BASE;

        $i = $start;
        $litStart = $start;
        $lastPos = $end - 4; // last position with 4 bytes inside the block for hashing
        while ($i < $end) {
            $bestLen = 0;
            $bestDist = 0;
            if ($i <= $lastPos) {
                $h = (((\unpack('V', $data, $i)[1]) * 506832829) >> 15) & $hmask;
                $cand = $head[$h];
                $head[$h] = $i;
                $prevArr[$i & $wmask] = $cand;
                $chain = self::MAX_CHAIN;
                $maxl = \min($end - $i, self::MAX_MATCH);
                while ($cand >= 0 && $chain-- > 0) {
                    $dist = $i - $cand;
                    if ($dist > $maxDist) {
                        break;
                    }
                    if ($bestLen >= $maxl) {
                        break;
                    }
                    if ($data[$cand + $bestLen] === $data[$i + $bestLen]) {
                        $l = 0;
                        $chunk = 32;
                        for (;;) {
                            $c = $maxl - $l;
                            if ($c > $chunk) {
                                $c = $chunk;
                            }
                            if ($c <= 0) {
                                break;
                            }
                            $z = \strspn(\substr($data, $cand + $l, $c) ^ \substr($data, $i + $l, $c), "\0");
                            $l += $z;
                            if ($z < $c) {
                                break;
                            }
                            $chunk = 512;
                        }
                        if ($l > $bestLen) {
                            $bestLen = $l;
                            $bestDist = $dist;
                        }
                    }
                    $next = $prevArr[$cand & $wmask];
                    if ($next >= $cand) {
                        break;
                    }
                    $cand = $next;
                }
                if ($bestLen < 4 || ($bestLen < 6 && $bestDist > 65536)) {
                    $bestLen = 0;
                }
            }
            if ($bestLen === 0) {
                ++$i;
                continue;
            }

            // ---- a command: literals [litStart, i), then a copy
            $ins = $i - $litStart;
            $d = $bestDist;
            if ($d === $r0) {
                $dcode = 0;
            } elseif ($d === $r1) {
                $dcode = 1;
                [$r3, $r2, $r1, $r0] = [$r2, $r1, $r0, $d];
            } elseif ($d === $r2) {
                $dcode = 2;
                [$r3, $r2, $r1, $r0] = [$r2, $r1, $r0, $d];
            } elseif ($d === $r3) {
                $dcode = 3;
                [$r3, $r2, $r1, $r0] = [$r2, $r1, $r0, $d];
            } else {
                $w = $d - 1 + 4;
                $t = 0;
                for ($x = $w; $x > 1; $x >>= 1) {
                    $t++;
                }
                $nb = $t - 1;
                $dcode = 16 + 2 * ($nb - 1) + (($w >> $nb) & 1);
                $cDextra[] = $w & ((1 << $nb) - 1);
                [$r3, $r2, $r1, $r0] = [$r2, $r1, $r0, $d];
            }
            if ($dcode < 16) {
                $cDextra[] = 0;
            }
            $ic = 23;
            while ($insBase[$ic] > $ins) {
                --$ic;
            }
            $cc = 23;
            while ($copyBase[$cc] > $bestLen) {
                --$cc;
            }
            $imp = $dcode === 0 && ($ic >> 3) === 0 && ($cc >> 3) <= 1;
            $cell = $imp ? ($cc >> 3) : self::CELL[$ic >> 3][$cc >> 3];
            $sym = ($cell << 6) | (($ic & 7) << 3) | ($cc & 7);
            $cmdFreq[$sym]++;
            if (!$imp) {
                $distFreq[$dcode]++;
            }
            $cmdSym[] = $sym;
            $implicit[] = $imp;
            $cIns[] = $ins;
            $cCopy[] = $bestLen;
            $cDcode[] = $dcode;
            if ($ins > 0) {
                foreach (\count_chars(\substr($data, $litStart, $ins), 1) as $b => $cnt) {
                    $litFreq[$b] += $cnt;
                }
            }
            // hash the positions covered by the match
            $stop = \min($i + $bestLen, $lastPos + 1);
            $lim = \min($stop, $i + 1 + 256);
            for ($p = $i + 1; $p < $lim; ++$p) {
                $h = (((\unpack('V', $data, $p)[1]) * 506832829) >> 15) & $hmask;
                $prevArr[$p & $wmask] = $head[$h];
                $head[$h] = $p;
            }
            $i += $bestLen;
            $litStart = $i;
        }
        // trailing literals: a final command with an insert and no (used) copy
        $tail = $end - $litStart;
        $tailSym = -1;
        if ($tail > 0) {
            $ic = 23;
            while ($insBase[$ic] > $tail) {
                --$ic;
            }
            $tailSym = (self::CELL[$ic >> 3][0] << 6) | (($ic & 7) << 3);
            $cmdFreq[$tailSym]++;
            foreach (\count_chars(\substr($data, $litStart, $tail), 1) as $b => $cnt) {
                $litFreq[$b] += $cnt;
            }
        }
        $state['dist'] = [$r3, $r2, $r1, $r0];

        // ---- prefix codes
        $litLens = self::codeLengths($litFreq, 256);
        $cmdLens = self::codeLengths($cmdFreq, 704);
        $distLens = self::codeLengths($distFreq, 64);

        // ---- header
        $mlen = $end - $start;
        $this->put($isLast ? 1 : 0, 1);
        if ($isLast) {
            $this->put(0, 1); // ISLASTEMPTY
        }
        $this->putMlen($mlen);
        if (!$isLast) {
            $this->put(0, 1); // ISUNCOMPRESSED
        }
        $this->put(0, 3); // NBLTYPESL, NBLTYPESI, NBLTYPESD = 1
        $this->put(0, 2); // NPOSTFIX
        $this->put(0, 4); // NDIRECT
        $this->put(0, 2); // context mode of the literal block type
        $this->put(0, 2); // NTREESL = 1, NTREESD = 1
        [$litCode, $litLen] = $this->writeCode($litFreq, $litLens, 256);
        [$cmdCode, $cmdLen] = $this->writeCode($cmdFreq, $cmdLens, 704);
        [$distCode, $distLen] = $this->writeCode($distFreq, $distLens, 64);

        // ---- commands
        $acc = $this->acc;
        $nacc = $this->nacc;
        $buf = $this->buf;
        $insBits = self::INS_BITS;
        $copyBits = self::COPY_BITS;
        $p = $start;
        $cn = \count($cIns);
        for ($k = 0; $k <= $cn; ++$k) {
            if ($k < $cn) {
                $sym = $cmdSym[$k];
                $ins = $cIns[$k];
                $copy = $cCopy[$k];
            } elseif ($tailSym >= 0) {
                $sym = $tailSym;
                $ins = $tail;
                $copy = 0;
            } else {
                break;
            }
            // command symbol
            $acc |= $cmdCode[$sym] << $nacc;
            $nacc += $cmdLen[$sym];
            if ($nacc >= 32) {
                $buf .= \pack('V', $acc & 0xFFFFFFFF);
                $acc >>= 32;
                $nacc -= 32;
            }
            // insert extra bits
            $ic = (self::CELLS_INS[$sym >> 6]) + (($sym >> 3) & 7);
            $xb = $insBits[$ic];
            if ($xb > 0) {
                $acc |= ($ins - self::INS_BASE[$ic]) << $nacc;
                $nacc += $xb;
                if ($nacc >= 32) {
                    $buf .= \pack('V', $acc & 0xFFFFFFFF);
                    $acc >>= 32;
                    $nacc -= 32;
                }
            }
            // copy extra bits
            $cc = (self::CELLS_COPY[$sym >> 6]) + ($sym & 7);
            $xb = $copyBits[$cc];
            if ($xb > 0 && $k < $cn) {
                $acc |= ($copy - self::COPY_BASE[$cc]) << $nacc;
                $nacc += $xb;
                if ($nacc >= 32) {
                    $buf .= \pack('V', $acc & 0xFFFFFFFF);
                    $acc >>= 32;
                    $nacc -= 32;
                }
            }
            // literals
            for ($j = $p, $je = $p + $ins; $j < $je; ++$j) {
                $b = \ord($data[$j]);
                $acc |= $litCode[$b] << $nacc;
                $nacc += $litLen[$b];
                if ($nacc >= 32) {
                    $buf .= \pack('V', $acc & 0xFFFFFFFF);
                    $acc >>= 32;
                    $nacc -= 32;
                }
            }
            $p += $ins;
            if ($k === $cn) {
                break;
            }
            $p += $copy;
            // distance
            if (!$implicit[$k]) {
                $dc = $cDcode[$k];
                $acc |= $distCode[$dc] << $nacc;
                $nacc += $distLen[$dc];
                if ($nacc >= 32) {
                    $buf .= \pack('V', $acc & 0xFFFFFFFF);
                    $acc >>= 32;
                    $nacc -= 32;
                }
                if ($dc >= 16) {
                    $xb = 1 + (($dc - 16) >> 1);
                    $acc |= $cDextra[$k] << $nacc;
                    $nacc += $xb;
                    if ($nacc >= 32) {
                        $buf .= \pack('V', $acc & 0xFFFFFFFF);
                        $acc >>= 32;
                        $nacc -= 32;
                    }
                }
            }
        }
        $this->acc = $acc;
        $this->nacc = $nacc;
        $this->buf = $buf;
    }

    private const CELLS_INS = [0, 0, 0, 0, 8, 8, 0, 16, 8, 16, 16];
    private const CELLS_COPY = [0, 8, 0, 8, 0, 8, 16, 0, 16, 8, 16];

    /**
     * Code lengths (at most 15) of a Huffman code for the given frequencies; all zero when no symbol is used.
     *
     * @param list<int> $freq
     * @return list<int>
     */
    private static function codeLengths(array $freq, int $alpha, int $limit = 15): array
    {
        $lens = \array_fill(0, $alpha, 0);
        $used = [];
        foreach ($freq as $s => $f) {
            if ($f > 0) {
                $used[] = $s;
            }
        }
        $k = \count($used);
        if ($k === 0) {
            return $lens;
        }
        if ($k === 1) {
            $lens[$used[0]] = 1;
            return $lens;
        }
        for ($floor = 1;; $floor <<= 1) {
            $w = [];
            foreach ($used as $s) {
                $w[$s] = \max($freq[$s], $floor);
            }
            \asort($w);
            $ids = \array_keys($w);
            $wt = \array_values($w);
            $par = [];
            $i = 0;
            $j = $k;
            $next = $k;
            for ($m = 0; $m < $k - 1; ++$m) {
                if ($i < $k && ($j >= $next || $wt[$i] <= $wt[$j])) {
                    $a = $i++;
                } else {
                    $a = $j++;
                }
                if ($i < $k && ($j >= $next || $wt[$i] <= $wt[$j])) {
                    $b = $i++;
                } else {
                    $b = $j++;
                }
                $wt[$next] = $wt[$a] + $wt[$b];
                $par[$a] = $next;
                $par[$b] = $next;
                ++$next;
            }
            $depth = [$next - 1 => 0];
            $max = 0;
            for ($id = $next - 2; $id >= 0; --$id) {
                $depth[$id] = $depth[$par[$id]] + 1;
                if ($depth[$id] > $max) {
                    $max = $depth[$id];
                }
            }
            if ($max <= $limit) {
                foreach ($ids as $idx => $s) {
                    $lens[$s] = $depth[$idx];
                }
                return $lens;
            }
        }
    }

    /**
     * Canonical codes, bit-reversed for LSB-first writing.
     *
     * @param list<int> $lens
     * @return list<int>
     */
    private static function codes(array $lens): array
    {
        $cnt = \array_fill(0, 17, 0);
        foreach ($lens as $l) {
            $cnt[$l]++;
        }
        $cnt[0] = 0;
        $next = [0];
        $code = 0;
        for ($l = 1; $l <= 16; $l++) {
            $code = ($code + $cnt[$l - 1]) << 1;
            $next[$l] = $code;
        }
        $out = [];
        foreach ($lens as $s => $l) {
            if ($l === 0) {
                $out[$s] = 0;
                continue;
            }
            $c = $next[$l]++;
            $r = 0;
            for ($b = 0; $b < $l; $b++) {
                $r = ($r << 1) | (($c >> $b) & 1);
            }
            $out[$s] = $r;
        }
        return $out;
    }

    /**
     * Writes the prefix code for the frequencies and returns [codes, lengths] as the writer must use them (a single used symbol, or
     * none, takes zero bits).
     *
     * @param list<int> $freq
     * @param list<int> $lens
     * @return array{list<int>, list<int>}
     */
    private function writeCode(array $freq, array $lens, int $alpha): array
    {
        $w = 0;
        for ($x = $alpha - 1; $x > 0; $x >>= 1) {
            $w++;
        }
        $used = [];
        foreach ($lens as $s => $l) {
            if ($l > 0) {
                $used[] = $s;
            }
        }
        $k = \count($used);
        if ($k <= 1) {
            $this->put(1, 2);
            $this->put(0, 2);
            $this->put($k === 1 ? $used[0] : 0, $w);
            return [\array_fill(0, $alpha, 0), \array_fill(0, $alpha, 0)];
        }
        if ($k <= 4) {
            // a simple code: the lengths are fixed by NSYM
            \usort($used, static fn (int $a, int $b): int => $freq[$b] <=> $freq[$a] ?: $a <=> $b);
            $lens = \array_fill(0, $alpha, 0);
            $order = $used;
            if ($k === 2) {
                $fixed = [1, 1];
                $tree = 0;
            } elseif ($k === 3) {
                $fixed = [1, 2, 2];
                $tree = 0;
            } else {
                $c0 = 2 * ($freq[$used[0]] + $freq[$used[1]] + $freq[$used[2]] + $freq[$used[3]]);
                $c1 = $freq[$used[0]] + 2 * $freq[$used[1]] + 3 * ($freq[$used[2]] + $freq[$used[3]]);
                if ($c1 < $c0) {
                    $fixed = [1, 2, 3, 3];
                    $tree = 1;
                } else {
                    $fixed = [2, 2, 2, 2];
                    $tree = 0;
                }
            }
            foreach ($order as $i => $s) {
                $lens[$s] = $fixed[$i];
            }
            $this->put(1, 2);
            $this->put($k - 1, 2);
            foreach ($order as $s) {
                $this->put($s, $w);
            }
            if ($k === 4) {
                $this->put($tree, 1);
            }
            return [self::codes($lens), $lens];
        }

        // ---- a complex code
        $last = $alpha - 1;
        while ($lens[$last] === 0) {
            --$last;
        }
        $tok = []; // [code length symbol, extra value, extra bits]
        $prev = 8;
        $i = 0;
        while ($i <= $last) {
            $v = $lens[$i];
            $r = 1;
            while ($i + $r <= $last && $lens[$i + $r] === $v) {
                ++$r;
            }
            $i += $r;
            if ($v === 0) {
                if ($r < 3) {
                    for ($q = 0; $q < $r; $q++) {
                        $tok[] = [0, 0, 0];
                    }
                } else {
                    self::repeat($tok, 17, 3, $r);
                }
            } else {
                if ($v !== $prev) {
                    $tok[] = [$v, 0, 0];
                    $prev = $v;
                    --$r;
                }
                if ($r < 3) {
                    for ($q = 0; $q < $r; $q++) {
                        $tok[] = [$v, 0, 0];
                    }
                } else {
                    self::repeat($tok, 16, 2, $r);
                }
            }
        }
        $clFreq = \array_fill(0, 18, 0);
        foreach ($tok as $t) {
            $clFreq[$t[0]]++;
        }
        $distinct = 0;
        $only = 0;
        foreach ($clFreq as $s => $f) {
            if ($f > 0) {
                $distinct++;
                $only = $s;
            }
        }
        $cl = self::codeLengths($clFreq, 18, 5);
        $this->put(0, 2); // HSKIP
        if ($distinct === 1) {
            $cl = \array_fill(0, 18, 0);
            $cl[$only] = 4;
            $count = 18;
        } else {
            $count = 18;
            while ($cl[self::CL_ORDER[$count - 1]] === 0) {
                --$count;
            }
        }
        for ($i = 0; $i < $count; $i++) {
            [$bits, $nb] = self::CL_ENC[$cl[self::CL_ORDER[$i]]];
            $this->put($bits, $nb);
        }
        if ($distinct === 1) {
            $clCode = \array_fill(0, 18, 0);
            $clLen = \array_fill(0, 18, 0);
        } else {
            $clCode = self::codes($cl);
            $clLen = $cl;
        }
        foreach ($tok as [$s, $x, $xb]) {
            $this->put($clCode[$s], $clLen[$s]);
            if ($xb > 0) {
                $this->put($x, $xb);
            }
        }
        return [self::codes($lens), $lens];
    }

    /**
     * Appends the repeat codes for a run of $r (>= 3) equal lengths: consecutive repeat codes of one kind combine as the decoder's
     * "repeat = (repeat - 2) << extra + bits + 3".
     *
     * @param list<array{int, int, int}> $tok
     */
    private static function repeat(array &$tok, int $code, int $xb, int $r): void
    {
        $mask = (1 << $xb) - 1;
        $r -= 3;
        $digits = [];
        for (;;) {
            $digits[] = $r & $mask;
            $r >>= $xb;
            if ($r === 0) {
                break;
            }
            --$r;
        }
        for ($i = \count($digits) - 1; $i >= 0; --$i) {
            $tok[] = [$code, $digits[$i], $xb];
        }
    }
}
