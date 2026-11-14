<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

use PHPUnit\Framework\TestCase;

/**
 * PHP 8.4 and 8.5's tracing JIT miscompiles bitstream refill loops written as `while ($n < 32) { ... }` (see the zstd package). The
 * decoder refills with a single `if`. This test decodes and compresses in a child PHP process with the tracing JIT on, so it covers the
 * JIT whatever the settings of the process running PHPUnit. Skipped when that PHP cannot enable the JIT.
 */
final class TracingJitTest extends TestCase
{
    public function testDecodingUnderTheTracingJit(): void
    {
        $script = <<<'PHP'
            <?php
            require $argv[1];
            if (!(\function_exists('opcache_get_status') && (\opcache_get_status(false)['jit']['on'] ?? false))) {
                echo "no-jit\n";
                exit(0);
            }
            // generated text (fixed seed), compressed by this library, and the libbrotli fixtures: enough commands for the JIT to
            // compile the decoder's loops
            \mt_srand(7);
            $words = [];
            for ($i = 0; $i < 3000; $i++) {
                $w = '';
                for ($j = \mt_rand(2, 9); $j--;) {
                    $w .= \chr(\mt_rand(97, 122));
                }
                $words[] = $w;
            }
            $text = '';
            while (\strlen($text) < 300000) {
                $text .= $words[\mt_rand(0, 2999)] . ' ';
            }
            $br = \Charm\Brotli\Brotli::compress($text);
            for ($i = 0; $i < 3; $i++) {
                if (\Charm\Brotli\Brotli::decompress($br) !== $text) {
                    echo "wrong output (own stream)\n";
                    exit(1);
                }
            }
            $m = \json_decode(\file_get_contents($argv[2] . '/manifest.json'), true);
            foreach (['q1-mixed', 'q5-html', 'q9-prose', 'q11-prose', 'post2-direct4-binary', 'flush333-q9', 'big-q11'] as $name) {
                $want = \Charm\Brotli\Tests\Inputs::get($m[$name]['input']);
                for ($i = 0; $i < 3; $i++) {
                    if (\Charm\Brotli\Brotli::decompress(\file_get_contents($argv[2] . "/$name.br")) !== $want) {
                        echo "wrong output ($name)\n";
                        exit(1);
                    }
                }
            }
            // the streaming decoder and encoder (suspension inside a meta-block, flushes)
            $enc = new \Charm\Brotli\Encoder();
            $own = '';
            \mt_srand(3);
            foreach (\str_split($text, 40000) as $piece) {
                $own .= $enc->encode($piece);
                if (\mt_rand(0, 1) === 0) {
                    $own .= $enc->flush();
                }
            }
            $own .= $enc->finish();
            foreach ([['own stream', $own, $text], ['own one-shot stream', $br, $text]] as [$label, $stream, $want]) {
                foreach ([1000, 65536, 17] as $size) {
                    $d = new \Charm\Brotli\Decoder();
                    $got = '';
                    foreach (\str_split($stream, $size) as $c) {
                        $got .= $d->decode($c);
                    }
                    if ($got . $d->finish() !== $want) {
                        echo "wrong output (streaming, $label, chunks of $size)\n";
                        exit(1);
                    }
                }
            }
            foreach (['q5-html', 'q9-prose', 'flush333-q9', 'big-q11'] as $name) {
                $want = \Charm\Brotli\Tests\Inputs::get($m[$name]['input']);
                $d = new \Charm\Brotli\Decoder();
                $got = '';
                foreach (\str_split(\file_get_contents($argv[2] . "/$name.br"), 4999) as $c) {
                    $got .= $d->decode($c);
                }
                if ($got . $d->finish() !== $want) {
                    echo "wrong output (streaming, $name)\n";
                    exit(1);
                }
            }
            echo "ok\n";
            PHP;
        $file = tempnam(sys_get_temp_dir(), 'brjit');
        file_put_contents($file, $script);
        try {
            $cmd = escapeshellarg(PHP_BINARY) . ' -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M'
                . ' -d opcache.file_update_protection=0 ' . escapeshellarg($file) . ' '
                . escapeshellarg(dirname(__DIR__) . '/vendor/autoload.php') . ' ' . escapeshellarg(__DIR__ . '/fixtures') . ' 2>&1';
            $out = trim((string) shell_exec($cmd));
        } finally {
            @unlink($file);
        }
        if ($out === 'no-jit') {
            $this->markTestSkipped('This PHP cannot enable the tracing JIT (opcache not available in the CLI).');
        }
        $this->assertSame('ok', $out, 'decoding in a child process with opcache.jit=tracing');
    }
}
