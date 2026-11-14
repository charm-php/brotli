<?php

// Runs bench/bench.php on every PHP binary found (php8.3, php8.5), with the tracing JIT and without.
// Usage: php bench/run.php [--runs=N]

declare(strict_types=1);

$args = implode(' ', array_map('escapeshellarg', array_slice($argv, 1)));
foreach (['php8.3', 'php8.5'] as $php) {
    if (trim((string) shell_exec("command -v $php")) === '') {
        continue;
    }
    foreach (['-d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M', '-d opcache.enable_cli=1 -d opcache.jit_buffer_size=0'] as $ini) {
        passthru("$php $ini " . escapeshellarg(__DIR__ . '/bench.php') . " $args");
        echo "\n";
    }
}
