<?php

declare(strict_types=1);

namespace PHPAsyncHttpClient\Exception;

use RuntimeException;

final class HttpAsyncProxyException extends RuntimeException
{
    public static function fromHttpFailure(string $message, int $statusCode = 0): self
    {
        return new self($message, $statusCode);
    }
}
