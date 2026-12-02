<?php

declare(strict_types=1);

interface TopGestorAdditionalAccessSystemReader
{
    /** @return array{usuario:string,senha:string}|null */
    public function credentialsFor(int $systemId, int $clientId): ?array;
}

final class TopGestorPdoAdditionalAccessSystemReader implements TopGestorAdditionalAccessSystemReader
{
    public function __construct(private readonly PDO $pdo) {}

    public function credentialsFor(int $systemId, int $clientId): ?array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            SELECT usuario, senha
            FROM public.sistemas
            WHERE id=:system AND cliente_id=:client
            LIMIT 1
            SQL);
        $statement->execute(['system'=>$systemId, 'client'=>$clientId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_string($row['usuario'] ?? null)
            || trim($row['usuario']) === '' || !is_string($row['senha'] ?? null)
            || trim($row['senha']) === '') return null;
        return ['usuario'=>$row['usuario'], 'senha'=>$row['senha']];
    }
}

interface TopGestorAdditionalAccessDiagnosticLimiter
{
    public function claim(): bool;
}

final class TopGestorFileAdditionalAccessDiagnosticLimiter implements TopGestorAdditionalAccessDiagnosticLimiter
{
    public function __construct(private readonly string $claimFile) {}

    public function claim(): bool
    {
        $directory = dirname($this->claimFile);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) return false;
        $handle = @fopen($this->claimFile, 'x');
        if ($handle === false) return false;
        fwrite($handle, gmdate(DATE_ATOM));
        fclose($handle);
        @chmod($this->claimFile, 0600);
        return true;
    }
}

final class TopGestorAdditionalAccessDiagnostic
{
    public const PATH = '/diagnostics/top-gestor/additional-accesses/mateus';
    public const EXTERNAL_CUSTOMER_ID = '143502';
    public const LOCAL_CLIENT_ID = 470;
    public const INVICTUS_SYSTEM_ID = 756;

    public function __construct(
        private readonly string $webhookSecret,
        private readonly TopGestorProbeApiClient $apiClient,
        private readonly TopGestorAdditionalAccessSystemReader $systems,
        private readonly TopGestorAdditionalAccessDiagnosticLimiter $limiter,
    ) {
        if (strlen($this->webhookSecret) < 32) {
            throw new InvalidArgumentException('ADDITIONAL_ACCESS_DIAGNOSTIC_AUTH_INVALID');
        }
    }

    /** @param array<string,string> $headers @return array{status:int,body:array<string,mixed>} */
    public function handle(string $method, string $path, array $headers): array
    {
        if ($method !== 'POST' || $path !== self::PATH) return $this->failure(404);
        $normalized = [];
        foreach ($headers as $name=>$value) $normalized[strtolower(trim($name))] = trim($value);
        $timestamp = $normalized['x-topmaster-diagnostic-timestamp'] ?? '';
        $signature = $normalized['x-topmaster-diagnostic-signature'] ?? '';
        if (!preg_match('/\A[0-9]{10}\z/', $timestamp)
            || abs(time() - (int)$timestamp) > 300
            || !preg_match('/\Asha256=([a-f0-9]{64})\z/', $signature, $matches)
            || !hash_equals(hash_hmac('sha256', $method."\n".$path."\n".$timestamp, $this->webhookSecret), $matches[1])) {
            return $this->failure(401);
        }
        if (!$this->limiter->claim()) return $this->failure(409);

        try {
            $invictus = $this->systems->credentialsFor(self::INVICTUS_SYSTEM_ID, self::LOCAL_CLIENT_ID);
            if ($invictus === null) return $this->failure(503);
            $response = $this->apiClient->fetchCustomer(self::EXTERNAL_CUSTOMER_ID);
            $customer = isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;

            $location = 'absent';
            $accesses = [];
            if (array_key_exists('accesses', $customer)) {
                if (is_array($customer['accesses']) && array_is_list($customer['accesses'])) {
                    $location = 'customer.accesses';
                    $accesses = $customer['accesses'];
                } else {
                    $location = 'invalid';
                }
            } elseif (array_key_exists('accesses', $response)) {
                if (is_array($response['accesses']) && array_is_list($response['accesses'])) {
                    $location = 'root.accesses';
                    $accesses = $response['accesses'];
                } else {
                    $location = 'invalid';
                }
            }

            $primary = $this->credentials($customer);
            $withRequiredFields = 0;
            $primaryPresent = false;
            $invictusPresent = false;
            foreach ($accesses as $access) {
                if (!is_array($access)) continue;
                $credentials = $this->credentials($access);
                if ($credentials === null) continue;
                $withRequiredFields++;
                if ($primary !== null && $this->same($primary, $credentials)) $primaryPresent = true;
                if ($this->same($invictus, $credentials)) $invictusPresent = true;
            }

            return ['status'=>200, 'body'=>[
                'accesses_location'=>$location,
                'accesses_count'=>count($accesses),
                'accesses_with_required_fields'=>$withRequiredFields,
                'primary_credentials_present'=>$primary !== null,
                'primary_present_in_accesses'=>$primaryPresent,
                'invictus_756_present'=>$invictusPresent,
            ]];
        } catch (Throwable) {
            return $this->failure(503);
        }
    }

    /** @param array<string,mixed> $source @return array{usuario:string,senha:string}|null */
    private function credentials(array $source): ?array
    {
        $user = $source['usuario'] ?? $source['username'] ?? null;
        $password = $source['password'] ?? $source['senha'] ?? null;
        if (!is_string($user) || trim($user) === '' || !is_string($password) || trim($password) === '') return null;
        return ['usuario'=>$user, 'senha'=>$password];
    }

    /** @param array{usuario:string,senha:string} $left @param array{usuario:string,senha:string} $right */
    private function same(array $left, array $right): bool
    {
        return hash_equals($left['usuario'], $right['usuario'])
            && hash_equals($left['senha'], $right['senha']);
    }

    /** @return array{status:int,body:array{error:string}} */
    private function failure(int $status): array
    {
        return ['status'=>$status, 'body'=>['error'=>'DIAGNOSTIC_UNAVAILABLE']];
    }
}
