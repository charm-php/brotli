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
use Charm\Brotli\Brotli;

$br = Brotli::compress($data);
$data = Brotli::decompress($br);

// Untrusted input whose size you know (a Parquet page, for example): refuse to produce more than that
try {
    $page = Brotli::decompress($compressedPage, maxSize: $uncompressedSize);
} catch (\UnexpectedValueException $e) {
    // corrupt or truncated data, bytes after the end of the stream, or more output than $uncompressedSize
}
```

Streaming: the same codec for input that arrives in pieces (a file, a socket) or output that is written as it is produced.

<!-- example: stream-decode -->
```php
use Charm\Brotli\Decoder;

$decoder = new Decoder(maxSize: 64 << 20);                   // optional: at most 64 MiB of output over the whole stream
$in = fopen('data.br', 'rb');
$out = fopen('data.txt', 'wb');
while (!feof($in)) {
    fwrite($out, $decoder->decode(fread($in, 65536)));      // what the chunk completed (possibly '')
}
fwrite($out, $decoder->finish());                           // ends the input; throws if the stream is incomplete
```

<!-- example: stream-encode -->
```php
use Charm\Brotli\Encoder;

$encoder = new Encoder();
$in = fopen('data.txt', 'rb');
$out = fopen('data.br', 'wb');
while (!feof($in)) {
    fwrite($out, $encoder->encode(fread($in, 65536)));      // the bytes that became final
}
fwrite($out, $encoder->finish());                           // the rest; the encoder can then be used for another stream
```

## API

```php
namespace Charm\Brotli;

final class Brotli
{
    public static function compress(string $data): string;
    public static function decompress(string $data, ?int $maxSize = null): string;
}

final class Decoder                                     // incremental decompressor
{
    public function __construct(?int $maxSize = null);
    public function decode(string $chunk): string;      // the output this chunk completed (possibly '')
    public function finish(): string;                   // end of input: the rest; throws if the stream is incomplete; resets
}

