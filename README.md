# PHPAsyncHttpClient

PHP SDK for `HttpAsyncProxy`.

## Requirements

- PHP 8.1+
- `ext-curl`
- `ext-json`
- `ext-hash`

## Install

```bash
composer require amo/php-async-http-client
```

## Usage

```php
<?php

declare(strict_types=1);

use PHPAsyncHttpClient\HttpAsyncProxyClient;
use PHPAsyncHttpClient\Request;
use Symfony\Component\HttpFoundation\Response;

$client = new HttpAsyncProxyClient('http://127.0.0.1:8080');

// Secret must be the same raw secret bytes configured on proxy side.
$token = $client->authenticate('client-a', 'super-secret-key-bytes');

$ack = $client->request(
    method: 'GET',
    url: 'http://node-delay:9090/delay?ms=500',
    headers: ['accept' => 'application/json'],
    onSent: static function (Request $status): void {
        echo 'Enqueued request: ' . $status->requestId . PHP_EOL;
    },
    onResponse: static function (Request $status): void {
        $response = $status->response; // Symfony Response
        if ($response instanceof Response) {
            $body = json_decode($response->getContent(), true);
            // $body['first_name'] is available for NodeDelayServer responses.
        }
        echo 'Fetched response for: ' . $status->requestId . PHP_EOL;
    }
);

// Immediate ACK includes count of ready responses available now.
$readyCount = $ack->readyResponseCount;
$inflightCount = $ack->inflightRequestCount;
$requestId = $ack->requestId;

$responses = $client->responses(limit: 50);
$inflightAfterFetch = $responses['inflight_request_count'];

// Resolve all sent/tracked requests (blocks until all are resolved or timeout).
$all = $client->resolve(limit: 200, pollSleepMs: 20, timeoutSeconds: 300);

// On fetch, the same Request instance returned by request() is mutated:
// fetched payload is set in $status->response as a Symfony HttpFoundation Response.
// Additional status metadata is also hydrated:
// - $status->outcome
// - $status->errorMessage
// When relay has no status_code, SDK maps outcome to HTTP code:
// timeout => 504, upstream_error => 502, expired => 410, fallback => 500.
```

## Authentication flow

`authenticate()` runs:

1. `POST /v1/auth/challenge`
2. Sign canonical message with HMAC-SHA256
3. `POST /v1/auth/session`

Canonical message:

`sender_id + "\n" + challenge_id + "\n" + nonce + "\n" + expires_at`

Signature encoding:

`base64url(hmac_sha256(secret, canonical_message))`

## API

`HttpAsyncProxyClient`:

- `authenticate(string $senderId, string $secret): string`
- `generateRequestId(): string`
- `request(string $method, string $url, array $headers = [], ?string $body = null, ?int $timeoutMs = null, ?string $requestId = null, ?callable $onSent = null, ?callable $onResponse = null): Request`
- `responses(int $limit = 50): array` (includes `inflight_request_count`)
- `resolve(int $limit = 200, int $pollSleepMs = 20, int $timeoutSeconds = 300): array<string,Request>`

## Local example

Run `/Users/amaury/code/async/PHPAsyncHttpClient/examples/basic.php` after `composer install`.

## Security

Use HTTPS between the PHP app and proxy in production.

## License

MIT. See `LICENSE`.
