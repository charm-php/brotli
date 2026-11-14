<?php

declare(strict_types=1);

namespace Charm\Brotli\Tests;

/**
 * The reference implementation: the system libbrotli, through tests/tools/serve.py (needs python3 with libbrotli installed).
 * One Python process is kept for all requests of a PHP process.
 */
final class Cli
{
    private static ?bool $available = null;
    /** @var resource|null */
    private static $proc = null;
    /** @var array<int, resource> */
    private static array $pipes = [];

    public static function available(): bool
    {
        if (self::$available === null) {
            $out = [];
            $code = 1;
            @exec('python3 -I -c ' . escapeshellarg('import ctypes.util,sys; sys.exit(0 if ctypes.util.find_library("brotlienc") and ctypes.util.find_library("brotlidec") else 1)') . ' 2>/dev/null', $out, $code);
            self::$available = $code === 0;
        }
        return self::$available;
    }

    private static function start(): void
    {
        if (self::$proc !== null) {
            return;
        }
        $cmd = ['python3', '-I', dirname(__DIR__) . '/tests/tools/serve.py'];
        $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], self::$pipes);
        if (!is_resource($p)) {
            throw new \RuntimeException('cannot start tests/tools/serve.py');
        }
        self::$proc = $p;
        register_shutdown_function([self::class, 'stop']);
    }

    public static function stop(): void
    {
        if (self::$proc !== null) {
            fclose(self::$pipes[0]);
            fclose(self::$pipes[1]);
            proc_close(self::$proc);
            self::$proc = null;
        }
    }

    private static function readExactly(int $n): string
    {
        $s = '';
        while (strlen($s) < $n) {
            $chunk = fread(self::$pipes[1], $n - strlen($s));
            if ($chunk === false || $chunk === '') {
                throw new \RuntimeException('tests/tools/serve.py stopped');
            }
            $s .= $chunk;
        }
        return $s;
    }

    /** @return string|null the decoded bytes, null when libbrotli rejects the stream (or it is truncated, or has trailing bytes) */
    public static function decompress(string $br): ?string
    {
        self::start();
        fwrite(self::$pipes[0], 'd' . pack('V', strlen($br)) . $br);
        fflush(self::$pipes[0]);
        $h = self::readExactly(5);
        $n = unpack('V', $h, 1)[1];
        $data = $n > 0 ? self::readExactly($n) : '';
        return $h[0] === "\1" ? $data : null;
    }

    /**
     * @param array<string, mixed> $params keyword arguments of tests/tools/libbrotli.py compress() (quality, lgwin, mode, lgblock, npostfix, ndirect,
     *                                     disable_literal_context_modeling, flush_every)
     */
    public static function compress(string $data, array $params = []): string
    {
        self::start();
        $payload = json_encode($params === [] ? new \stdClass() : $params, JSON_THROW_ON_ERROR) . "\n" . $data;
        fwrite(self::$pipes[0], 'c' . pack('V', strlen($payload)) . $payload);
        fflush(self::$pipes[0]);
        $h = self::readExactly(5);
        $n = unpack('V', $h, 1)[1];
        return self::readExactly($n);
    }
}
