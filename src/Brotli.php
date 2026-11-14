<?php

declare(strict_types=1);

namespace Charm\Brotli;

use Charm\Brotli\Internal\{Decoder as Core, Encoder as Packer, Incomplete};

/**
 * A userspace Brotli (RFC 7932) codec in plain PHP.
 *
 * decompress() reads every valid stream: all meta-block types (compressed, uncompressed, metadata, empty), simple and complex prefix
 * codes, block types and context maps, the static dictionary with its 121 transforms, any window size from 1 KiB to 16 MiB. compress()
 * writes one stream with a greedy hash-chain LZ77 and one Huffman code per category; its output is valid for every decoder.
 */
final class Brotli
{
    /** Compresses $data into a Brotli stream (window 4 MiB, no dictionary references). */
    public static function compress(string $data): string
    {
        return Packer::encode($data);
    }

    /**
     * Decompresses one Brotli stream. With $maxSize the call throws \UnexpectedValueException before decoding a meta-block that would take
     * the total output past that many bytes. A negative $maxSize throws \ValueError.
     *
     * @throws \UnexpectedValueException for any input that is not exactly one valid stream
     */
    public static function decompress(string $data, ?int $maxSize = null): string
    {
        if ($maxSize !== null && $maxSize < 0) {
            throw new \ValueError('$maxSize must not be negative.');
        }
        if ($data === '') {
            throw new \UnexpectedValueException('Empty input is not a Brotli stream.');
        }

        // A read past the end of a string must not escape as a warning: it becomes an \UnexpectedValueException.
        \set_error_handler(static function (int $no, string $msg): never {
            throw new \UnexpectedValueException('Corrupted Brotli data (' . $msg . ').');
        });
        try {
            return Core::decode($data, $maxSize);
        } catch (Incomplete $e) {
            throw new \UnexpectedValueException($e->getMessage(), 0, $e);
        } catch (\UnexpectedValueException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \UnexpectedValueException('Corrupted Brotli data.', 0, $e);
        } finally {
            \restore_error_handler();
        }
    }
}
