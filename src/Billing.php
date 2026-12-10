<?php

declare(strict_types=1);

namespace Manteq;

use InvalidArgumentException;
use Throwable;

/**
 * The provider-neutral billing contract shared by every Manteq SDK.
 *
 * Build a subject only from an identity your auth provider verified on the
 * server. Customers are keyed by the provider's stable id, never by email.
 * A subject is ['kind' => 'user'|'organization', 'id' => ..., 'email' => ..., 'name' => ?string].
 */
final class Billing
{
    private const LIVE_STATUSES = ['active', 'trialing', 'past_due'];

    /** @var callable(string, string): string */
    private $reference;

    public function __construct(private readonly Client $client, ?callable $reference = null)
    {
        $this->reference = $reference ?? static fn (string $kind, string $id): string => $kind === 'organization' ? "org:{$id}" : $id;
    }

    public function reference(array $subject): string
    {
        return ($this->reference)((string) ($subject['kind'] ?? ''), (string) ($subject['id'] ?? ''));
    }

    private static function check(array $subject): void
    {
        $kind = $subject['kind'] ?? null;
        if (($kind !== 'user' && $kind !== 'organization') || trim((string) ($subject['id'] ?? '')) === '' || !str_contains((string) ($subject['email'] ?? ''), '@')) {
            throw new InvalidArgumentException('A billing subject needs a kind, a provider id and an email.');
        }
    }

    public function ensureCustomer(array $subject): array
    {
        self::check($subject);
        $ref = $this->reference($subject);
        return $this->client->postCustomers(
            ['external_reference' => $ref, 'email' => $subject['email'], 'name' => $subject['name'] ?? null],
            "customer:{$ref}:{$subject['email']}",
        );
    }

    /** Pushes a profile change from the auth provider, creating the customer if needed. */
    public function syncProfile(array $subject): array
    {
        self::check($subject);
        try {
            return $this->client->postCustomersById($this->reference($subject), ['email' => $subject['email'], 'name' => $subject['name'] ?? null]);
        } catch (ApiException $e) {
            if ($e->status === 404) {
                return $this->ensureCustomer($subject);
            }
            throw $e;
        }
    }

    /** Hosted checkout. Grant access from verified webhooks or can(), never the success redirect. */
    public function checkout(array $subject, array $params): array
    {
        $customer = $this->ensureCustomer($subject);
        return $this->client->postCheckouts([...$params, 'customer_email' => $customer['email'], 'customer_reference' => $this->reference($subject)]);
    }

    public function portal(array $subject, ?string $returnUrl = null): array
    {
        $customer = $this->ensureCustomer($subject);
        return $this->client->postCustomerPortalSessions(array_filter(['customer_id' => $customer['id'], 'return_url' => $returnUrl], static fn ($v) => $v !== null));
    }

    public function subscriptions(array $subject, ?int $limit = null): array
    {
        $customer = $this->ensureCustomer($subject);
        return $this->client->getSubscriptions(array_filter(['customer_id' => $customer['id'], 'limit' => $limit === null ? null : (string) $limit], static fn ($v) => $v !== null));
    }

    public function entitlements(array $subject): array
    {
        return $this->client->getCustomersByIdEntitlements($this->reference($subject));
    }

    /** True only when Manteq confirms access. Errors and outages deny. */
    public function can(array $subject, string $feature): bool
    {
        try {
            return ($this->client->postEntitlementsCheck(['customer_reference' => $this->reference($subject), 'feature' => $feature])['allowed'] ?? false) === true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Records usage once per event id. Reuse the same id on retries. */
    public function recordUsage(array $subject, string $meter, float|int $quantity, string $eventId): array
    {
        $customer = $this->ensureCustomer($subject);
        $scoped = "{$customer['id']}:{$eventId}";
        return $this->client->postMeterEvents(
            ['events' => [['meter' => $meter, 'event_id' => $scoped, 'customer_id' => $customer['id'], 'quantity' => $quantity]]],
            "usage:{$scoped}",
        );
    }

    /**
     * Adds or releases a member's seat on the organization's live subscriptions
     * that have seats. Safe to repeat. Pass the provider's member id.
     *
     * @return array{changed: list<string>, skipped: list<string>}
     */
    public function syncSeat(array $organization, string $member, string $action): array
    {
        if (trim($member) === '') {
            throw new InvalidArgumentException("A seat needs the member's provider id.");
        }
        if ($action !== 'add' && $action !== 'remove') {
            throw new InvalidArgumentException('action must be add or remove.');
        }
        $result = ['changed' => [], 'skipped' => []];
        try {
            $customer = $this->client->getCustomersById($this->reference($organization));
        } catch (ApiException $e) {
            if ($e->status === 404) {
                return $result;
            }
            throw $e;
        }
        $who = strtolower(trim($member)); // the API stores assignees trimmed and lowercased
        foreach ($this->client->getSubscriptions(['customer_id' => $customer['id'], 'limit' => '100'])['data'] ?? [] as $sub) {
            if (!in_array($sub['status'] ?? null, self::LIVE_STATUSES, true)) {
                continue;
            }
            try {
                $seats = $this->client->getSubscriptionsByIdSeats($sub['id'], ['assignee' => $member]);
            } catch (ApiException $e) {
                if (in_array($e->status, [400, 404, 409], true)) {
                    $result['skipped'][] = $sub['id'];
                    continue;
                }
                throw $e;
            }
            if (empty($seats['limit'])) {
                $result['skipped'][] = $sub['id'];
                continue;
            }
            $held = array_values(array_filter($seats['data'] ?? [], static fn (array $s) => ($s['assignee'] ?? null) === $who && ($s['released_at'] ?? null) === null));
            if ($action === 'add' && $held === []) {
                $this->client->postSubscriptionsByIdSeats($sub['id'], ['assignee' => $member], "seat:{$sub['id']}:{$member}:add");
                $result['changed'][] = $sub['id'];
            }
            if ($action === 'remove' && $held !== []) {
                foreach ($held as $seat) {
                    $this->client->deleteSubscriptionsByIdSeatsBySeatId($sub['id'], $seat['id']);
                }
                $result['changed'][] = $sub['id'];
            }
        }
        return $result;
    }
}
