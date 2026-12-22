<?php

namespace MagicLink\Exceptions;

use RuntimeException;

class LegacyActionFormatException extends RuntimeException
{
    /**
     * Create a new LegacyActionFormatException instance.
     *
     * @param  \Exception|null  $previous
     */
    public static function detected($previous = null): LegacyActionFormatException
    {
        return new self(
            'The action of this magic link is invalid or uses an unsupported legacy format. Please create a new magic link.',
            0,
            $previous
        );
    }
}
