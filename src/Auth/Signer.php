<?php

declare(strict_types=1);

namespace PHPAsyncHttpClient\Auth;

final class Signer
{
    /**
     * Canonical message: sender_id + "\n" + challenge_id + "\n" + nonce + "\n" + expires_at
     */
    public static function canonicalMessage(string $senderId, string $challengeId, string $nonce, string $expiresAt): string
    {
        return $senderId . "\n" . $challengeId . "\n" . $nonce . "\n" . $expiresAt;
    }

    /**
     * Returns base64url(HMAC-SHA256(secret, canonical_message))
     */
    public static function signChallenge(string $senderId, string $challengeId, string $nonce, string $expiresAt, string $secret): string
    {
        $message = self::canonicalMessage($senderId, $challengeId, $nonce, $expiresAt);
        $raw = hash_hmac('sha256', $message, $secret, true);

        return self::base64UrlEncode($raw);
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
