<?php

declare(strict_types=1);

namespace PHPAsyncHttpClient;

use PHPAsyncHttpClient\Auth\Signer;
use PHPAsyncHttpClient\Exception\HttpAsyncProxyException;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

final class HttpAsyncProxyClient
{
    private string $baseUrl;
    private ?string $accessToken = null;
    /** @var array<string,callable(Request):void> */
    private array $onResponseCallbacks = [];
    /** @var array<string,Request> */
    private array $requestStatuses = [];

    public function __construct(string $baseUrl)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public static function generateRequestId(): string
    {
        return Uuid::uuid4()->toString();
    }

    /**
     * 1) POST /v1/auth/challenge
     * 2) Sign challenge with HMAC secret
     * 3) POST /v1/auth/session
     */
    public function authenticate(string $senderId, string $secret): string
    {
        $challenge = $this->requestJson('POST', '/v1/auth/challenge', [
            'sender_id' => $senderId,
        ]);
        $signature = Signer::signChallenge(
            $senderId,
            $challenge['challenge_id'],
            $challenge['nonce'],
            $challenge['expires_at'],
            $secret
        );
        $session = $this->requestJson('POST', '/v1/auth/session', [
            'sender_id' => $senderId,
            'challenge_id' => $challenge['challenge_id'],
            'signature' => $signature,
        ]);

        $this->accessToken = $session['access_token'];

        return $this->accessToken;
    }

