<?php

// Fuzzers against the system libbrotli (through tests/tools/serve.py).
//
//   php tests/tools/fuzz.php compress [cases] [seed]   random inputs: Brotli::compress() output must decode with libbrotli and with
//                                                      Brotli::decompress() to the input
//   php tests/tools/fuzz.php decode   [cases] [seed]   libbrotli streams (random quality, window, mode, block size, NPOSTFIX, NDIRECT,
//                                                      flushes) damaged at random (bit flips, truncation, inserted or deleted bytes,
//                                                      random bytes): Brotli::decompress() must return the same bytes as libbrotli, or
//                                                      throw \UnexpectedValueException exactly when libbrotli rejects the stream
//
//   php tests/tools/fuzz.php stream-decode [cases] [seed]   the same damaged streams, but valid ones too, through the streaming Decoder in random
//                                                      chunks (including empty and 1-byte ones): same output, or an exception exactly when
//                                                      Brotli::decompress() and libbrotli reject; with a random $maxSize half of the time
//   php tests/tools/fuzz.php stream-encode [cases] [seed]   random inputs through the streaming Encoder in random chunks with random flush()
//                                                      calls: the stream decodes with libbrotli, Brotli::decompress() and the Decoder; without
//                                                      flush() it equals Brotli::compress()
//
// A mismatch is printed with the seed and case number; the stream is saved to the system temp directory.

declare(strict_types=1);

use Charm\Brotli\{Brotli, Decoder, Encoder};
use Charm\Brotli\Tests\{Cli, Inputs};

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$mode = $argv[1] ?? 'compress';
$cases = (int) ($argv[2] ?? 1000);
$seed = (int) ($argv[3] ?? 1);

if (!Cli::available()) {
    fwrite(STDERR, "python3 with libbrotli is not available\n");
    exit(2);
}
set_error_handler(static function (int $no, string $msg, string $file, int $line): never {
    throw new ErrorException("PHP warning escaped: $msg", 0, $no, $file, $line);
});

function randomBytes(int $n): string
{
    $s = '';
    while ($n-- > 0) {
        $s .= chr(mt_rand(0, 255));
    }
    return $s;
}

function randomInput(): string
{
    $kind = mt_rand(0, 9);
    $len = mt_rand(0, 3) === 0 ? mt_rand(0, 300000) : mt_rand(0, 3000);
    switch ($kind) {
        case 0: // random bytes
            $s = '';
            for ($i = 0; $i < $len; $i++) {
                $s .= chr(mt_rand(0, 255));
            }
            return $s;
        case 1: // small alphabet
            $k = mt_rand(1, 6);
            $s = '';
            for ($i = 0; $i < $len; $i++) {
                $s .= chr(97 + mt_rand(0, $k - 1));
            }
            return $s;
        case 2: // runs
            $s = '';
            while (strlen($s) < $len) {
                $s .= str_repeat(chr(mt_rand(0, 255)), mt_rand(1, 700));
            }
            return substr($s, 0, $len);
        case 3: // repeated chunks with edits
            $chunk = '';
            for ($i = mt_rand(1, 400); $i--;) {
                $chunk .= chr(mt_rand(0, 255));
            }
            $s = '';
            while (strlen($s) < $len) {
                $s .= $chunk;
                if (mt_rand(0, 3) === 0) {
                    $s .= chr(mt_rand(0, 255));
                }
            }
            return substr($s, 0, $len);
        case 4:
            return substr(Inputs::get('prose'), mt_rand(0, 100), $len);
        case 5:
            return substr(Inputs::get('html'), mt_rand(0, 100), $len);
        case 6:
            return substr(Inputs::get('binary'), mt_rand(0, 100), $len);
        case 7:
            return substr(Inputs::get('numbers'), mt_rand(0, 100), $len);
        case 8: // skewed bytes
            $s = '';
            for ($i = 0; $i < $len; $i++) {
                $s .= chr((int) (mt_rand(0, 255) * mt_rand(0, 255) / 255));
            }
            return $s;
        default: // text with long distances
            $a = substr(Inputs::get('mixed'), mt_rand(0, 50000), mt_rand(100, 5000));
            return $a . randomBytes(mt_rand(0, 2000)) . $a . substr($a, 3, 300);
    }
}

function randomParams(): array
{
    $p = ['quality' => mt_rand(0, 11), 'lgwin' => mt_rand(10, 24)];
    if (mt_rand(0, 2) === 0) {
        $p['mode'] = mt_rand(0, 2);
    }
    if (mt_rand(0, 3) === 0) {
        $p['lgblock'] = mt_rand(16, 24);
    }
    if (mt_rand(0, 3) === 0) {
        $post = mt_rand(0, 3);
        $p['npostfix'] = $post;
        $p['ndirect'] = mt_rand(0, 15) << $post;
    }
    if (mt_rand(0, 5) === 0) {
        $p['disable_literal_context_modeling'] = true;
    }
    if (mt_rand(0, 4) === 0) {
        $p['flush_every'] = mt_rand(1, 5000);
    }
    return $p;
}

