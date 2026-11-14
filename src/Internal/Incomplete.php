<?php

declare(strict_types=1);

namespace Charm\Brotli\Internal;

/**
 * The input ended inside the stream. Internal to the decoders: Brotli::decompress() and the public Decoder turn it into an \UnexpectedValueException.
 *
 * @internal
 */
final class Incomplete extends \UnexpectedValueException
{
    public function __construct()
    {
        parent::__construct('Truncated Brotli stream.');
    }
}
