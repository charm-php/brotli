<?php

// Regenerates the committed fixtures (*.br and manifest.json) with the system libbrotli (through tests/tools/serve.py).
// Usage: php tests/fixtures/generate.php        Needs python3 with libbrotli installed; the PHP suite itself does not.

declare(strict_types=1);

use Charm\Brotli\Tests\{Cli, Inputs};

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$cases = [];
$add = static function (string $name, string $input, array $params) use (&$cases): void {
    $cases[$name] = ['input' => $input, 'params' => $params];
};

foreach (range(0, 11) as $q) {
    $add("q$q-prose", 'prose', ['quality' => $q]);
}
foreach ([1, 5, 9, 11] as $q) {
    $add("q$q-html", 'html', ['quality' => $q]);
    $add("q$q-mixed", 'mixed', ['quality' => $q]);
    $add("q$q-utf8", 'utf8', ['quality' => $q]);
    $add("q$q-numbers", 'numbers', ['quality' => $q]);
    $add("q$q-binary", 'binary', ['quality' => $q]);
    $add("q$q-random", 'random', ['quality' => $q]);
}
foreach ([0, 5, 11] as $q) {
    $add("q$q-empty", 'empty', ['quality' => $q]);
    $add("q$q-one", 'one', ['quality' => $q]);
    $add("q$q-runs", 'runs', ['quality' => $q]);
}
foreach (range(10, 24) as $w) {
    $add("lgwin$w", 'mixed-small', ['quality' => 9, 'lgwin' => $w]);
}
foreach ([10, 14, 18, 24] as $w) {
    $add("lgwin$w-q11", 'prose', ['quality' => 11, 'lgwin' => $w]);
}
foreach ([0, 1, 2] as $m) {
    $add("mode$m", 'mixed-small', ['quality' => 9, 'mode' => $m]);
}
$add('mode1-q11', 'html', ['quality' => 11, 'mode' => 1]);
$add('mode2-q11', 'binary', ['quality' => 11, 'mode' => 2]);
foreach ([16, 24] as $b) {
    $add("lgblock$b-q9", 'mixed', ['quality' => 9, 'lgblock' => $b]);
    $add("lgblock$b-q11", 'mixed', ['quality' => 11, 'lgblock' => $b]);
}
foreach ([[0, 0], [1, 0], [2, 0], [3, 0], [0, 4], [1, 2], [2, 8], [3, 24], [0, 15], [1, 30]] as [$p, $d]) {
    $add("post$p-direct$d", 'mixed-small', ['quality' => 11, 'npostfix' => $p, 'ndirect' => $d]);
}
$add('post2-direct4-binary', 'binary', ['quality' => 10, 'npostfix' => 2, 'ndirect' => 4]);
$add('post3-direct16-numbers', 'numbers', ['quality' => 11, 'npostfix' => 3, 'ndirect' => 16]);
foreach ([5, 9, 11] as $q) {
    $add("nocm-q$q", 'mixed-small', ['quality' => $q, 'disable_literal_context_modeling' => true]);
}
foreach ([[1000, 5], [4096, 11], [333, 9], [7000, 11]] as [$f, $q]) {
    $add("flush$f-q$q", 'mixed-small', ['quality' => $q, 'flush_every' => $f]);
}
$add('flush1-prose-small', 'prose-small', ['quality' => 1, 'flush_every' => 1]);
$add('flush1-tiny', 'tiny', ['quality' => 5, 'flush_every' => 1]);
$add('flush-random', 'random', ['quality' => 5, 'flush_every' => 3000]);
$add('flush-empty', 'empty', ['quality' => 5, 'flush_every' => 1]);
$add('big-q1', 'big', ['quality' => 1]);
$add('big-q5', 'big', ['quality' => 5, 'lgwin' => 24]);
$add('big-q11', 'big', ['quality' => 11, 'lgwin' => 24, 'lgblock' => 24]);
$add('prose-small-q11', 'prose-small', ['quality' => 11]);
$add('tiny-q11', 'tiny', ['quality' => 11]);

$manifest = [];
$total = 0;
foreach ($cases as $name => $c) {
    $plain = Inputs::get($c['input']);
    $br = Cli::compress($plain, $c['params']);
    if (Cli::decompress($br) !== $plain) {
        throw new RuntimeException("libbrotli does not round-trip $name");
    }
    file_put_contents(__DIR__ . "/$name.br", $br);
    $manifest[$name] = ['input' => $c['input'], 'bytes' => strlen($plain), 'sha256' => hash('sha256', $plain), 'params' => $c['params'], 'size' => strlen($br)];
    $total += strlen($br);
}
file_put_contents(__DIR__ . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo count($cases), " fixtures, $total bytes\n";
