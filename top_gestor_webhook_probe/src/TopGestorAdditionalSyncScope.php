<?php

declare(strict_types=1);

final class TopGestorAdditionalSyncScope
{
    /** @var list<array{external_customer_id:int,local_client_id:int}> */
    private array $pairs;

    public function __construct(string $configuration)
    {
        $pairs = [];
        foreach (explode(',', $configuration) as $entry) {
            $entry = trim($entry);
            if (preg_match('/\A([1-9][0-9]*):([1-9][0-9]*)\z/', $entry, $matches) !== 1) {
                throw new InvalidArgumentException('ADDITIONAL_SYNC_SCOPE_INVALID');
            }
            $key = $matches[1].':'.$matches[2];
            $pairs[$key] = [
                'external_customer_id'=>(int)$matches[1],
                'local_client_id'=>(int)$matches[2],
            ];
        }
        if ($pairs === []) throw new InvalidArgumentException('ADDITIONAL_SYNC_SCOPE_INVALID');
        $this->pairs = array_values($pairs);
    }

    public function allows(int $externalCustomerId, int $localClientId): bool
    {
        foreach ($this->pairs as $pair) {
            if ($pair['external_customer_id'] === $externalCustomerId
                && $pair['local_client_id'] === $localClientId) return true;
        }
        return false;
    }

    public function localClientFor(int $externalCustomerId): ?int
    {
        $localClientId = null;
        foreach ($this->pairs as $pair) {
            if ($pair['external_customer_id'] !== $externalCustomerId) continue;
            if ($localClientId !== null && $localClientId !== $pair['local_client_id']) {
                throw new RuntimeException('ADDITIONAL_SYNC_SCOPE_AMBIGUOUS');
            }
            $localClientId = $pair['local_client_id'];
        }
        return $localClientId;
    }

    /** @return list<array{external_customer_id:int,local_client_id:int}> */
    public function pairs(): array
    {
        return $this->pairs;
    }
}
