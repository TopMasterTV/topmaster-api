<?php

declare(strict_types=1);

interface TopGestorAdditionalSyncEnqueuer
{
    /** @param array<string,mixed> $customer @param array<string,mixed> $eventContext */
    public function enqueue(array $customer, array $eventContext): array;
}

final class TopGestorAdditionalSyncFeature
{
    public static function isEnqueueEnabled(mixed $value): bool
    {
        return $value === '1';
    }
}

final class TopGestorPdoAdditionalSyncEnqueuer implements TopGestorAdditionalSyncEnqueuer
{
    private const MAX_ACCESSES = 50;
    private const MAX_MATCHES_PER_ACCESS = 100;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $credentialHmacKey,
        private readonly ?TopGestorAdditionalSyncScope $scope = null,
    ) {
        if (strlen($this->credentialHmacKey) < 32) {
            throw new InvalidArgumentException('CREDENTIAL_HMAC_KEY_INVALID');
        }
    }

    public function enqueue(array $customer, array $eventContext): array
    {
        $delivery = $eventContext['event_key'] ?? null;
        $customerId = filter_var(
            $eventContext['customer_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]],
        );
        if (!is_string($delivery) || preg_match('/\A[a-f0-9]{64}\z/', $delivery) !== 1
            || $customerId === false) {
            throw new InvalidArgumentException('ADDITIONAL_SYNC_CONTEXT_INVALID');
        }
        $localClientId = $this->scope?->localClientFor((int)$customerId);
        if ($this->scope !== null && $localClientId === null) {
            throw new RuntimeException('ADDITIONAL_SYNC_SCOPE_REJECTED');
        }

        $accesses = $customer['accesses'] ?? [];
        if (!is_array($accesses) || !array_is_list($accesses)) {
            throw new InvalidArgumentException('ADDITIONAL_ACCESSES_INVALID');
        }
        if (count($accesses) > self::MAX_ACCESSES) {
            throw new RuntimeException('ADDITIONAL_ACCESSES_LIMIT_EXCEEDED');
        }

        $primary = $this->credentials($customer);
        $primaryHmac = $primary === null ? null : $this->credentialHmac($primary);
        $seen = [];
        $queued = 0;

        foreach ($accesses as $access) {
            if (!is_array($access)) continue;
            $credentials = $this->credentials($access);
            if ($credentials === null) continue;
            $accessHmac = $this->credentialHmac($credentials);
            if ($primaryHmac !== null && hash_equals($primaryHmac, $accessHmac)) continue;
            if (isset($seen[$accessHmac])) continue;
            $seen[$accessHmac] = true;

            $accessId = $this->accessId($access['id'] ?? $access['access_id'] ?? null);
            $matches = $this->matchingSystems($credentials, $localClientId);
            if (count($matches) > self::MAX_MATCHES_PER_ACCESS) {
                throw new RuntimeException('ADDITIONAL_MATCHES_LIMIT_EXCEEDED');
            }
            foreach ($matches as $system) {
                $queued += $this->insertJob(
                    $delivery,
                    $accessHmac,
                    (int)$customerId,
                    $accessId,
                    $system,
                );
            }
        }

        return ['accesses_considered'=>count($seen), 'jobs_queued'=>$queued];
    }

    /** @param array{usuario:string,senha:string} $credentials */
    private function matchingSystems(array $credentials, ?int $localClientId): array
    {
        $clientPredicate = $localClientId === null ? '' : ' AND s.cliente_id = :cliente_id';
        $statement = $this->pdo->prepare(<<<SQL
            SELECT
                s.id AS sistema_id,
                s.cliente_id,
                s.vencimento::text AS vencimento_anterior,
                v.versao AS versao_anterior,
                COALESCE(b.nome, m.nome, 'SEM_PROVEDOR') AS provedor
            FROM public.sistemas AS s
            INNER JOIN public.topmaster_sistema_vencimento_versoes AS v
                ON v.sistema_id = s.id
            LEFT JOIN public.modelos_sistemas AS m ON m.id = s.modelo_id
            LEFT JOIN public.provedor_blocos AS b ON b.id = m.bloco_id
            WHERE s.usuario = :usuario
              AND s.senha = :senha
              {$clientPredicate}
            ORDER BY s.id
            LIMIT 101
            SQL);
        if ($localClientId !== null) $credentials['cliente_id'] = $localClientId;
        $statement->execute($credentials);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function insertJob(
        string $delivery,
        string $accessHmac,
        int $customerId,
        ?string $accessId,
        array $system,
    ): int {
        $statement = $this->pdo->prepare(<<<'SQL'
            INSERT INTO public.topgestor_sincronizacoes_adicionais (
                delivery_hmac, access_hmac, topgestor_customer_id,
                topgestor_access_id, sistema_id, cliente_id, provedor,
                vencimento_anterior, versao_anterior
            ) VALUES (
                :delivery, :access, :customer, :access_id, :system,
                :client, :provider, :expiration, :version
            )
            ON CONFLICT (delivery_hmac, access_hmac, sistema_id) DO NOTHING
            RETURNING id
            SQL);
        $statement->bindValue(':delivery', $delivery, PDO::PARAM_STR);
        $statement->bindValue(':access', $accessHmac, PDO::PARAM_STR);
        $statement->bindValue(':customer', $customerId, PDO::PARAM_INT);
        $statement->bindValue(':access_id', $accessId, $accessId === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $statement->bindValue(':system', (int)$system['sistema_id'], PDO::PARAM_INT);
        $statement->bindValue(':client', (int)$system['cliente_id'], PDO::PARAM_INT);
        $statement->bindValue(':provider', (string)$system['provedor'], PDO::PARAM_STR);
        $statement->bindValue(
            ':expiration',
            $system['vencimento_anterior'],
            $system['vencimento_anterior'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR,
        );
        $statement->bindValue(':version', (int)$system['versao_anterior'], PDO::PARAM_INT);
        $statement->execute();
        return $statement->fetchColumn() === false ? 0 : 1;
    }

    /** @return array{usuario:string,senha:string}|null */
    private function credentials(array $source): ?array
    {
        $user = $source['usuario'] ?? $source['username'] ?? null;
        $password = $source['password'] ?? $source['senha'] ?? null;
        if (!is_string($user) || trim($user) === '' || !is_string($password) || trim($password) === '') {
            return null;
        }
        return ['usuario'=>$user, 'senha'=>$password];
    }

    /** @param array{usuario:string,senha:string} $credentials */
    private function credentialHmac(array $credentials): string
    {
        return hash_hmac(
            'sha256',
            $credentials['usuario']."\0".$credentials['senha'],
            $this->credentialHmacKey,
        );
    }

    private function accessId(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) return null;
        $text = trim((string)$value);
        return $text !== '' && strlen($text) <= 120 ? $text : null;
    }
}
