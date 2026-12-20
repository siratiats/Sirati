<?php

namespace App\Support;

use RuntimeException;

/**
 * Thrown when an environment variable contains a syntactically invalid value
 * while loading configuration. The message carries the variable key only,
 * never its value, because values may contain credentials.
 */
final class MalformedEnv extends RuntimeException
{
    public static function forKey(string $key): self
    {
        return new self("Malformed environment variable [{$key}].");
    }
}
