<?php

declare(strict_types=1);

namespace Charm\Brotli;

use Charm\Brotli\Internal\{Decoder as Core, Incomplete};

/**
 * Incremental Brotli decompressor. Feed it input in chunks of any size and any alignment (a chunk may end anywhere, even inside a bit
 * field); it returns the output that became available. Where the chunks are cut never changes the result.
 *
 *     $decoder = new Decoder();
 *     $in = fopen('data.br', 'rb');
 *     while (!feof($in)) {
 *         fwrite($out, $decoder->decode(fread($in, 65536)));
 *     }
 *     fwrite($out, $decoder->finish());
 *
 * Semantics:
 *  - A long meta-block is decoded as far as the buffered input allows, and that output is returned; up to about 4 KiB of the newest input is
 *    held back until more arrives (or finish()). A unit that cannot be decoded at all yet (a meta-block header, an uncompressed or metadata
 *    meta-block) is tried again only when the buffered input has doubled (or in finish()), so the total work stays linear.
 *  - Memory: the decoder keeps the window of the stream (from WBITS), not the whole output, plus the input not yet used.
 *  - Same strictness as Brotli::decompress(): bytes after the end of the stream throw \UnexpectedValueException in decode() as soon as they are seen;
 *    the large-window extension is rejected.
 *  - $maxSize counts the output of the whole stream and is checked before a meta-block that would pass it is decoded.
 *  - An invalid stream throws \UnexpectedValueException in decode() or finish(); an input that is invalid in a way only visible from the bytes that
 *    follow it may be reported by a later decode() or by finish(). After an \UnexpectedValueException the decoder is in an undefined state: discard it.
 */
final class Decoder
{
    private Core $core;

    /**
     * @param ?int $maxSize the most bytes of output over the whole stream; null for no limit
     * @throws \ValueError if $maxSize is negative
     */
    public function __construct(private readonly ?int $maxSize = null)
    {
        if ($maxSize !== null && $maxSize < 0) {
            throw new \ValueError('$maxSize must not be negative.');
        }
        $this->core = Core::stream($maxSize);
    }

    /**
     * Adds input and returns the decompressed bytes it completed (possibly '').
     *
     * @throws \UnexpectedValueException
     */
    public function decode(string $chunk): string
    {
        return $this->run(false, $chunk);
    }

    /**
     * Ends the input: returns any output still held, and throws \UnexpectedValueException if the stream is incomplete (no input at all is
     * incomplete too, as for decompress('')). Resets the decoder, so it can decode another stream.
     *
     * @throws \UnexpectedValueException
     */
    public function finish(): string
    {
        try {
            return $this->run(true, '');
        } finally {
            $this->core = Core::stream($this->maxSize);
        }
    }

    private function run(bool $final, string $chunk): string
    {
        // A read past the end of a string must not escape as a warning: it becomes an \UnexpectedValueException.
        \set_error_handler(static function (int $no, string $msg): never {
            throw new \UnexpectedValueException('Corrupted Brotli data (' . $msg . ').');
        });
        try {
            return $final ? $this->core->finish() : $this->core->push($chunk);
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
