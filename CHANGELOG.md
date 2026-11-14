# Changelog

## [0.1.0-RC2]
### Added
- `Decoder`: an incremental decompressor. `decode($chunk)` takes input in chunks of any size and alignment and returns the output that became
  available; `finish()` ends the input (throws if the stream is incomplete) and resets. Chunking never changes the result; same strictness as
  `decompress()`; `new Decoder(maxSize:)` limits the output of the whole stream; memory is bounded by the window, not the stream.
- `Encoder`: an incremental compressor with `encode()`, `flush()` (everything so far becomes decodable, as libbrotli's FLUSH) and `finish()`.
  Meta-blocks of 1 MiB; the output does not depend on the chunking, and `Brotli::compress()` returns the same bytes as an `Encoder` given the whole input.
- `tests/tools/fuzz.php`: `stream-decode` and `stream-encode` modes. `bench/bench.php`: streaming rows.
### Changed
- **Breaking:** `DecodeException` is removed. Every failure caused by the input throws `\UnexpectedValueException` (message naming Brotli),
  following the exception policy of the charm packages. PHP warnings raised on corrupt input are still converted to it.
- **Breaking:** a negative `$maxSize` throws `\ValueError` instead of `\InvalidArgumentException`.
- `compress()` cuts the input into meta-blocks of 1 MiB instead of 16 MiB (the output for inputs over 1 MiB differs; it stays decodable by every decoder).
- The decoder keeps the state of one meta-block between calls internally; `Brotli::decompress()` is not slower.

## [0.1.0-RC1]
First release candidate.
### Added
- `Brotli::decompress($data, maxSize:)`: a Brotli (RFC 7932) decoder for every stream (all meta-block kinds, simple and complex prefix
  codes, block types, context maps, the static dictionary and its 121 transforms, windows from 1 KiB to 16 MiB), with an output limit that
  refuses a meta-block before decoding it. Large-window streams (a non-RFC extension) and shared dictionaries are refused.
- `Brotli::compress($data)`: a greedy LZ77 compressor (about 13 percent smaller than libbrotli quality 1, 4 to 9 percent larger than quality 5).
