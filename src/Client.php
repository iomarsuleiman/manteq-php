<?php

declare(strict_types=1);

namespace Manteq;

use InvalidArgumentException;

final class Client
{
    public const SDK_NAME = 'manteq-php';
    public const SDK_VERSION = '0.1.0';
    public const API_VERSION = '2026-11-23';
    public const DEFAULT_BASE_URL = 'https://manteq.wareed.io';
    public const MAX_RESPONSE_BYTES = 10485760;
    private const MAX_RETRY_WAIT_SECONDS = 30;

    private readonly string $baseUrl;

    public function __construct(
        private readonly string $apiKey,
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly string $apiVersion = self::API_VERSION,
        private readonly int $timeoutSeconds = 30,
        private readonly int $maxRetries = 2,
    ) {
        if (trim($apiKey) === '') {
            throw new InvalidArgumentException('Manteq SDK requires an apiKey (mq_test_... or mq_live_...).');
        }
        self::assertHeaderValue($apiKey, 'apiKey');
        self::assertHeaderValue($apiVersion, 'apiVersion');
        $this->baseUrl = self::validateBaseUrl($baseUrl);
    }

    private static function assertHeaderValue(string $value, string $name): void
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException("Invalid control character in {$name}.");
        }
    }

    private static function validateBaseUrl(string $raw): string
    {
        $trimmed = trim($raw);
        $parts = parse_url($trimmed);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['https', 'http'], true) || $host === '') {
            throw new InvalidArgumentException('baseUrl must be a valid https URL.');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('baseUrl must not contain credentials, query, or fragment.');
        }
        if ($scheme === 'http' && !in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            throw new InvalidArgumentException('baseUrl must use https outside localhost.');
        }
        return rtrim($trimmed, '/');
    }

    private function encodeSegment(string $value): string
    {
        if ($value === '' || $value === '.' || $value === '..') {
            throw new InvalidArgumentException('Invalid path parameter.');
        }
        return rawurlencode($value);
    }

    private function withQuery(string $path, array $query): string
    {
        $filtered = array_filter($query, static fn ($v) => $v !== null && $v !== '');
        return $filtered === [] ? $path : $path . '?' . http_build_query($filtered);
    }

    public function request(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        $verb = strtoupper($method);
        if (!in_array($verb, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new InvalidArgumentException('Unsupported HTTP method.');
        }
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Manteq-Version: ' . $this->apiVersion,
            'Manteq-SDK: ' . self::SDK_NAME . '/' . self::SDK_VERSION,
            'Accept: application/json',
        ];
        if ($organizationId !== null && $organizationId !== '') {
            self::assertHeaderValue($organizationId, 'organizationId');
            $headers[] = 'Manteq-Organization-Id: ' . $organizationId;
        }
        $payload = null;
        if ($verb === 'POST') {
            $idem = $idempotencyKey ?? bin2hex(random_bytes(16));
            if (trim($idem) === '') {
                throw new InvalidArgumentException('idempotencyKey cannot be blank.');
            }
            self::assertHeaderValue($idem, 'idempotencyKey');
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'Idempotency-Key: ' . $idem;
            $payload = json_encode($body ?? (object) [], JSON_THROW_ON_ERROR);
        }

        $url = $this->baseUrl . '/api/v1' . $path;
        $retries = max(0, min(3, $this->maxRetries));
        for ($attempt = 0; $attempt <= $retries; $attempt++) {
            $ch = curl_init($url);
            $raw = '';
            $overflow = false;
            $retryAfterHeader = null;
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $verb,
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => $this->timeoutSeconds,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$retryAfterHeader): int {
                    if (stripos($headerLine, 'retry-after:') === 0) {
                        $retryAfterHeader = trim(substr($headerLine, 12));
                    }
                    return strlen($headerLine);
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$raw, &$overflow): int {
                    if (strlen($raw) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                        $overflow = true;
                        return 0;
                    }
                    $raw .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if ($payload !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            }
            $execOk = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);

            if ($overflow) {
                throw new ApiException($status > 0 ? $status : 502, 'response_too_large', 'Manteq API response exceeded ' . self::MAX_RESPONSE_BYTES . ' bytes.');
            }
            $retryAfterSeconds = self::parseRetryAfter($retryAfterHeader);
            if (($status === 429 || $status >= 500 || $execOk === false) && $attempt < $retries && ($retryAfterSeconds === null || $retryAfterSeconds <= self::MAX_RETRY_WAIT_SECONDS)) {
                if ($retryAfterSeconds !== null) {
                    usleep($retryAfterSeconds * 1_000_000);
                } else {
                    usleep(150_000 * (1 << $attempt));
                }
                continue;
            }
            if ($status >= 300 && $status < 400) {
                throw new ApiException($status, 'redirect_not_allowed', "Unexpected redirect ({$status})");
            }
            if ($execOk === false || $status === 0) {
                throw new ApiException(500, 'network_error', 'Manteq API request failed.');
            }
            $decoded = null;
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    if ($status < 400) {
                        throw new ApiException($status, 'invalid_response', 'Manteq API returned invalid JSON.');
                    }
                    $decoded = [];
                }
            } else {
                $decoded = [];
            }
            $data = is_array($decoded) ? $decoded : [];
            if ($status >= 400) {
                $err = is_array($data['error'] ?? null) ? $data['error'] : [];
                throw new ApiException(
                    $status,
                    (string) ($err['code'] ?? 'api_error'),
                    (string) ($err['message'] ?? "Manteq API error ({$status})"),
                    isset($err['param']) ? (string) $err['param'] : null,
                    isset($err['request_id']) ? (string) $err['request_id'] : null,
                    $retryAfterSeconds,
                );
            }
            if ($status !== 204 && !is_array($decoded)) {
                throw new ApiException($status, 'invalid_response', 'Manteq API returned an unexpected response shape.');
            }
            return $data;
        }
        throw new ApiException(500, 'api_error', 'Manteq API request exhausted retries.');
    }

    private static function parseRetryAfter(?string $header): ?int
    {
        if ($header === null || $header === '') {
            return null;
        }
        if (ctype_digit($header)) {
            return (int) $header;
        }
        $ts = strtotime($header);
        if ($ts === false) {
            return null;
        }
        return max(0, $ts - time());
    }

    public function postCheckouts(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/checkouts', $body, $idempotencyKey, $organizationId);
    }

    public function getCheckoutsById(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/checkouts/' . $this->encodeSegment($id), null, $idempotencyKey, $organizationId);
    }

    public function postCheckoutsByIdPay(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/checkouts/' . $this->encodeSegment($id) . '/pay', $body, $idempotencyKey, $organizationId);
    }

    public function getProducts(?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/products', null, $idempotencyKey, $organizationId);
    }

    public function postProducts(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/products', $body, $idempotencyKey, $organizationId);
    }

    public function getProductsById(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/products/' . $this->encodeSegment($id), null, $idempotencyKey, $organizationId);
    }

    public function getCoupons(?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/coupons', null, $idempotencyKey, $organizationId);
    }

    public function postCoupons(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/coupons', $body, $idempotencyKey, $organizationId);
    }

    public function getMeters(?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/meters', null, $idempotencyKey, $organizationId);
    }

    public function postMeters(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/meters', $body, $idempotencyKey, $organizationId);
    }

    public function postMeterEvents(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/meter-events', $body, $idempotencyKey, $organizationId);
    }

    public function getPricingTablesById(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/pricing-tables/' . $this->encodeSegment($id), null, $idempotencyKey, $organizationId);
    }

    public function getOrders(array $query = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', $this->withQuery('/orders', $query), null, $idempotencyKey, $organizationId);
    }

    public function getOrdersById(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/orders/' . $this->encodeSegment($id), null, $idempotencyKey, $organizationId);
    }

    public function getOrdersByIdRefunds(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/orders/' . $this->encodeSegment($id) . '/refunds', null, $idempotencyKey, $organizationId);
    }

    public function postOrdersByIdRefunds(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/orders/' . $this->encodeSegment($id) . '/refunds', $body, $idempotencyKey, $organizationId);
    }

    public function postCustomerPortalSessions(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/customer-portal-sessions', $body, $idempotencyKey, $organizationId);
    }

    public function postCustomers(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/customers', $body, $idempotencyKey, $organizationId);
    }

    public function getCustomersById(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/customers/' . $this->encodeSegment($id), null, $idempotencyKey, $organizationId);
    }

    public function postCustomersById(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/customers/' . $this->encodeSegment($id), $body, $idempotencyKey, $organizationId);
    }

    public function deleteCustomersById(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('DELETE', '/customers/' . $this->encodeSegment($id), null, $idempotencyKey, $organizationId);
    }

    public function getCustomersByIdCredits(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/customers/' . $this->encodeSegment($id) . '/credits', null, $idempotencyKey, $organizationId);
    }

    public function postCustomersByIdCredits(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/customers/' . $this->encodeSegment($id) . '/credits', $body, $idempotencyKey, $organizationId);
    }

    public function getCustomersByIdUnitCredits(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/customers/' . $this->encodeSegment($id) . '/unit-credits', null, $idempotencyKey, $organizationId);
    }

    public function postCustomersByIdUnitCredits(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/customers/' . $this->encodeSegment($id) . '/unit-credits', $body, $idempotencyKey, $organizationId);
    }

    public function getCustomersByIdEntitlements(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/customers/' . $this->encodeSegment($id) . '/entitlements', null, $idempotencyKey, $organizationId);
    }

    public function getEmbedOrigins(?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/embed/origins', null, $idempotencyKey, $organizationId);
    }

    public function postEmbedOrigins(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/embed/origins', $body, $idempotencyKey, $organizationId);
    }

    public function postEmbedOriginsByIdVerify(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/embed/origins/' . $this->encodeSegment($id) . '/verify', $body, $idempotencyKey, $organizationId);
    }

    public function postEmbedOriginsByIdRevoke(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/embed/origins/' . $this->encodeSegment($id) . '/revoke', $body, $idempotencyKey, $organizationId);
    }

    public function postCheckoutsByIdEmbedSession(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/checkouts/' . $this->encodeSegment($id) . '/embed-session', $body, $idempotencyKey, $organizationId);
    }

    public function getEvents(array $query = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', $this->withQuery('/events', $query), null, $idempotencyKey, $organizationId);
    }

    public function getEventsById(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/events/' . $this->encodeSegment($id), null, $idempotencyKey, $organizationId);
    }

    public function postEventsByIdRedeliver(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/events/' . $this->encodeSegment($id) . '/redeliver', $body, $idempotencyKey, $organizationId);
    }

    public function getEventsSchema(?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/events/schema', null, $idempotencyKey, $organizationId);
    }

    public function getLicenses(array $query = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', $this->withQuery('/licenses', $query), null, $idempotencyKey, $organizationId);
    }

    public function getLicensesById(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/licenses/' . $this->encodeSegment($id), null, $idempotencyKey, $organizationId);
    }

    public function postLicensesByIdRevoke(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/licenses/' . $this->encodeSegment($id) . '/revoke', $body, $idempotencyKey, $organizationId);
    }

    public function postLicensesByIdRestore(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/licenses/' . $this->encodeSegment($id) . '/restore', $body, $idempotencyKey, $organizationId);
    }

    public function postLicensesValidate(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/licenses/validate', $body, $idempotencyKey, $organizationId);
    }

    public function postLicensesActivate(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/licenses/activate', $body, $idempotencyKey, $organizationId);
    }

    public function postLicensesDeactivate(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/licenses/deactivate', $body, $idempotencyKey, $organizationId);
    }

    public function getFeatures(?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/features', null, $idempotencyKey, $organizationId);
    }

    public function postFeatures(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/features', $body, $idempotencyKey, $organizationId);
    }

    public function postEntitlementsCheck(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/entitlements/check', $body, $idempotencyKey, $organizationId);
    }

    public function postEntitlementsOverrides(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/entitlements/overrides', $body, $idempotencyKey, $organizationId);
    }

    public function getSubscriptions(array $query = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', $this->withQuery('/subscriptions', $query), null, $idempotencyKey, $organizationId);
    }

    public function getSubscriptionsById(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/subscriptions/' . $this->encodeSegment($id), null, $idempotencyKey, $organizationId);
    }

    public function postSubscriptionsByIdCancel(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/subscriptions/' . $this->encodeSegment($id) . '/cancel', $body, $idempotencyKey, $organizationId);
    }

    public function postSubscriptionsByIdResume(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/subscriptions/' . $this->encodeSegment($id) . '/resume', $body, $idempotencyKey, $organizationId);
    }

    public function postSubscriptionsByIdPause(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/subscriptions/' . $this->encodeSegment($id) . '/pause', $body, $idempotencyKey, $organizationId);
    }

    public function postSubscriptionsByIdUnpause(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/subscriptions/' . $this->encodeSegment($id) . '/unpause', $body, $idempotencyKey, $organizationId);
    }

    public function postSubscriptionsByIdChangePreview(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/subscriptions/' . $this->encodeSegment($id) . '/change-preview', $body, $idempotencyKey, $organizationId);
    }

    public function postSubscriptionsByIdChange(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/subscriptions/' . $this->encodeSegment($id) . '/change', $body, $idempotencyKey, $organizationId);
    }

    public function postSubscriptionsByIdPaymentMethodUpdateSession(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/subscriptions/' . $this->encodeSegment($id) . '/payment-method-update-session', $body, $idempotencyKey, $organizationId);
    }

    public function getSubscriptionsByIdInvoices(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/subscriptions/' . $this->encodeSegment($id) . '/invoices', null, $idempotencyKey, $organizationId);
    }

    public function getSubscriptionsByIdSeats(string $id, array $query = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', $this->withQuery('/subscriptions/' . $this->encodeSegment($id) . '/seats', $query), null, $idempotencyKey, $organizationId);
    }

    public function postSubscriptionsByIdSeats(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/subscriptions/' . $this->encodeSegment($id) . '/seats', $body, $idempotencyKey, $organizationId);
    }

    public function deleteSubscriptionsByIdSeatsBySeatId(string $id, string $seatId, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('DELETE', '/subscriptions/' . $this->encodeSegment($id) . '/seats/' . $this->encodeSegment($seatId), null, $idempotencyKey, $organizationId);
    }

    public function getInvoicesById(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/invoices/' . $this->encodeSegment($id), null, $idempotencyKey, $organizationId);
    }

    public function getOrganizations(array $query = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', $this->withQuery('/organizations', $query), null, $idempotencyKey, $organizationId);
    }

    public function postOrganizations(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/organizations', $body, $idempotencyKey, $organizationId);
    }

    public function getOrganizationsById(string $id, ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/organizations/' . $this->encodeSegment($id), null, $idempotencyKey, $organizationId);
    }

    public function postOrganizationsByIdClaimLink(string $id, array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/organizations/' . $this->encodeSegment($id) . '/claim-link', $body, $idempotencyKey, $organizationId);
    }

    public function postOnboardingSessions(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/onboarding-sessions', $body, $idempotencyKey, $organizationId);
    }

    public function getVerification(?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/verification', null, $idempotencyKey, $organizationId);
    }

    public function postVerificationProfile(array $body = [], ?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('POST', '/verification/profile', $body, $idempotencyKey, $organizationId);
    }

    public function getPayouts(?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/payouts', null, $idempotencyKey, $organizationId);
    }

    public function getPayoutAccount(?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/payout-account', null, $idempotencyKey, $organizationId);
    }

    public function getLegal(?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/legal', null, $idempotencyKey, $organizationId);
    }

    public function getVersions(?string $idempotencyKey = null, ?string $organizationId = null): array
    {
        return $this->request('GET', '/versions', null, $idempotencyKey, $organizationId);
    }
}
