# Changelog

## [0.1.0-RC1]
First release candidate.
### Added
- `Brotli::decompress($data, maxSize:)`: a Brotli (RFC 7932) decoder for every stream (all meta-block kinds, simple and complex prefix
  codes, block types, context maps, the static dictionary and its 121 transforms, windows from 1 KiB to 16 MiB), with an output limit that
  refuses a meta-block before decoding it. Large-window streams (a non-RFC extension) and shared dictionaries are refused.
- `Brotli::compress($data)`: a greedy LZ77 compressor (about 13 percent smaller than libbrotli quality 1, 4 to 9 percent larger than quality 5).