function save(string $name, string $data): string
{
    $f = sys_get_temp_dir() . "/brotli-fuzz-$name";
    file_put_contents($f, $data);
    return $f;
}

mt_srand($seed);
$t0 = microtime(true);
$stats = [];
$bad = 0;

if ($mode === 'compress') {
    for ($c = 1; $c <= $cases; $c++) {
        $in = randomInput();
        $br = Brotli::compress($in);
        $ref = Cli::decompress($br);
        if ($ref !== $in) {
            $bad++;
            echo "MISMATCH case $c (seed $seed): libbrotli ", $ref === null ? 'rejects' : 'decodes to other bytes', ' our stream; saved ', save("$seed-$c.br", $br), "\n";
            continue;
        }
        if (Brotli::decompress($br) !== $in) {
            $bad++;
            echo "MISMATCH case $c (seed $seed): our decoder does not read our stream; saved ", save("$seed-$c.br", $br), "\n";
        }
        $stats['bytes in'] = ($stats['bytes in'] ?? 0) + strlen($in);
        $stats['bytes out'] = ($stats['bytes out'] ?? 0) + strlen($br);
    }
} elseif ($mode === 'decode') {
    $bases = [];
    for ($c = 1; $c <= $cases; $c++) {
        if ($c === 1 || mt_rand(0, 24) === 0) {
            $in = randomInput();
            if (strlen($in) > 60000) {
                $in = substr($in, 0, 60000);
            }
            $bases = [Cli::compress($in, randomParams())];
        }
        $good = $bases[0];
        $s = $good;
        $n = strlen($s);
        $how = mt_rand(0, 6);
        if ($n === 0) {
            continue;
        }
        switch ($how) {
            case 0:
            case 1: // flip 1-3 bits
                for ($k = mt_rand(1, 3); $k--;) {
                    $i = mt_rand(0, $n - 1);
                    $s[$i] = chr(ord($s[$i]) ^ (1 << mt_rand(0, 7)));
                }
                $kind = 'flip';
                break;
            case 2: // flip in the first 40 bytes (headers and trees)
                $i = mt_rand(0, min($n, 40) - 1);
                $s[$i] = chr(ord($s[$i]) ^ (1 << mt_rand(0, 7)));
                $kind = 'flip-head';
                break;
            case 3:
                $s = substr($s, 0, mt_rand(0, $n - 1));
                $kind = 'truncate';
                break;
            case 4:
                $i = mt_rand(0, $n);
                $s = substr($s, 0, $i) . chr(mt_rand(0, 255)) . substr($s, $i);
                $kind = 'insert';
                break;
            case 5:
                $i = mt_rand(0, $n - 1);
                $s = substr($s, 0, $i) . substr($s, $i + 1);
                $kind = 'delete';
                break;
            default:
                $i = mt_rand(0, $n - 1);
                $s[$i] = chr(mt_rand(0, 255));
                $kind = 'byte';
        }
        $ref = Cli::decompress($s);
        try {
            $ours = Brotli::decompress($s);
        } catch (\UnexpectedValueException) {
            $ours = null;
        }
        if ($ref === $ours) {
            $key = $ref === null ? "$kind: both reject" : "$kind: both accept";
            $stats[$key] = ($stats[$key] ?? 0) + 1;
            continue;
        }
        $bad++;
        $what = $ref === null ? 'libbrotli rejects, we accept' : ($ours === null ? 'libbrotli accepts, we reject' : 'different output');
        echo "MISMATCH case $c (seed $seed, $kind): $what; saved ", save("$seed-$c.br", $s), "\n";
    }
} elseif ($mode === 'stream-decode') {
    $bases = [];
    $streamed = static function (string $s, ?int $max): ?string {
        $d = new Decoder($max);
        $out = '';
        $n = strlen($s);
        try {
            for ($i = 0; $i < $n;) {
                $len = mt_rand(0, 3) === 0 ? mt_rand(0, 12) : mt_rand(1, 9000);
                $out .= $d->decode(substr($s, $i, $len));
                $i += $len;
            }
            return $out . $d->finish();
        } catch (\UnexpectedValueException) {
            return null;
        }
    };
    for ($c = 1; $c <= $cases; $c++) {
        if ($c === 1 || mt_rand(0, 24) === 0) {
            $in = randomInput();
            if (strlen($in) > 60000) {
                $in = substr($in, 0, 60000);
            }
            $bases = [Cli::compress($in, randomParams()), $in];
        }
        $s = $bases[0];
        $n = strlen($s);
        $how = mt_rand(0, 7);
        if ($n === 0) {
            continue;
        }
        switch ($how) {
            case 0: // intact
                $kind = 'intact';
                break;
            case 1:
            case 2:
                for ($k = mt_rand(1, 3); $k--;) {
                    $i = mt_rand(0, $n - 1);
                    $s[$i] = chr(ord($s[$i]) ^ (1 << mt_rand(0, 7)));
                }
                $kind = 'flip';
                break;
            case 3:
                $i = mt_rand(0, min($n, 40) - 1);
                $s[$i] = chr(ord($s[$i]) ^ (1 << mt_rand(0, 7)));
                $kind = 'flip-head';
                break;
            case 4:
                $s = substr($s, 0, mt_rand(0, $n - 1));
                $kind = 'truncate';
                break;
            case 5:
                $s .= randomBytes(mt_rand(1, 20));
                $kind = 'trailing';
                break;
            case 6:
                $i = mt_rand(0, $n);
                $s = substr($s, 0, $i) . chr(mt_rand(0, 255)) . substr($s, $i);
                $kind = 'insert';
                break;
            default:
                $i = mt_rand(0, $n - 1);
                $s = substr($s, 0, $i) . substr($s, $i + 1);
                $kind = 'delete';
        }
        $max = null;
        if (mt_rand(0, 1) === 0) {
            $max = $kind === 'intact' ? strlen($bases[1]) + mt_rand(-2, 2) : mt_rand(0, 70000);
            $max = max(0, $max);
        }
        $ref = Cli::decompress($s);
        if ($ref !== null && $max !== null && strlen($ref) > $max) {
            $ref = null; // (the limit is a stricter rule than libbrotli's: compare with decompress() only)
        }
        $one = null;
        try {
            $one = Brotli::decompress($s, $max);
        } catch (\UnexpectedValueException) {
        }
        $got = $streamed($s, $max);
        if ($max === null && $one !== $ref) {
            $bad++;
            echo "MISMATCH case $c (seed $seed, $kind): decompress() differs from libbrotli; saved ", save("$seed-$c.br", $s), "\n";
        } elseif ($got !== $one) {
            $bad++;
            $what = $one === null ? 'decompress() rejects, Decoder accepts' : ($got === null ? 'decompress() accepts, Decoder rejects' : 'different output');
            echo "MISMATCH case $c (seed $seed, $kind, maxSize ", var_export($max, true), "): $what; saved ", save("$seed-$c.br", $s), "\n";
        } else {
            $key = $kind . ($one === null ? ': all reject' : ': all accept');
            $stats[$key] = ($stats[$key] ?? 0) + 1;
        }
    }
} elseif ($mode === 'stream-encode') {
    for ($c = 1; $c <= $cases; $c++) {
        $in = randomInput();
        $n = strlen($in);
        $flush = mt_rand(0, 1) === 0;
        $e = new Encoder();
        $br = '';
        for ($i = 0; $i < $n;) {
            $len = mt_rand(0, 4) === 0 ? mt_rand(0, 20) : mt_rand(1, 200000);
            $br .= $e->encode(substr($in, $i, $len));
            $i += $len;
            if ($flush && mt_rand(0, 2) === 0) {
                $br .= $e->flush();
            }
        }
        $br .= $e->finish();
        $ref = Cli::decompress($br);
        if ($ref !== $in) {
            $bad++;
            echo "MISMATCH case $c (seed $seed): libbrotli ", $ref === null ? 'rejects' : 'decodes to other bytes', ' our stream; saved ', save("$seed-$c.br", $br), "\n";
            continue;
        }
        $d = new Decoder();
        $out = '';
        foreach (str_split($br, mt_rand(1, 70000)) as $piece) {
            $out .= $d->decode($piece);
        }
        $out .= $d->finish();
        if ($out !== $in || Brotli::decompress($br) !== $in) {
            $bad++;
            echo "MISMATCH case $c (seed $seed): our decoders do not read our stream; saved ", save("$seed-$c.br", $br), "\n";
        }
        if (!$flush && $br !== Brotli::compress($in)) {
            $bad++;
            echo "MISMATCH case $c (seed $seed): the stream differs from compress(); saved ", save("$seed-$c.br", $br), "\n";
        }
        $stats[$flush ? 'with flush' : 'without flush'] = ($stats[$flush ? 'with flush' : 'without flush'] ?? 0) + 1;
        $stats['bytes in'] = ($stats['bytes in'] ?? 0) + $n;
        $stats['bytes out'] = ($stats['bytes out'] ?? 0) + strlen($br);
    }
} else {
    fwrite(STDERR, "usage: php tests/tools/fuzz.php compress|decode|stream-decode|stream-encode [cases] [seed]\n");
    exit(2);
}

ksort($stats);
foreach ($stats as $k => $v) {
    echo "$k: $v\n";
}
printf("%s: %d cases, %d mismatches, %.1f s\n", $mode, $cases, $bad, microtime(true) - $t0);
exit($bad > 0 ? 1 : 0);