    /**
     * @param array<string,string> $headers
     */
    public function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        ?int $timeoutMs = null,
        ?string $requestId = null,
        ?callable $onSent = null,
        ?callable $onResponse = null
    ): Request {
        $requestId = $requestId ?? self::generateRequestId();
        $payload = [
            'request_id' => $requestId,
            'method' => strtoupper($method),
            'url' => $url,
            'headers' => $this->normalizeHeaders($headers),
        ];

        if ($body !== null) {
            $payload['body_b64'] = base64_encode($body);
        }

        if ($timeoutMs !== null) {
            $payload['timeout_ms'] = $timeoutMs;
        }

        [$status, $responseHeaders, $data] = $this->requestJsonWithMeta('POST', '/v1/requests', $payload, true);
        if ($status !== 202) {
            throw HttpAsyncProxyException::fromHttpFailure('Unexpected enqueue status: ' . $status, $status);
        }

        $readyCount = 0;
        $header = $responseHeaders['x-ready-response-count'] ?? null;
        if ($header !== null && is_numeric($header)) {
            $readyCount = (int) $header;
        }
        $inflightCount = 0;
        $inflightHeader = $responseHeaders['x-in-flight-request-count'] ?? null;
        if ($inflightHeader !== null && is_numeric($inflightHeader)) {
            $inflightCount = (int) $inflightHeader;
        }
        if (isset($data['inflight_request_count']) && is_numeric($data['inflight_request_count'])) {
            $inflightCount = (int) $data['inflight_request_count'];
        }

        $ack = new Request(
            accepted: (bool) ($data['accepted'] ?? false),
            requestId: (string) ($data['request_id'] ?? ''),
            readyResponseCount: $readyCount,
            inflightRequestCount: $inflightCount
        );

        if ($ack->requestId !== '') {
            $this->requestStatuses[$ack->requestId] = $ack;
        }
        if ($ack->accepted && $onSent !== null) {
            $onSent($ack);
        }
        if ($ack->accepted && $onResponse !== null && $ack->requestId !== '') {
            $this->onResponseCallbacks[$ack->requestId] = $onResponse;
        }

        return $ack;
    }

    /**
     * @return array{items:array<int,array<string,mixed>>,remaining_ready:int,inflight_request_count:int}
     */
    public function responses(int $limit = 50): array
    {
        if ($limit <= 0) {
            throw new HttpAsyncProxyException('limit must be > 0');
        }

        $data = $this->requestJson('GET', '/v1/responses?limit=' . $limit, null, true);

        $items = (array) ($data['items'] ?? []);
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $item = $this->enrichFetchedResponse($item);
            $items[$index] = $item;
            $requestID = (string) ($item['request_id'] ?? '');
            if ($requestID === '') {
                continue;
            }

            $status = $this->requestStatuses[$requestID] ?? new Request(
                accepted: true,
                requestId: $requestID,
                readyResponseCount: 0
            );
            $status->response = $this->toHttpFoundationResponse($item);
            $status->outcome = $this->normalizeOutcome($item['outcome'] ?? null);
            $status->errorMessage = isset($item['error_message']) && is_string($item['error_message'])
                ? $item['error_message']
                : null;
            $this->requestStatuses[$requestID] = $status;

            $cb = $this->onResponseCallbacks[$requestID] ?? null;
            if ($cb !== null) {
                unset($this->onResponseCallbacks[$requestID]);
                $cb($status);
            }
        }

        return [
            'items' => $items,
            'remaining_ready' => (int) ($data['remaining_ready'] ?? 0),
            'inflight_request_count' => (int) ($data['inflight_request_count'] ?? 0),
        ];
    }

    /**
     * Resolve all sent/tracked requests by polling fetchResponses until completion.
     *
     * @return array<string,Request> keyed by request_id
     */
    public function resolve(int $limit = 200, int $pollSleepMs = 20, int $timeoutSeconds = 300): array
    {
        if ($limit <= 0) {
            throw new HttpAsyncProxyException('limit must be > 0');
        }
        if ($pollSleepMs < 0) {
            throw new HttpAsyncProxyException('pollSleepMs must be >= 0');
        }
        if ($timeoutSeconds <= 0) {
            throw new HttpAsyncProxyException('timeoutSeconds must be > 0');
        }

        $deadline = microtime(true) + $timeoutSeconds;
        $inflightCount = 0;
        while (true) {
            $batch = $this->responses($limit);
            $inflightCount = (int) ($batch['inflight_request_count'] ?? 0);
            $unresolved = $this->countUnresolvedTrackedRequests();

            if ($unresolved === 0 && $inflightCount === 0) {
                break;
            }
            if (microtime(true) > $deadline) {
                throw HttpAsyncProxyException::fromHttpFailure(
                    'resolve timeout: unresolved=' . $unresolved . ', inflight=' . $inflightCount
                );
            }
            if (((int) ($batch['remaining_ready'] ?? 0)) === 0 && $pollSleepMs > 0) {
                usleep($pollSleepMs * 1000);
            }
        }

        return $this->requestStatuses;
    }

    /**
     * Decodes proxy body_b64 and enriches response item with:
     * - body_decoded: decoded body string
     * - body_json: decoded JSON object/array when body is JSON
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private function enrichFetchedResponse(array $item): array
    {
        $bodyB64 = $item['body_b64'] ?? null;
        if (!is_string($bodyB64) || $bodyB64 === '') {
            return $item;
        }

        $decoded = base64_decode($bodyB64, true);
        if (!is_string($decoded)) {
            return $item;
        }

        $item['body_decoded'] = $decoded;
        $json = json_decode($decoded, true);
        if (is_array($json)) {
            $item['body_json'] = $json;
        }

        return $item;
    }

    /**
     * @param array<string,mixed> $item
     */
    private function toHttpFoundationResponse(array $item): Response
    {
        $statusCode = 0;
        if (isset($item['status_code']) && is_numeric($item['status_code'])) {
            $statusCode = (int) $item['status_code'];
        }
        if ($statusCode <= 0) {
            $statusCode = match ($this->normalizeOutcome($item['outcome'] ?? null)) {
                'timeout' => 504,
                'upstream_error' => 502,
                'expired' => 410,
                default => 500,
            };
        }

        $headers = [];
        $rawHeaders = $item['headers'] ?? [];
        if (is_array($rawHeaders)) {
            foreach ($rawHeaders as $name => $value) {
                if (!is_string($name)) {
                    continue;
                }
                if (is_string($value) || is_numeric($value)) {
                    $headers[$name] = (string) $value;
                }
            }
        }

        $content = '';
        if (isset($item['body_decoded']) && is_string($item['body_decoded'])) {
            $content = $item['body_decoded'];
        } elseif (isset($item['body_b64']) && is_string($item['body_b64'])) {
            $decoded = base64_decode($item['body_b64'], true);
            if (is_string($decoded)) {
                $content = $decoded;
            }
        }
        if ($content === '' && isset($item['error_message']) && is_string($item['error_message'])) {
            $content = json_encode([
                'error' => $item['error_message'],
                'outcome' => $this->normalizeOutcome($item['outcome'] ?? null),
            ], JSON_UNESCAPED_SLASHES) ?: '';
            if ($content !== '' && !isset($headers['Content-Type'])) {
                $headers['Content-Type'] = 'application/json';
            }
        }

        return new Response($content, $statusCode, $headers);
    }

    private function normalizeOutcome(mixed $outcome): ?string
    {
        if (!is_string($outcome) || $outcome === '') {
            return null;
        }
        return $outcome;
    }

    private function countUnresolvedTrackedRequests(): int
    {
        $count = 0;
        foreach ($this->requestStatuses as $request) {
            if ($request->response === null) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * @param array<string,mixed>|null $payload
     * @return array<string,mixed>
     */
    private function requestJson(string $method, string $path, ?array $payload = null, bool $auth = false): array
    {
        [, , $data] = $this->requestJsonWithMeta($method, $path, $payload, $auth);

        return $data;
    }

    /**
     * @param array<string,mixed>|null $payload
     * @return array{0:int,1:array<string,string>,2:array<string,mixed>}
     */
    private function requestJsonWithMeta(string $method, string $path, ?array $payload = null, bool $auth = false): array
    {
        $ch = curl_init();
        if ($ch === false) {
            throw new HttpAsyncProxyException('Unable to init cURL');
        }

        $headers = [
            'Accept: application/json',
        ];

        $body = null;
        if ($payload !== null) {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
            $headers[] = 'Content-Type: application/json';
        }

        if ($auth) {
            if ($this->accessToken === null || $this->accessToken === '') {
                throw new HttpAsyncProxyException('Missing access token');
            }
            $headers[] = 'Authorization: Bearer ' . $this->accessToken;
        }

        $responseHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_URL => $this->baseUrl . $path,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders): int {
                $trimmed = trim($headerLine);
                if ($trimmed === '' || !str_contains($trimmed, ':')) {
                    return strlen($headerLine);
                }
                [$name, $value] = explode(':', $trimmed, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);

                return strlen($headerLine);
            },
            CURLOPT_TIMEOUT => 30,
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            throw HttpAsyncProxyException::fromHttpFailure('cURL request failed: ' . $err);
        }

        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        /** @var array<string,mixed>|null $decoded */
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw HttpAsyncProxyException::fromHttpFailure('Invalid JSON response from proxy', $status);
        }

        if ($status >= 400) {
            $message = (string) ($decoded['error'] ?? ('HTTP error ' . $status));
            throw HttpAsyncProxyException::fromHttpFailure($message, $status);
        }

        return [$status, $responseHeaders, $decoded];
    }

    /**
     * Ensure empty headers serialize to JSON object ({}) instead of array ([]).
     *
     * @param array<string,string> $headers
     */
    private function normalizeHeaders(array $headers): object|array
    {
        if ($headers === []) {
            return (object) [];
        }

        return $headers;
    }

}
