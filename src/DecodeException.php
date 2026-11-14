<?php

declare(strict_types=1);

namespace Charm\Brotli;

/**
 * Thrown by Brotli::decompress() for every failure caused by the input: an invalid or truncated stream, bytes after the end of the
 * stream, a stream that uses the large-window extension, or output that would exceed the size limit.
 */
final class DecodeException extends \RuntimeException
{
}
