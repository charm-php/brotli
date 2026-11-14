<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

use Charm\Brotli\Internal\Decoder;

/** Deterministic test inputs (fixed seeds): the same bytes on every PHP version and machine. */
final class Inputs
{
    /** @var array<string, string> */
    private static array $cache = [];
    /** @var list<string>|null */
    private static ?array $words = null;

    /** @return list<string> words of 4..12 bytes taken from the static dictionary */
    private static function words(): array
    {
        if (self::$words === null) {
            $dict = Decoder::dictionary();
            mt_srand(12345);
            $w = [];
            for ($i = 0; $i < 1500; $i++) {
                $len = mt_rand(4, 10);
                $offset = self::offset($len);
                $w[] = substr($dict, $offset + mt_rand(0, 1023) * $len, $len);
            }
            self::$words = $w;
        }
        return self::$words;
    }

    private static function offset(int $len): int
    {
        return \Charm\Brotli\Internal\Tables::OFFSETS[$len];
    }

    public static function get(string $name): string
    {
        return self::$cache[$name] ??= self::make($name);
    }

    private static function make(string $name): string
    {
        switch ($name) {
            case 'empty':
                return '';
            case 'one':
                return 'x';
            case 'tiny':
                return 'abc';
            case 'prose': // dictionary words with spaces, punctuation, capitals: hits the static dictionary with many transforms
                return self::prose(1, 40000);
            case 'prose-small':
                return self::prose(2, 6000);
            case 'html':
                return self::html(3, 30000);
            case 'mixed': // prose, html and structured numbers
                return self::prose(4, 40000) . self::html(5, 30000) . self::numbers(6, 30000) . self::prose(7, 20000);
            case 'prose-1m': // for the benchmark
                return self::prose(21, 1200000);
            case 'mixed-small':
                return self::prose(14, 10000) . self::html(15, 8000) . self::numbers(16, 6000);
            case 'numbers':
                return self::numbers(8, 40000);
            case 'random':
                mt_srand(9);
                $s = '';
                for ($i = 0; $i < 20000; $i++) {
                    $s .= chr(mt_rand(0, 255));
                }
                return $s;
            case 'binary': // structured binary: little-endian records with slowly changing fields
                mt_srand(10);
                $s = '';
                $t = 1000000;
                for ($i = 0; $i < 6000; $i++) {
                    $t += mt_rand(0, 40);
                    $s .= pack('VvCC', $t, mt_rand(0, 300), mt_rand(0, 3), 0) . "\0\0\0\0";
                }
                return $s;
            case 'runs':
                return str_repeat('a', 5000) . str_repeat("\xff\x00", 3000) . 'tail';
            case 'big': // about 3 MB: lines with a few varying fields
                mt_srand(11);
                $s = '';
                $n = 0;
                while (strlen($s) < 3000000) {
                    $s .= 'row ' . ($n++ % 997) . ' status=' . ['ok', 'failed', 'pending'][mt_rand(0, 2)] . ' user=u' . mt_rand(1, 20) . " path=/var/log/app/" . mt_rand(1, 6) . ".log\n";
                }
                return $s;
            case 'utf8': // two- and three-byte UTF-8 (context mode 2 and uppercase transforms of non-ASCII words)
                mt_srand(13);
                $parts = ['Ærlig', 'øl', 'åpen', 'Привет', 'мир', 'данные', '日本語', 'テキスト', 'ñandú', 'élève', 'straße'];
                $s = '';
                while (strlen($s) < 20000) {
                    $s .= $parts[mt_rand(0, count($parts) - 1)] . (mt_rand(0, 5) === 0 ? ".\n" : ' ');
                }
                return $s;
        }
        throw new \InvalidArgumentException("unknown input $name");
    }

    private static function prose(int $seed, int $size): string
    {
        $w = self::words();
        mt_srand($seed);
        $s = '';
        $capital = true;
        while (strlen($s) < $size) {
            $word = $w[mt_rand(0, count($w) - 1)];
            $r = mt_rand(0, 40);
            if ($capital || $r === 0) {
                $word = ucfirst($word);
            } elseif ($r === 1) {
                $word = strtoupper($word);
            } elseif ($r === 2) {
                $word = substr($word, 0, -1);
            }
            $capital = false;
            $s .= $word;
            $r = mt_rand(0, 14);
            if ($r === 0) {
                $s .= '. ';
                $capital = true;
            } elseif ($r === 1) {
                $s .= ', ';
            } elseif ($r === 2) {
                $s .= "ing ";
            } elseif ($r === 3) {
                $s .= '" ';
            } else {
                $s .= ' ';
            }
        }
        return $s;
    }

    private static function html(int $seed, int $size): string
    {
        $w = self::words();
        mt_srand($seed);
        $tags = ['div', 'span', 'p', 'a href="/x"', 'li', 'td', 'h2', 'em'];
        $s = "<!DOCTYPE html>\n<html><head><title>" . ucfirst($w[0]) . "</title></head><body>\n";
        while (strlen($s) < $size) {
            $t = $tags[mt_rand(0, count($tags) - 1)];
            $close = explode(' ', $t)[0];
            $s .= "<$t class=\"" . $w[mt_rand(0, 50)] . "\">" . ucfirst($w[mt_rand(0, 1499)]) . ' ' . $w[mt_rand(0, 1499)] . "</$close>\n";
        }
        return $s . "</body></html>\n";
    }

    private static function numbers(int $seed, int $size): string
    {
        mt_srand($seed);
        $s = '';
        $x = 100;
        while (strlen($s) < $size) {
            $x += mt_rand(-5, 9);
            $s .= $x . ',' . mt_rand(0, 99) . ".5\n";
        }
        return $s;
    }
}
