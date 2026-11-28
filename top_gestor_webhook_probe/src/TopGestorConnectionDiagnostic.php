<?php

declare(strict_types=1);

final class TopGestorPostgresConnectionCheck
{
    public const READ_ONLY_SQL = <<<'SQL'
SELECT
    current_database() = 'topmaster_db'
    AND to_regclass('public.topmaster_sistema_vencimento_versoes') IS NOT NULL
    AND to_regclass('public.topgestor_webhook_eventos') IS NOT NULL
    AND to_regclass('public.topgestor_webhook_resultados') IS NOT NULL
SQL;

    public static function run(string $databaseUrl): bool
    {
        $pdo = TopGestorRestrictedPdoFactory::connect($databaseUrl);
        $value = $pdo->query(self::READ_ONLY_SQL)->fetchColumn();
        return in_array($value, [true, 1, '1', 't'], true);
    }
}

final class TopGestorConnectionDiagnostic
{
    public const PATH = '/internal/postgres-connection-diagnostic';

    private readonly Closure $check;

    public function __construct(private readonly string $secret, callable $check)
    {
        if (strlen($secret) < 32 || preg_match('/\s/', $secret) === 1) {
            throw new InvalidArgumentException('DIAGNOSTIC_CONFIGURATION_INVALID');
        }
        $this->check = Closure::fromCallable($check);
    }

    /** @param array<string,string> $headers @return array{status:int,code:string} */
    public function handle(string $method, string $path, array $headers): array
    {
        if (strtoupper($method) !== 'GET' || $path !== self::PATH) {
            return ['status'=>404, 'code'=>'NOT_FOUND'];
        }

        $authorization = null;
        foreach ($headers as $name=>$value) {
            if (strcasecmp($name, 'Authorization') === 0) {
                $authorization = $value;
                break;
            }
        }
        if (!is_string($authorization)
            || preg_match('/\ABearer ([^\s]+)\z/', $authorization, $matches) !== 1
            || !hash_equals($this->secret, $matches[1])) {
            return ['status'=>401, 'code'=>'AUTHENTICATION_FAILED'];
        }

        try {
            return ($this->check)()
                ? ['status'=>200, 'code'=>'CONNECTION_OK']
                : ['status'=>503, 'code'=>'DATABASE_VALIDATION_FAILED'];
        } catch (Throwable) {
            return ['status'=>503, 'code'=>'CONNECTION_FAILED'];
        }
    }
}
