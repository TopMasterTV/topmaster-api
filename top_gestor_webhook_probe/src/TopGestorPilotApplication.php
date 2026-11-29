<?php

declare(strict_types=1);

final class TopGestorControlledPilotApplicationService
{
    public const CUSTOMER_ID = 143502;
    public const CLIENT_ID = 470;
    public const SYSTEM_ID = 753;
    public const OBSERVED_EXPIRATION = '2026-11-30';
    public const CONFIRMED_EXPIRATION = '2026-12-28';

    private readonly Closure $recover;

    public function __construct(
        private readonly TopGestorProbeApiClient $apiClient,
        callable $recover,
        private readonly string $eventKeySecret,
    ) {
        if (strlen($eventKeySecret) < 32) {
            throw new InvalidArgumentException('EVENT_KEY_INVALID');
        }
        $this->recover = Closure::fromCallable($recover);
    }

    /** @return array<string,mixed> */
    public function apply(): array
    {
        $response = $this->apiClient->fetchCustomer((string)self::CUSTOMER_ID);
        $customer = isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;
        $restId = filter_var($customer['id'] ?? $customer['customer_id'] ?? null, FILTER_VALIDATE_INT);
        $expiration = $customer['data_de_vencimento'] ?? null;
        $username = $customer['usuario'] ?? null;
        $password = $customer['password'] ?? $customer['senha'] ?? null;
        if ($restId !== self::CUSTOMER_ID || $expiration !== self::CONFIRMED_EXPIRATION
            || !is_string($username) || $username === '' || !is_string($password) || $password === '') {
            throw new RuntimeException('REST_CONFIRMATION_INVALID');
        }

        $eventKey = TopGestorControlledSimulationService::eventKey(
            self::CUSTOMER_ID,
            self::CONFIRMED_EXPIRATION,
            $this->eventKeySecret,
        );
        $result = ($this->recover)($eventKey, $customer);
        $status = is_string($result['status'] ?? null) ? $result['status'] : 'falha';
        $code = is_string($result['code'] ?? null) ? $result['code'] : null;
        $writes = is_int($result['writes_executed'] ?? null) ? $result['writes_executed'] : 0;
        if ($writes < 0 || $writes > 1 || ($status === 'aplicado' && $writes !== 1)
            || ($status !== 'aplicado' && $writes !== 0)) {
            throw new RuntimeException('PILOT_WRITE_GUARD_FAILED');
        }

        return [
            'status'=>$status,
            'code'=>$code,
            'customer_id'=>self::CUSTOMER_ID,
            'client_id'=>self::CLIENT_ID,
            'system_id'=>self::SYSTEM_ID,
            'writes_executed'=>$writes,
        ];
    }
}

final class TopGestorPilotApplicationEndpoint
{
    public const PATH = '/internal/topgestor-pilot-apply';

    private readonly Closure $apply;

    public function __construct(private readonly string $secret, callable $apply)
    {
        if (strlen($secret) < 32 || preg_match('/\s/', $secret) === 1) {
            throw new InvalidArgumentException('PILOT_APPLICATION_CONFIGURATION_INVALID');
        }
        $this->apply = Closure::fromCallable($apply);
    }

    /** @param array<string,string> $headers @return array{status:int,body:array<string,mixed>} */
    public function handle(
        string $method,
        string $path,
        array $headers,
        string $rawBody,
        string $applicationMode,
        string $persistenceMode = TopGestorPostgresProcessor::MODE_SIMULATE,
    ): array
    {
        if (strtoupper($method) !== 'POST' || $path !== self::PATH) {
            return ['status'=>404, 'body'=>['code'=>'NOT_FOUND']];
        }
        if (!$this->authorized($headers)) {
            return ['status'=>401, 'body'=>['code'=>'AUTHENTICATION_FAILED']];
        }
        if ($applicationMode !== 'write') {
            return ['status'=>409, 'body'=>['code'=>'WRITE_MODE_REQUIRED', 'writes_executed'=>0]];
        }
        if ($persistenceMode !== TopGestorPostgresProcessor::MODE_SIMULATE) {
            return ['status'=>409, 'body'=>['code'=>'PERSISTENCE_MODE_MUST_REMAIN_SIMULATE', 'writes_executed'=>0]];
        }

        try {
            $payload = json_decode($rawBody, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $payload = null;
        }
        if (!$payload instanceof stdClass || get_object_vars($payload) !== []) {
            return ['status'=>403, 'body'=>['code'=>'SCOPE_NOT_ALLOWED', 'writes_executed'=>0]];
        }

        try {
            $result = ($this->apply)();
            $status = is_string($result['status'] ?? null) ? $result['status'] : 'falha';
            $code = is_string($result['code'] ?? null) ? $result['code'] : null;
            $writes = is_int($result['writes_executed'] ?? null) ? $result['writes_executed'] : 0;
            if ($status === 'aplicado' && $writes === 1) {
                return ['status'=>200, 'body'=>$this->body('aplicado', null, 1)];
            }
            if ($writes !== 0) {
                throw new RuntimeException('PILOT_WRITE_GUARD_FAILED');
            }
            $safeCode = is_string($code) && preg_match('/\A[A-Z0-9_]{1,64}\z/', $code) === 1
                ? $code : 'PILOT_APPLICATION_FAILED';
            $httpStatus = $status === 'conflito' || $safeCode === 'RECOVERY_CONFLICT' ? 409 : 503;
            return ['status'=>$httpStatus, 'body'=>$this->body($status, $safeCode, 0)];
        } catch (Throwable) {
            return ['status'=>503, 'body'=>$this->body('falha', 'PILOT_APPLICATION_FAILED', 0)];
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

    /** @return array<string,mixed> */
    private function body(string $status, ?string $code, int $writes): array
    {
        return [
            'status'=>$status,
            'code'=>$code,
            'customer_id'=>TopGestorControlledPilotApplicationService::CUSTOMER_ID,
            'client_id'=>TopGestorControlledPilotApplicationService::CLIENT_ID,
            'system_id'=>TopGestorControlledPilotApplicationService::SYSTEM_ID,
            'writes_executed'=>$writes,
        ];
    }
}
