# charm/brotli

A Brotli ([RFC 7932](https://www.rfc-editor.org/rfc/rfc7932)) decoder and a simple compressor in plain PHP (8.2+, 64-bit, no
dependencies, no extension). It exists for places where `ext-brotli` is not installed, for example reading Parquet files.

The decoder reads every stream the reference compressor (libbrotli 1.1.0, tested through Python's `ctypes`) writes at qualities 0 to 11,
window sizes 10 to 24 bits and the other settings listed under Tests, and it takes an optional output limit so that untrusted input cannot
expand without bound. The compressor is a small one (greedy LZ77, one Huffman code per category): its output is valid for every decoder and
its size is between libbrotli's quality 1 and quality 5 on the inputs measured below (see Compression).

```
composer require charm/brotli
```

## Usage

<!-- example: usage -->
```php
use Charm\Brotli\{Brotli, DecodeException};

$br = Brotli::compress($data);
$data = Brotli::decompress($br);

// Untrusted input whose size you know (a Parquet page, for example): refuse to produce more than that
try {
    $page = Brotli::decompress($compressedPage, maxSize: $uncompressedSize);
} catch (DecodeException $e) {
    // corrupt or truncated data, bytes after the end of the stream, or more output than $uncompressedSize
}
```

## API

```php
namespace Charm\Brotli;

final class Brotli
{
    public static function compress(string $data): string;
    public static function decompress(string $data, ?int $maxSize = null): string;
}

final class DecodeException extends \RuntimeException {}
```

* `compress()` returns one stream (WBITS 22, meta-blocks of at most 16 MiB, see Compression). The empty string gives a 1-byte stream.
* `decompress()` accepts exactly one stream. Bytes after its end throw. The empty string is not valid input (a stream is at least one byte).
  Padding bits after the last meta-block must be zero, as the RFC requires.
* `$maxSize`: if not null, decoding throws `DecodeException` when the output would exceed that many bytes. Brotli declares the
  length of each meta-block (MLEN) before its data, and the check is made on that declared length before the meta-block is decoded:
  `total + MLEN > $maxSize` throws. There is no overshoot, and a stream that declares a large meta-block and then ends is refused as
  over the limit, not decoded. The limit applies to the total over all meta-blocks. The limit is on the declared size, so a stream
  whose last meta-block declares more than it needs (an encoder may do that) is refused even if the real output would fit. A negative
  `$maxSize` throws `\InvalidArgumentException` (a programming error, not bad input).
* `DecodeException` is the only exception thrown for any failure caused by the input. PHP warnings and errors raised while decoding corrupt
  bytes are converted to it as well (the previous exception is attached when there is one), and the caller's error handler is not called
  for them. Out-of-memory from a huge but legal stream without a `$maxSize` is not something PHP can turn into an exception.

## What is supported

Decoder: every meta-block kind (compressed, uncompressed, metadata with its skipped bytes, empty last), simple and complex prefix codes,
block types and block counts for literals, commands and distances, context maps (run-length coded, with the inverse move-to-front), the
four literal context modes, NPOSTFIX and NDIRECT, the distance ring buffer, the static dictionary with all 121 transforms, and window
sizes from 1 KiB to 16 MiB (WBITS 10 to 24). The window size is used the way the RFC defines it: a distance above
`min(window, bytes output so far)` is a dictionary reference.

Not supported:

* **Shared (custom) dictionaries.** Not part of RFC 7932's stream format.
* **The large-window extension** (WBITS escape with `m == 1`, window above 16 MiB). It is not in RFC 7932; such a stream throws
  `DecodeException` naming it.
* Streaming: the input and the output are strings held in memory.
* The compressor does not use the static dictionary, context modelling, block splitting, lazy matching or optimal parsing (see
  Compression).

One deliberate leniency: a metadata meta-block with ISLAST set is accepted (libbrotli accepts it; the RFC text does not forbid it). The
stream ends after it.

## Performance

Measured with `bench/bench.php` (through `bench/run.php`) on Linux 6.17, AMD Ryzen 9 9950X3D (32 threads), libbrotli 1.1.0 for the
reference streams. The machine was not idle (other jobs were running, including fuzzers), so treat differences below 15% as noise. Best
of 5 runs after a warm-up run; MB/s is 2^20 bytes of uncompressed data per second; every decoded result is compared with the original first.
JIT "tracing" is `-d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M`; "off" is `-d opcache.jit_buffer_size=0`.

Inputs: "prose" is 1.2 MB of words taken from the static dictionary with capitals, punctuation and suffixes (fixed seed, built by
`tests/Inputs.php`: it is rich in dictionary references); "PHP binary" is the first 4 MiB of the `php` binary of that PHP version (so the
two PHP versions decode different bytes). Ratio in parentheses.

Decoding, MB/s:

| Input | stream | 8.3 tracing | 8.3 off | 8.5 tracing | 8.5 off |
|---|---|---:|---:|---:|---:|
| prose 1.2 MB | libbrotli q1 (2.70) | 96 | 32 | 115 | 34 |
| | libbrotli q5 (3.22) | 116 | 39 | 138 | 41 |
| | libbrotli q9 (3.19) | 117 | 40 | 154 | 44 |
| | libbrotli q11 (3.51) | 124 | 41 | 157 | 46 |
| | `Brotli::compress()` (3.10) | 133 | 41 | 169 | 44 |
| PHP binary 4 MiB | libbrotli q1 (2.19 / 2.36) | 69 | 26 | 80 | 29 |
| | libbrotli q5 (2.63 / 2.83) | 69 | 28 | 86 | 31 |
| | libbrotli q9 (2.68 / 2.87) | 69 | 28 | 88 | 32 |
| | libbrotli q11 (2.97 / 3.18) | 64 | 29 | 80 | 31 |
| | `Brotli::compress()` (2.43 / 2.58) | 86 | 34 | 106 | 39 |

(Ratios of the binary rows: PHP 8.3's binary / PHP 8.5's binary.) The decoder is about 30-45 MB/s without the JIT and 65-170 MB/s with
the tracing JIT. It is slowest on binary data, where most of the output comes from literals (one prefix-code lookup per byte in PHP).
Native `ext-brotli` is not installed on the test machine and was not measured; native decoders run at hundreds of MB/s.

Compression with `Brotli::compress()`: 9-10 MB/s on the prose and 7-8 MB/s on the binary with the tracing JIT, 4-5 MB/s without.

Reproduce:

```
composer install
php bench/run.php                      # --runs=3 for a quick run
```

Without python3 and libbrotli only the rows for our own compressor are measured.

## Compression

`compress()` cuts the input into meta-blocks of at most 16 MiB. Each meta-block has one block type per category, one prefix code for the
literals, one for the insert-and-copy commands and one for the distances (NTREES 1, context mode 0), NPOSTFIX 0 and NDIRECT 0. The
commands come from a greedy match finder: a hash of 4 bytes, chains of up to 24 candidates, the longest match wins (matches of 4 or 5 bytes
are dropped when they are more than 64 KiB away), and distances up to 1 MiB. A distance equal to one of the last four is written with
distance codes 0 to 3 (code 0 with an implicit-distance command when the insert and copy lengths allow). The prefix codes are Huffman codes
built from the block's counts and limited to 15 bits (by flattening the counts until the tree fits); a code with 1 to 4 symbols is written
as a simple prefix code, a larger one as a complex prefix code with run-length coded lengths. A meta-block that would not shrink is
stored uncompressed (random data costs 4 bytes more than its size). WBITS is 22.

Sizes in bytes against libbrotli, from `bench/bench.php` (the inputs of the Performance section):

| Input | `compress()` | libbrotli q1 | libbrotli q5 | libbrotli q11 |
|---|---:|---:|---:|---:|
| prose 1.2 MB | 387,473 | 444,131 | 372,618 | 342,058 |
| PHP binary 4 MiB (8.5) | 1,623,806 | 1,776,426 | 1,483,811 | 1,319,792 |

So the output is 13 percent smaller than quality 1 on the prose and 9 percent smaller on the binary, 4 percent larger than quality 5 on the
prose and 9 percent larger on the binary, and 13 to 23 percent larger than quality 11. Every output is accepted by libbrotli (see
Tests).

## Limitations

* Pure PHP: 30-170 MB/s decoding (table above), far slower than a native decoder.
* No shared dictionaries, no large-window streams, no streaming; the whole input and output live in memory. Use `$maxSize` for untrusted input.
* Out-of-memory on a legal stream that expands a lot is not an exception PHP can turn into a `DecodeException`: use `$maxSize`.
* The compressor's ratio is below the reference's at every quality above 1 (see Compression), and it never uses the static dictionary.
* Only compatible with what was tested: streams from libbrotli 1.1.0 at the settings listed under Tests. Other encoders' streams should
  decode if they follow the RFC, but none were tested.
* PHP 8.4 and 8.5's tracing JIT miscompiles refill loops of the form `while ($n < 32) { ... }` (see the charm/zstd README). The decoder refills
  with a single `if` and is correct with every JIT setting on PHP 8.3 and 8.5 (`tests/TracingJitTest.php` decodes in a child process with the
  tracing JIT on, and the fuzzers were run with it).

## Tests

```
composer install
vendor/bin/phpunit
```

* `FixtureTest`: 101 streams written by libbrotli, committed in `tests/fixtures/` (about 2 MB), decoded and compared with plaintext that is
  regenerated deterministically by `tests/Inputs.php` (and checked against a SHA-256 in `manifest.json`). Qualities 0 to 11; `lgwin` 10 to 24;
  modes generic, text and font; `lgblock` 16 and 24; NPOSTFIX 0 to 3 with NDIRECT 0 to 30; literal context modelling disabled; `flush_every`
  from 1 byte up (many meta-blocks, empty and metadata meta-blocks); English-like prose that hits the static dictionary with many transforms,
  HTML, UTF-8 text, numbers, structured binary, random data (uncompressed meta-blocks), runs, the empty input, 1 byte, and a 3 MB input.
  These run without Python. `php tests/fixtures/generate.php` regenerates them (needs python3 with libbrotli).
* `TransformTest`: all 121 transforms on 15 words (edge cases: 1-byte words, truncated UTF-8 sequences, words shorter than the omitted
  length) against libbrotli's `BrotliTransformDictionaryWord` (`tests/fixtures/transforms.json`). `TablesTest`: the dictionary's SHA-256, its
  layout against the size table, and the generated tables against `tests/tools/tables.json`.
* `DecompressTest`: hand-built streams: every WBITS form, the large-window escape, metadata blocks (0, 1 and 2 skip bytes, and the error cases),
  an empty last meta-block, uncompressed meta-blocks, simple prefix codes with 1 to 4 symbols (both NSYM 4 tree selects), a run-length coded
  context map with and without inverse move-to-front, and bad input (symbol out of range, duplicate symbol, bytes after the end, non-zero padding).
* `CliTest` (skipped with a message when python3 or libbrotli is missing): our compressor's output through libbrotli's decoder; libbrotli's output
  at 28 settings through our decoder, over the same inputs; 400 bit-flipped fixture streams that must get the same verdict from both decoders.
* `CorruptionTest`: truncations and bit flips with fixed seeds over 8 fixtures and our own output, every truncation of five small streams, random
  bytes. The only outcomes allowed are `DecodeException` or a returned string; a PHP warning fails the test.
* `MaxSizeTest`: exact size passes and one byte less throws; a meta-block that declares more than the limit is refused before it is decoded (also
  when the stream is cut off); the limit over several meta-blocks; negative limit.
* `CompressTest`: round trips of 19 inputs (including 16 MiB + 3 bytes, which has two meta-blocks, and a stored second meta-block).
* `ReadmeExamplesTest`: the README's PHP example is run, and its signature listing is compared with the class by reflection.
* `TracingJitTest`: the tracing JIT, in a child process.
* `php tests/tools/fuzz.php compress|decode [cases] [seed]` (needs libbrotli): `compress` feeds random inputs (size 0 to 300,000; random bytes,
  small alphabets, runs, repeated chunks, prose, HTML, binary, numbers, skewed bytes, far repeats) to `compress()` and checks the stream with
  libbrotli and with our decoder. `decode` damages libbrotli streams (random quality, window, mode, block size, NPOSTFIX/NDIRECT, context
  modelling, flushes) with bit flips, truncation, inserted, deleted and replaced bytes and requires our decoder to return the same bytes as libbrotli,
  or to throw exactly when libbrotli rejects. Final runs: `decode` 400,000 cases (PHP 8.5, seed 12), 200,000 (PHP 8.3 with the tracing JIT, seed 14) and 20,000 (PHP 8.4 with the tracing JIT, seed 21), 0
  mismatches (in the 200,000-case run 23 percent of the damaged streams still decoded, to identical bytes in both decoders, and 77 percent were rejected by both); `compress` 20,000 cases (500 MB in; PHP 8.5 with the tracing JIT, seed 13) and 1,000 (PHP 8.4), 0 failures. An earlier
  `decode` run found two real differences that are fixed and now covered by tests: prefix and suffix bytes of the transforms were generated as UTF-8 instead
  of single bytes, and a metadata meta-block with ISLAST set was refused although libbrotli accepts it.

CI (`.github/workflows/tests.yml`) runs PHP 8.2 to 8.5 and installs libbrotli so that the cross-checks run. (PHPUnit 11 needs `ext-mbstring`; the
default `php8.3` on the development machine has none, so the suite was run with `php8.5`.)

## License

MIT
