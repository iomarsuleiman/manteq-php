<?php

declare(strict_types=1);

namespace Manteq;

final class Webhook
{
    public static function verify(string $rawBody, string $webhookId, string $timestamp, string $signatureHeader, string $secret, ?int $now = null, int $toleranceSeconds = 300): bool
    {
        if ($toleranceSeconds <= 0 || $webhookId === '' || $timestamp === '' || $signatureHeader === '' || $secret === '' || preg_match('/^[0-9]{1,12}$/', $timestamp) !== 1) {
            return false;
        }
        $now ??= time();
        $ts = (int) $timestamp;
        if ($now - $ts > $toleranceSeconds || $ts - $now > $toleranceSeconds) {
            return false;
        }
        $rawKey = str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret;
        $key = base64_decode($rawKey, true);
        if ($key === false || $key === '') {
            return false;
        }
        $expected = base64_encode(hash_hmac('sha256', "{$webhookId}.{$timestamp}.{$rawBody}", $key, true));
        $parts = array_slice(preg_split('/\s+/', trim($signatureHeader)) ?: [], 0, 20);
        foreach ($parts as $part) {
            $pieces = explode(',', $part);
            if (count($pieces) === 2 && $pieces[0] === 'v1' && $pieces[1] !== '' && hash_equals($expected, $pieces[1])) {
                return true;
            }
        }
        return false;
    }
}
