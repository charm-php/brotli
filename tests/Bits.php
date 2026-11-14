<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

/** A little-endian bit writer for building Brotli streams by hand in the tests. */
final class Bits
{
    private string $bytes = '';
    private int $acc = 0;
    private int $n = 0;

    /** Writes the low $k bits of $v, least significant first. */
    public function put(int $v, int $k): self
    {
        for ($i = 0; $i < $k; $i++) {
            $this->acc |= (($v >> $i) & 1) << $this->n;
            if (++$this->n === 8) {
                $this->bytes .= chr($this->acc);
                $this->acc = 0;
                $this->n = 0;
            }
        }
        return $this;
    }

    /** Writes a prefix code given as a string of '0' and '1' (the first character is the first bit). */
    public function code(string $bits): self
    {
        foreach (str_split($bits) as $c) {
            $this->put((int) $c, 1);
        }
        return $this;
    }

    /** Zero bits up to the next byte boundary. */
    public function align(): self
    {
        if ($this->n > 0) {
            $this->put(0, 8 - $this->n);
        }
        return $this;
    }

    public function raw(string $s): self
    {
        $this->align();
        $this->bytes .= $s;
        return $this;
    }

    public function bytes(): string
    {
        $c = clone $this;
        return $c->align()->bytes;
    }
}
