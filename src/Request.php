<?php

declare(strict_types=1);

namespace PHPAsyncHttpClient;

use Symfony\Component\HttpFoundation\Response;

final class Request
{
    public function __construct(
        public bool $accepted,
        public string $requestId,
        public int $readyResponseCount,
        public int $inflightRequestCount = 0,
        public ?Response $response = null,
        public ?string $outcome = null,
        public ?string $errorMessage = null
    ) {
    }
}
