<?php

// Decode speed. Usage: php bench/bench.php [--runs=N]   (through bench/run.php for the JIT settings)
// Reference streams need python3 with libbrotli (tests/tools/serve.py); without it only our own compressor's streams are measured.

declare(strict_types=1);

use Charm\Brotli\{Brotli, Decoder, Encoder};
use Charm\Brotli\Tests\{Cli, Inputs};

require dirname(__DIR__) . '/vendor/autoload.php';

$runs = 5;
foreach ($argv as $a) {
    if (str_starts_with($a, '--runs=')) {
        $runs = (int) substr($a, 7);
    }
}

$inputs = [
    'prose 1.2 MB' => Inputs::get('prose-1m'),
    'PHP binary 4 MiB' => substr((string) file_get_contents(PHP_BINARY), 0, 4 << 20),
];

$cacheDir = __DIR__ . '/data';
@mkdir($cacheDir);
$streams = [];
foreach ($inputs as $name => $in) {
    $key = md5($in);
    foreach ([1, 5, 9, 11] as $q) {
        $f = "$cacheDir/$key-q$q.br";
        if (!is_file($f) && Cli::available()) {
            file_put_contents($f, Cli::compress($in, ['quality' => $q]));
        }
        if (is_file($f)) {
            $streams[$name]["libbrotli q$q"] = (string) file_get_contents($f);
        }
    }
    $streams[$name]['Brotli::compress()'] = Brotli::compress($in);
}

$jit = (bool) (function_exists('opcache_get_status') && (opcache_get_status(false)['jit']['on'] ?? false));
printf("PHP %s, JIT %s\n", PHP_VERSION, $jit ? 'on (' . ini_get('opcache.jit') . ')' : 'off');
printf("%-18s %-20s %10s %7s %9s\n", 'input', 'stream', 'bytes', 'ratio', 'MB/s');
foreach ($streams as $name => $list) {
    $in = $inputs[$name];
    foreach ($list as $label => $br) {
        if (Brotli::decompress($br) !== $in) {
            throw new RuntimeException("wrong output for $name / $label");
        }
        Brotli::decompress($br);
        $best = INF;
        for ($i = 0; $i < $runs; $i++) {
            $t = hrtime(true);
            Brotli::decompress($br);
            $best = min($best, (hrtime(true) - $t) / 1e9);
        }
        printf("%-18s %-20s %10d %7.2f %9.1f\n", $name, $label, strlen($br), strlen($in) / strlen($br), strlen($in) / 1048576 / $best);
    }
}

// compression speed of Brotli::compress()
foreach ($inputs as $name => $in) {
    $best = INF;
    for ($i = 0; $i < max(1, $runs - 2); $i++) {
        $t = hrtime(true);
        Brotli::compress($in);
        $best = min($best, (hrtime(true) - $t) / 1e9);
    }
    printf("%-18s %-20s %10s %7s %9.1f\n", $name, 'compress() speed', '', '', strlen($in) / 1048576 / $best);
}

// streaming Decoder fed 64 KiB chunks, against decompress() on the same stream (best of runs; the machine's noise applies to both)
printf("\n%-18s %-20s %9s %9s %7s\n", 'input', 'stream', 'one-shot', 'Decoder', 'ratio');
foreach ($streams as $name => $list) {
    $in = $inputs[$name];
    foreach ($list as $label => $br) {
        $one = $str = INF;
        for ($i = 0; $i < $runs; $i++) {
            $t = hrtime(true);
            Brotli::decompress($br);
            $one = min($one, (hrtime(true) - $t) / 1e9);
            $t = hrtime(true);
            $d = new Decoder();
            $out = '';
            foreach (str_split($br, 65536) as $c) {
                $out .= $d->decode($c);
            }
            $out .= $d->finish();
            $str = min($str, (hrtime(true) - $t) / 1e9);
        }
        if ($out !== $in) {
            throw new RuntimeException("wrong streaming output for $name / $label");
        }
        $mb = strlen($in) / 1048576;
        printf("%-18s %-20s %9.1f %9.1f %6.2fx\n", $name, $label, $mb / $one, $mb / $str, $one / $str);
    }
}

// streaming Encoder (64 KiB chunks) against compress(): speed and size
foreach ($inputs as $name => $in) {
    $one = $str = INF;
    for ($i = 0; $i < max(1, $runs - 2); $i++) {
        $t = hrtime(true);
        $a = Brotli::compress($in);
        $one = min($one, (hrtime(true) - $t) / 1e9);
        $t = hrtime(true);
        $e = new Encoder();
        $b = '';
        foreach (str_split($in, 65536) as $c) {
            $b .= $e->encode($c);
        }
        $b .= $e->finish();
        $str = min($str, (hrtime(true) - $t) / 1e9);
    }
    printf("%-18s %-20s %9.1f %9.1f MB/s, %d vs %d bytes%s\n", $name, 'compress() / Encoder', strlen($in) / 1048576 / $one, strlen($in) / 1048576 / $str, strlen($a), strlen($b), $a === $b ? ' (identical)' : '');
}