final class Encoder                                     // incremental compressor
{
    public function __construct();
    public function encode(string $chunk): string;      // the compressed bytes that became final (possibly '')
    public function flush(): string;                    // everything so far becomes decodable, the stream stays open
    public function finish(): string;                   // ends the stream; resets
}
```

* `compress()` returns one stream (WBITS 22, meta-blocks of 1 MiB, see Compression); it is exactly what an `Encoder` given the whole input and then `finish()` returns. The empty string gives a 1-byte stream.
* `decompress()` accepts exactly one stream. Bytes after its end throw. The empty string is not valid input (a stream is at least one byte).
  Padding bits after the last meta-block must be zero, as the RFC requires.
* `$maxSize`: if not null, decoding throws `\UnexpectedValueException` when the output would exceed that many bytes. Brotli declares the
  length of each meta-block (MLEN) before its data, and the check is made on that declared length before the meta-block is decoded:
  `total + MLEN > $maxSize` throws. There is no overshoot, and a stream that declares a large meta-block and then ends is refused as
  over the limit, not decoded. The limit applies to the total over all meta-blocks. The limit is on the declared size, so a stream
  whose last meta-block declares more than it needs (an encoder may do that) is refused even if the real output would fit. A negative
  `$maxSize` throws `\ValueError` (a programming error, not bad input).

### Decoder

* **Chunking never changes the result.** Cut the stream anywhere (1-byte chunks and empty chunks included): the `decode()` results plus
  `finish()` concatenate to what `decompress()` returns, and a stream that `decompress()` rejects is rejected (by `decode()` or `finish()`).
  An error that only the following bytes reveal may be reported by a later `decode()` or by `finish()`.
* **Same strictness as `decompress()`.** Bytes after the end of the stream throw in `decode()` as soon as they are seen; padding bits must be
  zero; the large-window extension is refused. `finish()` throws if the stream is not complete, and (like `decompress('')`) if there was no input.
  It also resets the decoder, so it can decode another stream. After an exception discard the decoder.
* **`$maxSize`** counts the output over the whole stream, and is checked when a meta-block header is read, before that meta-block is decoded
  (no overshoot, no allocation for a bomb). A negative value throws `\ValueError`.
* **Memory** is bounded by the window of the stream (from WBITS: at most 16 MiB, kept up to twice over), the output of the chunk, and the
  input not yet used, not by the length of the stream. The decoder is not a generator: what a `decode()` call returns is held in memory.
* **Granularity.** A meta-block (up to 16 MiB of output) is not decoded all at once at the end: `decode()` decodes as far as the buffered
  input allows and returns that output, keeping the state at a command boundary. Up to about 4 KiB of the newest input is held back
  (a command that is cut in the middle cannot be finished), so a stream shorter than that is decoded by the chunk that completes it or by
  `finish()`. When the input is cut inside a meta-header (the prefix codes, which can be a few KiB, or the length field) or inside an uncompressed or metadata
  meta-block, the whole unit is tried again later, and only when the buffered input has at least doubled since the last attempt (or at `finish()`),
  so the total work stays linear.

### Encoder

* The input is cut into meta-blocks of 1 MiB (the last one may be shorter) and each is compressed as `compress()` does it. So the output of
  `encode()` and `finish()` together does not depend on how the input was chunked (as long as `flush()` is not called), and `encode()` returns
  bytes only when a meta-block has been written (the last bits of it wait for the next ones).
* `flush()` ends the current meta-block early and byte-aligns with an empty metadata meta-block, as libbrotli's `BROTLI_OPERATION_FLUSH` does:
  a `Decoder` fed everything returned so far outputs all the input given so far. It costs a few bytes plus the ratio of a shorter meta-block
  (the match finder works inside one meta-block). With nothing buffered it returns `''`.
* `finish()` writes the last meta-block (ISLAST) and returns the remaining bytes, then resets the encoder.

## Errors

Misuse (a negative `$maxSize`) throws PHP's `\ValueError`. Bad input data (corrupt, truncated or otherwise invalid streams, bytes after the end,
a stream over `$maxSize`, the large-window extension) throws `\UnexpectedValueException` with a message that names Brotli, so that
`catch (\UnexpectedValueException)` catches a data error from any charm package. There is no exception class of this package. PHP warnings and
errors raised while decoding corrupt bytes are converted to it as well (the previous exception is attached when there is one), and the
caller's error handler is not called for them. A missing or damaged `resources/dictionary.bin` is the library's own I/O problem and throws
`\RuntimeException`. Out-of-memory from a huge but legal stream without a `$maxSize` is not something PHP can turn into an exception.

## What is supported

Decoder: every meta-block kind (compressed, uncompressed, metadata with its skipped bytes, empty last), simple and complex prefix codes,
block types and block counts for literals, commands and distances, context maps (run-length coded, with the inverse move-to-front), the
four literal context modes, NPOSTFIX and NDIRECT, the distance ring buffer, the static dictionary with all 121 transforms, and window
sizes from 1 KiB to 16 MiB (WBITS 10 to 24). The window size is used the way the RFC defines it: a distance above
`min(window, bytes output so far)` is a dictionary reference.

Not supported:

* **Shared (custom) dictionaries.** Not part of RFC 7932's stream format.
* **The large-window extension** (WBITS escape with `m == 1`, window above 16 MiB). It is not in RFC 7932; such a stream throws
  `\UnexpectedValueException` naming it.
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
| | `Brotli::compress()` (3.05) | 133 | 41 | 169 | 44 |
| PHP binary 4 MiB | libbrotli q1 (2.19 / 2.36) | 69 | 26 | 80 | 29 |
| | libbrotli q5 (2.63 / 2.83) | 69 | 28 | 86 | 31 |
| | libbrotli q9 (2.68 / 2.87) | 69 | 28 | 88 | 32 |
| | libbrotli q11 (2.97 / 3.18) | 64 | 29 | 80 | 31 |
| | `Brotli::compress()` (2.45 / 2.62) | 86 | 34 | 106 | 39 |

(Ratios of the binary rows: PHP 8.3's binary / PHP 8.5's binary.) The decoder is about 30-45 MB/s without the JIT and 65-170 MB/s with
the tracing JIT. It is slowest on binary data, where most of the output comes from literals (one prefix-code lookup per byte in PHP).
Native `ext-brotli` is not installed on the test machine and was not measured; native decoders run at hundreds of MB/s.

Streaming (`bench/bench.php`, the same streams, `Decoder` fed `str_split($stream, 65536)`, best of 4 runs, back to back with `decompress()`):
with the tracing JIT the `Decoder` runs at 80-91 percent of `decompress()` (PHP 8.5: prose 80-83, binary 88-91; PHP 8.3: prose 83-85, binary 88-91),
about 56-125 MB/s; without the JIT at 96-98 percent (27-42 MB/s). The `Encoder` fed 64 KiB chunks produces the same bytes as `compress()` at the same speed. `decompress()` itself
was measured before and after the streaming work, back to back (best of 4, all 16 reference streams of `bench/data`, aggregate): PHP 8.5 tracing 84.9-88.8 before, 89.6-91.2 after; PHP 8.3 tracing
75.8-77.1 before, 72.8-74.1 after (about 4 percent slower); PHP 8.5 without the JIT 30.8-31.2 before, 29.5-30.4 after (about 2 percent slower).
Differences of this size are within the noise of a shared machine.

Compression with `Brotli::compress()`: 9-10 MB/s on the prose and 7-8 MB/s on the binary with the tracing JIT, 4-5 MB/s without.

Reproduce:

```
composer install
php bench/run.php                      # --runs=3 for a quick run
```

Without python3 and libbrotli only the rows for our own compressor are measured.

## Compression

`compress()` (and the `Encoder`) cuts the input into meta-blocks of 1 MiB. Each meta-block has one block type per category, one prefix code for the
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
| prose 1.2 MB | 393,243 | 444,131 | 372,618 | 342,058 |
| PHP binary 4 MiB (8.5) | 1,600,227 | 1,776,426 | 1,483,811 | 1,319,792 |

So the output is 11 percent smaller than quality 1 on the prose and 10 percent smaller on the binary, 6 percent larger than quality 5 on the
prose and 8 percent larger on the binary, and 15 to 21 percent larger than quality 11. Every output is accepted by libbrotli (see
Tests).

## Limitations

* Pure PHP: 30-170 MB/s decoding (table above), far slower than a native decoder.
* No shared dictionaries, no large-window streams. `decompress()` holds the whole input and output in memory (the `Decoder` does not). Use `$maxSize` for untrusted input.
* Out-of-memory on a legal stream that expands a lot is not an exception PHP can turn into an `\UnexpectedValueException`: use `$maxSize`.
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
  bytes. The only outcomes allowed are `\UnexpectedValueException` or a returned string; a PHP warning fails the test.
* `MaxSizeTest`: exact size passes and one byte less throws; a meta-block that declares more than the limit is refused before it is decoded (also
  when the stream is cut off); the limit over several meta-blocks; negative limit.
* `CompressTest`: round trips of 19 inputs (including 2 MB, which has several meta-blocks).
* `StreamDecoderTest`: every fixture through the `Decoder` with five split patterns (one chunk, 1-byte chunks, random sizes, random sizes with empty
  chunks, 4097-byte chunks) against the plaintext; truncated and damaged streams with random splits get the verdict (and output) of `decompress()`;
  every truncation of four small streams; `$maxSize` (exact, one less, no overshoot across meta-blocks, a bomb fed byte by byte is refused at its header);
  bytes after the end; memory over a stream of 64 MiB of output (a 4 MiB window, fed in 64 KiB chunks, peak under 32 MiB) and over 64 uncompressed meta-blocks with a 1 KiB window.
  `StreamEncoderTest`: output independent of the chunking (also across the 1 MiB meta-block boundary), equal to `compress()`, `flush()` at random points
  (decoded by `decompress()`, the `Decoder` and libbrotli), the flush contract, reuse after `finish()`, the empty input.
* `ReadmeExamplesTest`: the README's PHP examples (including both streaming ones) are run, and the API listing is compared with the classes by reflection.
* `TracingJitTest`: the tracing JIT, in a child process (one-shot and streaming decoding, encoding with flushes).
* `php tests/tools/fuzz.php compress|decode|stream-decode|stream-encode [cases] [seed]` (needs libbrotli): `compress` feeds random inputs (size 0 to 300,000; random bytes,
  small alphabets, runs, repeated chunks, prose, HTML, binary, numbers, skewed bytes, far repeats) to `compress()` and checks the stream with
  libbrotli and with our decoder. `decode` damages libbrotli streams (random quality, window, mode, block size, NPOSTFIX/NDIRECT, context
  modelling, flushes) with bit flips, truncation, inserted, deleted and replaced bytes and requires our decoder to return the same bytes as libbrotli,
  or to throw exactly when libbrotli rejects. Final runs: `decode` 400,000 cases (PHP 8.5, seed 12), 200,000 (PHP 8.3 with the tracing JIT, seed 14) and 20,000 (PHP 8.4 with the tracing JIT, seed 21), 0
  mismatches (in the 200,000-case run 23 percent of the damaged streams still decoded, to identical bytes in both decoders, and 77 percent were rejected by both); `compress` 20,000 cases (500 MB in; PHP 8.5 with the tracing JIT, seed 13) and 1,000 (PHP 8.4), 0 failures. An earlier
  `decode` run found two real differences that are fixed and now covered by tests: prefix and suffix bytes of the transforms were generated as UTF-8 instead
  of single bytes, and a metadata meta-block with ISLAST set was refused although libbrotli accepts it.
  `stream-decode` feeds intact, damaged, truncated and over-long libbrotli streams to the `Decoder` in random chunks (empty and 1-byte ones included), half of the cases with a random
  `$maxSize`, and requires the same output or the same rejection as `decompress()` (and `decompress()` the same as libbrotli): 300,000 cases (PHP 8.5, seed 31) and 200,000 (PHP 8.3 with the tracing JIT, seed 32),
  0 mismatches. `stream-encode` feeds random inputs to the `Encoder` in random chunks with random `flush()` calls (libbrotli, `decompress()` and the `Decoder` must read the result; without flushes it must equal
  `compress()`): 3,000 cases (PHP 8.5 with the tracing JIT, seed 33) and 2,000 (PHP 8.3, seed 34), 0 mismatches.

CI (`.github/workflows/tests.yml`) runs PHP 8.2 to 8.5 and installs libbrotli so that the cross-checks run. (PHPUnit 11 needs `ext-mbstring`; the
default `php8.3` on the development machine has none, so the suite was run with `php8.5`.)

## License

MIT
