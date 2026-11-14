<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

use Charm\Brotli\{Brotli, Decoder};

/** Helpers for the streaming tests: cutting a string into chunks, and running a Decoder over them. */
final class Chunks
{
    public const PATTERNS = ['one', 'bytes', 'random', 'random-with-empty', '4097'];

    /** @return list<string> */
    public static function split(string $s, string $pattern, int $seed = 1): array
    {
        $n = strlen($s);
        switch ($pattern) {
            case 'one':
                return [$s];
            case 'bytes':
                return $n === 0 ? [] : str_split($s, 1);
            case '4097':
                return $n === 0 ? [] : str_split($s, 4097);
        }
        mt_srand($seed);
        $max = max(1, intdiv($n, 3));
        $out = [];
        for ($i = 0; $i < $n;) {
            if ($pattern === 'random-with-empty' && mt_rand(0, 2) === 0) {
                $out[] = '';
                continue;
            }
            $len = mt_rand(0, 2) === 0 ? mt_rand(1, 20) : mt_rand(1, min($max, 3000));
            $out[] = substr($s, $i, $len);
            $i += $len;
        }
        return $out;
    }

    /**
     * Decodes the chunks with a Decoder.
     *
     * @param list<string> $chunks
     * @return string|null the output, or null when a \UnexpectedValueException was thrown (in decode() or finish())
     */
    public static function decode(array $chunks, ?int $maxSize = null): ?string
    {
        $d = new Decoder($maxSize);
        $out = '';
        try {
            foreach ($chunks as $c) {
                $out .= $d->decode($c);
            }
            return $out . $d->finish();
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    /** What Brotli::decompress() gives: the output, or null when it throws \UnexpectedValueException. */
    public static function oneShot(string $br, ?int $maxSize = null): ?string
    {
        try {
            return Brotli::decompress($br, $maxSize);
        } catch (\UnexpectedValueException) {
            return null;
        }
    }
}
