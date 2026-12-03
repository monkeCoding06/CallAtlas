<?php

declare(strict_types=1);

namespace CallAtlas;

/**
 * Input that is malformed before any lookup happens. The code is part of the
 * public API (error.code), the message is safe to show to clients.
 */
final class InvalidQuery extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
