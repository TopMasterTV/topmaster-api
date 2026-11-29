<?php

declare(strict_types=1);

final class TopGestorControlledSimulationService
{
    public const CUSTOMER_ID = 143502;

    public function __construct(
        private readonly TopGestorProbeApiClient $apiClient,
        private readonly TopGestorWebhookPersistenceProcessor $processor,
        private readonly string $eventKeySecret,
    ) {
        if (strlen($eventKeySecret) < 32) {
            throw new InvalidArgumentException('EVENT_KEY_INVALID');
        }
    }

    /** @return array{event_key:string,result:array<string,mixed>} */
    public function simulate(int $customerId): array
    {
        if ($customerId !== self::CUSTOMER_ID) {
            throw new InvalidArgumentException('CUSTOMER_NOT_ALLOWED');
        }

        $response = $this->apiClient->fetchCustomer((string)$customerId);
        $customer = isset($response['data']) && is_array($response['data'])
            ? $response['data']
            : $response;
        $restId = filter_var($customer['id'] ?? $customer['customer_id'] ?? null, FILTER_VALIDATE_INT);
        $expiration = $customer['data_de_vencimento'] ?? null;
        if ($restId !== $customerId || !is_string($expiration)
            || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $expiration) !== 1) {
            throw new RuntimeException('REST_CONFIRMATION_INVALID');
        }

        $eventKey = self::eventKey($customerId, $expiration, $this->eventKeySecret);
        $result = $this->processor->process($customer, [
            'event_key'=>$eventKey,
            'customer_id'=>$customerId,
            'ordering_trusted'=>false,
            'source'=>'controlled_rest_reconfirmation',
        ], TopGestorPostgresProcessor::MODE_SIMULATE);

        if (($result['writes_executed'] ?? null) !== 0) {
            throw new RuntimeException('SIMULATION_WRITE_GUARD_FAILED');
        }
        return ['event_key'=>$eventKey, 'result'=>$result];
    }

    public static function eventKey(int $customerId, string $expiration, string $secret): string
    {
        if ($customerId <= 0 || $expiration === '' || strlen($secret) < 32) {
            throw new InvalidArgumentException('EVENT_KEY_INVALID');
        }
        return hash_hmac(
            'sha256',
            'rest-reconfirmation'.chr(0).$customerId.chr(0).$expiration,
            $secret,
        );
    }
}

final class TopGestorPilotSimulationEndpoint
{
    public const PATH = '/internal/topgestor-pilot-simulate';

    private readonly Closure $simulate;

    public function __construct(private readonly string $secret, callable $simulate)
    {
        if (strlen($secret) < 32 || preg_match('/\s/', $secret) === 1) {
            throw new InvalidArgumentException('SIMULATION_CONFIGURATION_INVALID');
        }
        $this->simulate = Closure::fromCallable($simulate);
    }

    /** @param array<string,string> $headers @return array{status:int,body:array<string,mixed>} */
    public function handle(string $method, string $path, array $headers, string $rawBody, string $persistenceMode): array
    {
        if (strtoupper($method) !== 'POST' || $path !== self::PATH) {
            return ['status'=>404, 'body'=>['code'=>'NOT_FOUND']];
        }
        if (!$this->authorized($headers)) {
            return ['status'=>401, 'body'=>['code'=>'AUTHENTICATION_FAILED']];
        }
        if ($persistenceMode !== TopGestorPostgresProcessor::MODE_SIMULATE) {
            return ['status'=>409, 'body'=>['code'=>'SIMULATE_MODE_REQUIRED']];
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || array_keys($payload) !== ['customer_id']
            || filter_var($payload['customer_id'], FILTER_VALIDATE_INT) !== TopGestorControlledSimulationService::CUSTOMER_ID) {
            return ['status'=>403, 'body'=>['code'=>'CUSTOMER_NOT_ALLOWED']];
        }

        try {
            $prepared = ($this->simulate)(TopGestorControlledSimulationService::CUSTOMER_ID);
            $result = is_array($prepared['result'] ?? null) ? $prepared['result'] : [];
            $results = is_array($result['results'] ?? null) ? $result['results'] : [];
            $conflicts = count(array_filter(
                $results,
                static fn (mixed $row): bool => is_array($row) && ($row['status'] ?? null) === 'conflito',
            ));
            $status = (string)($result['status'] ?? 'falha');
            if ($status === 'conflito' && $conflicts === 0) $conflicts = 1;
            return ['status'=>$status === 'falha' ? 503 : 200, 'body'=>[
                'status'=>$status,
                'code'=>isset($result['code']) && is_string($result['code']) ? $result['code'] : null,
                'matched_count'=>(int)($result['matched_count'] ?? 0),
                'conflicts'=>$conflicts,
                'writes_executed'=>0,
            ]];
        } catch (Throwable) {
            return ['status'=>503, 'body'=>[
                'status'=>'falha',
                'code'=>'PILOT_SIMULATION_FAILED',
                'matched_count'=>0,
                'conflicts'=>0,
                'writes_executed'=>0,
            ]];
        }
    }

    /** @param array<string,string> $headers */
    private function authorized(array $headers): bool
    {
        $authorization = null;
        foreach ($headers as $name=>$value) {
            if (strcasecmp($name, 'Authorization') === 0) {
                $authorization = $value;
                break;
            }
        }
        return is_string($authorization)
            && preg_match('/\ABearer ([^\s]+)\z/', $authorization, $matches) === 1
            && hash_equals($this->secret, $matches[1]);
    }
}
