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
    /** Bytes of input kept back (not decoded yet) when streaming: a command that needs more than this is retried from the last stop. */
    private const SLACK = 4096;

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

    private string $src = '';
    private int $len = 0;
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

    // ---- state carried from one meta-block to the next
    /** 0: stream header next, 1: meta-blocks, 2: the last meta-block is done, 3: the stream has ended */
    private int $stage = 0;
    private int $window = 0;
    /** the output kept as history (the whole output for decode(); the tail of it, at least a window, when streaming) */
    private string $hist = '';
    /** bytes of output over the whole stream */
    private int $total = 0;
    /** set once an error is known to come from real input, not from reading past the end of the buffered input */
    private bool $certain = false;

    // ---- streaming
    private bool $streaming;
    /** input not yet consumed (from the byte holding the next bit to read) */
    private string $buf = '';
    /** bits of the first byte of $buf already consumed */
    private int $skip = 0;
    /** do not try again before the buffered input has this many bytes */
    private int $retryAt = 0;
    /** commands() stops at a command boundary once the input loaded reaches this byte (PHP_INT_MAX: never) */
    private int $stop = \PHP_INT_MAX;
    /** a meta-block suspended at a command boundary: locals of commands(), to continue it with more input */
    private ?array $resume = null;
    private bool $suspended = false;
    /** fill() does not throw but sets $trunc (commands() checks it) */
    private bool $soft = false;
    private bool $trunc = false;
    private bool $inCommands = false;
    private int $resumeMlen = 0;
    private bool $resumeLast = false;
    /** the length of the suspended meta-block is already in $total */
    private bool $counted = false;

    private function __construct(private readonly ?int $maxSize, bool $streaming)
    {
        $this->streaming = $streaming;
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

    /** Decodes one complete stream. */
    public static function decode(string $src, ?int $maxSize): string
    {
        self::init();
        $d = new self($maxSize, false);
        $d->len = \strlen($src);
        $d->src = $src . "\0\0\0\0\0\0\0\0";
        while ($d->stage < 2) {
            $d->unit();
        }
        $d->end();
        return $d->hist;
    }

    /** An incremental decoder; $maxSize counts the output of the whole stream. */
    public static function stream(?int $maxSize): self
    {
        self::init();
        return new self($maxSize, true);
    }

    /**
     * Adds input and returns the output of the meta-blocks it completed. A meta-block that cannot be decoded from the buffered input is
     * tried again only once the buffered input has doubled, so the work stays linear.
     */
    public function push(string $chunk): string
    {
        if ($this->stage === 3) {
            if ($chunk !== '') {
                $this->fail('data after the end of the stream');
            }
            return '';
        }
        $this->buf .= $chunk;
        $l = \strlen($this->buf);
        if ($l === 0 || $l < $this->retryAt) {
            return '';
        }
        return $this->pump(false);
    }

    /** Ends the input: decodes what is buffered and throws if the stream is not complete. */
    public function finish(): string
    {
        if ($this->stage === 3) {
            return '';
        }
        return $this->pump(true);
    }

    private function pump(bool $final): string
    {
        $this->len = \strlen($this->buf);
        $this->src = $this->buf . "\0\0\0\0\0\0\0\0";
        $this->bits = 0;
        $this->n = 0;
        $this->pos = 0;
        $skip = $this->skip;
        if ($skip > 0) {
            $this->read($skip);
        }
        $this->suspended = false;
        $this->stop = $final ? \PHP_INT_MAX : \max(0, $this->len - self::SLACK - 8);
        $pieces = [];
        $mark = \strlen($this->hist);
        $commit = $skip;
        $tried = false;
        while ($this->stage < 3) {
            $commit = ($this->pos << 3) - $this->n;
            if ($commit >= ($this->len << 3) && $this->stage < 2) {
                if ($final) {
                    throw new Incomplete();
                }
                break;
            }
            $this->certain = false;
            if ($this->stage < 2) {
                try {
                    $this->unit();
                } catch (\Throwable $e) {
                    if ($final || $this->certain || ($this->inCommands && !$e instanceof Incomplete)) {
                        throw $e;
                    }
                    // (zero padding past the end of the input can make the stream look invalid: wait for more input)
                    $tried = true;
                    break;
                }
            }
            // the output of this unit, and trimming of the history
            $h = \strlen($this->hist);
            if ($h > $mark) {
                $pieces[] = \substr($this->hist, $mark);
            }
            $mark = $h;
            $w = $this->window;
            if ($h > $w + ($w > 65536 ? $w : 65536)) {
                $this->hist = \substr($this->hist, -$w);
                $mark = $w;
            }
            if ($this->suspended) {
                // (a long meta-block, decoded as far as the input allows)
                $commit = ($this->pos << 3) - $this->n;
                $tried = true;
                break;
            }
            if ($this->stage === 2) {
                $commit = ($this->pos << 3) - $this->n;
                try {
                    $this->end();
                } catch (\Throwable $e) {
                    if ($final || $this->certain) {
                        throw $e;
                    }
                    $tried = true;
                    break;
                }
                $this->stage = 3;
            }
        }
        if ($this->stage === 3) {
            $this->buf = '';
        } else {
            $this->buf = \substr($this->buf, $commit >> 3);
            $this->skip = $commit & 7;
            $l = \strlen($this->buf);
            $this->retryAt = $tried ? \max(2 * $l, $l + 1) : 0;
        }
        $this->src = '';
        return \count($pieces) === 1 ? $pieces[0] : \implode('', $pieces);
    }

    private function fail(string $msg): never
    {
        throw new \UnexpectedValueException('Invalid Brotli stream: ' . $msg . '.');
    }

    private function fill(): void
    {
        if ($this->pos <= $this->len) {
            $this->bits |= \unpack('V', $this->src, $this->pos)[1] << $this->n;
        } elseif (($this->pos << 3) - $this->n > ($this->len << 3)) {
            if (!$this->soft) {
                throw new Incomplete();
            }
            $this->trunc = true;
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
            throw new Incomplete();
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

    /** Decodes the stream header or one meta-block, from the bit position the reader is at. */
    private function unit(): void
    {
        if ($this->stage === 0) {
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
            $this->check();
            $this->window = (1 << $wbits) - 16;
            $this->stage = 1;
            return;
        }

        if ($this->resume !== null) {
            $this->finishBlock($this->resumeMlen, $this->resumeLast);
            return;
        }
        $last = $this->read(1);
        if ($last === 1 && $this->read(1) === 1) {
            $this->check();
            $this->stage = 2;
            return;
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
                throw new Incomplete();
            }
            $this->seek($p + $skip);
            if ($last === 1) {
                $this->stage = 2; // (libbrotli accepts a last meta-block that is metadata: the stream ends after it)
            }
            return;
        }
        $nibbles = 4 + $nib;
        $mlen = $this->read(4 * $nibbles);
        if ($nibbles > 4 && ($mlen >> (4 * ($nibbles - 1))) === 0) {
            $this->fail('meta-block length has a zero last nibble');
        }
        $mlen++;
        if ($this->maxSize !== null && $this->total + $mlen > $this->maxSize) {
            $this->check();
            $this->certain = true;
            throw new \UnexpectedValueException("Brotli output would exceed the size limit of {$this->maxSize} bytes.");
        }
        if ($last === 0 && $this->read(1) === 1) {
            $p = $this->align();
            if ($p + $mlen > $this->len) {
                throw new Incomplete();
            }
            $this->hist .= \substr($this->src, $p, $mlen);
            $this->seek($p + $mlen);
        } else {
            $this->readHeader($mlen);
            $this->resumeMlen = $mlen;
            $this->resumeLast = $last === 1;
            $this->finishBlock($mlen, $last === 1);
            return;
        }
        $this->check();
        $this->total += $mlen;
        if ($last === 1) {
            $this->stage = 2;
        }
    }

    /** Decodes the commands of the current meta-block, or as many as the buffered input allows (then $resume is set). */
    private function finishBlock(int $mlen, bool $last): void
    {
        $this->suspended = false;
        $this->hist = $this->commands($mlen, $this->takeHist(), $this->window);
        if (!$this->counted) {
            $this->total += $mlen;
            $this->counted = true;
        }
        if ($this->suspended) {
            return;
        }
        $this->counted = false;
        $this->resume = null;
        if ($last) {
            $this->stage = 2;
        }
    }

    /** Throws Incomplete if what was just decoded used bytes beyond the end of the input (they were zero padding). */
    private function check(): void
    {
        if (($this->pos << 3) - $this->n > ($this->len << 3)) {
            throw new Incomplete();
        }
    }

    private function takeHist(): string
    {
        $h = $this->hist;
        $this->hist = '';
        return $h;
    }

    /** Ends the stream: zero padding to a byte boundary, then nothing. */
    private function end(): void
    {
        $this->check();
        $this->certain = true;
        $p = $this->align();
        if ($p < $this->len) {
            $this->fail('data after the end of the stream');
        }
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
        $remaining = $mlen;
        if ($this->resume !== null) {
            [$cntL, $cntI, $cntD, $typeL, $typeI, $typeD, $ring, $ri, $remaining, $this->type, $this->prev] = $this->resume;
            $lb = $typeL << 6;
            $lm = $modeOff[$typeL];
            $cb = $cmdBase[$typeI];
        }
        $stop = $this->stop;
        $outLen = \strlen($out);
        $orig = $outLen;
        // Streaming, near the end of the buffered input ($pos >= $stop): the output continues in $out while $base holds the history
        // before that point ($bl bytes, $outLen counts both), and a snapshot is taken at every command. If the input runs out inside a
        // command, decoding stops at the last snapshot with the finished commands kept, and continues when more input arrives.
        $base = '';
        $bl = 0;

        $this->soft = $this->streaming;
        $this->trunc = false;
        $this->inCommands = true;
        while ($remaining > 0) {
            if ($pos >= $stop) {
                if (($pos << 3) - $n > ($len << 3)) {
                    goto trunc; // (what was decoded last used zero padding: it is not finished)
                }
                if ($stop >= 0) {
                    $base = $out;
                    $out = '';
                    $bl = $outLen;
                    $stop = -1;
                }
                $sPos = $pos;
                $sN = $n;
                $sCntL = $cntL;
                $sCntI = $cntI;
                $sCntD = $cntD;
                $sTypeL = $typeL;
                $sTypeI = $typeI;
                $sTypeD = $typeD;
                $sRing = $ring;
                $sRi = $ri;
                $sRem = $remaining;
                $sOut = $outLen;
                $sType = $this->type;
                $sPrev = $this->prev;
            }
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
                    goto trunc;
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
                        goto trunc;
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
                        goto trunc;
                    }
                    $pos += 4;
                    $n += 32;
                }
                $copy += $bits & ((1 << $x) - 1);
                $bits >>= $x;
                $n -= $x;
            }
            if ($ins > $remaining) {
                if (($pos << 3) - $n > ($len << 3)) {
                    goto trunc;
                }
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
                                goto trunc;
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
                    $k = $outLen - $bl;
                    if ($k > 1) {
                        $p1 = \ord($out[$k - 1]);
                        $p2 = \ord($out[$k - 2]);
                    } elseif ($bl === 0) {
                        $p1 = $k > 0 ? \ord($out[0]) : 0;
                        $p2 = 0;
                    } elseif ($k > 0) {
                        $p1 = \ord($out[0]);
                        $p2 = \ord($base[$bl - 1]);
                    } else {
                        $p1 = \ord($base[$bl - 1]);
                        $p2 = $bl > 1 ? \ord($base[$bl - 2]) : 0;
                    }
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
                                    goto trunc;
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
                        goto trunc;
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
                        if (($pos << 3) - $n > ($len << 3)) {
                            goto trunc;
                        }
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
                            goto trunc;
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
                    if (($pos << 3) - $n > ($len << 3)) {
                        goto trunc;
                    }
                    $this->fail('copy length past the end of the meta-block');
                }
                $q = $outLen - $d - $bl;
                if ($q >= 0) {
                    if ($d >= $copy) {
                        $out .= \substr($out, $q, $copy);
                    } else {
                        $out .= \substr(\str_repeat(\substr($out, $q, $d), \intdiv($copy, $d) + 1), 0, $copy);
                    }
                } else {
                    // (the source starts in $base)
                    $p = $outLen - $d;
                    $la = $bl - $p;
                    if ($la >= $copy) {
                        $out .= \substr($base, $p, $copy);
                    } elseif ($outLen - $bl >= $copy - $la) {
                        $out .= \substr($base, $p, $la) . \substr($out, 0, $copy - $la);
                    } else {
                        $out .= \substr(\str_repeat(\substr($base, $p, $la) . $out, \intdiv($copy, $d) + 1), 0, $copy);
                    }
                }
                $outLen += $copy;
                $remaining -= $copy;
                if ($dcode !== 0) {
                    $ri = ($ri + 1) & 3;
                    $ring[$ri] = $d;
                }
            } else {
                if ($copy < 4 || $copy > 24) {
                    if (($pos << 3) - $n > ($len << 3)) {
                        goto trunc;
                    }
                    $this->fail('invalid static dictionary reference length');
                }
                $wid = $d - $maxd - 1;
                $nb = Tables::SIZE_BITS[$copy];
                $tid = $wid >> $nb;
                if ($tid >= 121) {
                    if (($pos << 3) - $n > ($len << 3)) {
                        goto trunc;
                    }
                    $this->fail('invalid static dictionary transform');
                }
                $w = \substr(self::dictionary(), Tables::OFFSETS[$copy] + ($wid & ((1 << $nb) - 1)) * $copy, $copy);
                $w = self::transform($w, $tid);
                $wl = \strlen($w);
                if ($wl > $remaining) {
                    if (($pos << 3) - $n > ($len << 3)) {
                        goto trunc;
                    }
                    $this->fail('static dictionary word past the end of the meta-block');
                }
                $out .= $w;
                $outLen += $wl;
                $remaining -= $wl;
            }
        }
        if (($pos << 3) - $n > ($len << 3)) {
            goto trunc;
        }
        if (!$this->trunc && ($pos << 3) - $n <= ($len << 3)) {
            goto done;
        }

        trunc:
        $this->soft = false;
        $this->inCommands = false;
        if ($stop !== -1) {
            // (the input may be incomplete: put the history back as it was, to decode this meta-block again later)
            $this->hist = \substr($out, 0, $orig);
            throw new Incomplete();
        }
        // (out of input, or zero padding mistaken for input: stop at the last command that was finished)
        $keep = $sOut - $bl;
        $base .= \strlen($out) === $keep ? $out : \substr($out, 0, $keep);
        $this->resume = [$sCntL, $sCntI, $sCntD, $sTypeL, $sTypeI, $sTypeD, $sRing, $sRi, $sRem, $sType, $sPrev];
        $this->pos = $sPos;
        $this->n = $sN;
        $this->suspended = true;
        return $base;

        done:
        $this->soft = false;
        $this->inCommands = false;
        if ($stop === -1) {
            $base .= $out;
            $out = $base;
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
