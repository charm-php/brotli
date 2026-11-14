<?php

declare(strict_types=1);

namespace Charm\Brotli;

use Charm\Brotli\Internal\Encoder as Core;

/**
 * Incremental Brotli compressor. encode() takes input in chunks of any size and returns the compressed bytes that became final;
 * finish() returns the rest.
 *
 *     $encoder = new Encoder();
 *     $out = fopen('data.br', 'wb');
 *     while (!feof($in)) {
 *         fwrite($out, $encoder->encode(fread($in, 65536)));
 *     }
 *     fwrite($out, $encoder->finish());
 *
 * Semantics:
 *  - The input is cut into meta-blocks of 1 MiB (the last one may be shorter): the output of encode() and finish() together does not
 *    depend on how the input was chunked, as long as flush() is not called. encode() returns bytes only when a whole meta-block has been
 *    written (and not even all of its bytes: the last bits wait for the next ones).
 *  - flush() ends the current meta-block early and byte-aligns with an empty metadata meta-block, as libbrotli's BROTLI_OPERATION_FLUSH
 *    does: a Decoder fed everything returned so far outputs all the input given so far. It costs a few bytes and some compression.
 *  - The stream uses WBITS 22 and no static dictionary references. Brotli::compress() returns the same bytes as an Encoder given the
 *    whole input and then finish().
 *  - Memory: one meta-block of input plus the match finder's tables for it.
 */
final class Encoder
{
    private Core $core;

    public function __construct()
    {
        $this->core = new Core();
    }

    /** Adds input and returns the compressed bytes that became final (possibly ''). */
    public function encode(string $chunk): string
    {
        return $this->core->push($chunk);
    }

    /**
     * Returns compressed bytes such that a Decoder fed everything returned so far outputs all input given so far, without ending the
     * stream (it ends the meta-block and byte-aligns with an empty metadata meta-block). Calling it with nothing buffered returns ''.
     */
    public function flush(): string
    {
        return $this->core->flush();
    }

    /** Ends the stream and returns its remaining bytes. Resets the encoder, so it can encode another stream. */
    public function finish(): string
    {
        $out = $this->core->end();
        $this->core = new Core();
        return $out;
    }
}
