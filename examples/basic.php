<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use PHPAsyncHttpClient\HttpAsyncProxyClient;
use PHPAsyncHttpClient\Request;

$senderId = 'client-a';
$senderSecret = 'super-secret-key-bytes';
$targetUrl = 'http://node-delay:9090/delay?ms=500';
$proxyUrl = 'http://http-async-proxy:8080';
$total = 9000;

$client = new HttpAsyncProxyClient($proxyUrl);
$client->authenticate($senderId, $senderSecret);

$startedAt = microtime(true);
$processed = 0;
$errors = 0;

for ($i = 0; $i < $total; $i++) {
    $client->request(
        method: 'GET',
        url: $targetUrl,
        headers: ['accept' => 'application/json'],
        onResponse: static function (Request $request) use (&$processed, &$errors): void {
            $processed++;

            $response = $request->response;
            if ($response === null || $response->getStatusCode() < 200 || $response->getStatusCode() >= 400) {
                $errors++;

                return;
            }

            $payload = json_decode($response->getContent(), true);
            $firstName = is_array($payload) ? ($payload['first_name'] ?? null) : null;
            if (is_string($firstName) && $firstName !== '') {
                echo $processed.' :: '.$firstName.PHP_EOL;
            }
        }
    );
}

$client->resolve(limit: 1000, pollSleepMs: 5, timeoutSeconds: 60);

echo PHP_EOL;
echo 'Requêtes traitées : ' . $processed . PHP_EOL;
echo 'Requêtes en erreur: ' . $errors . PHP_EOL;
echo 'Temps total (s): ' . number_format(microtime(true) - $startedAt, 2) . PHP_EOL;
