<?php

declare(strict_types=1);

final class TopGestorAdditionalSyncWorker
{
    private const MAX_ATTEMPTS = 3;
    private const TRANSIENT_FAILURES = [
        'TIMEOUT_PROVEDOR', 'ERRO_TRANSPORTE_PROVEDOR',
        'HTTP_PROVEDOR', 'PROVEDOR_INDISPONIVEL', 'UPDATER_EXCEPTION',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AtualizacaoAutomaticaSistemaUpdater $updater,
        private readonly string $credentialHmacKey,
        private readonly ?TopGestorAdditionalSyncScope $scope = null,
    ) {
        if (strlen($this->credentialHmacKey) < 32) {
            throw new InvalidArgumentException('CREDENTIAL_HMAC_KEY_INVALID');
        }
    }

    public function run(int $limit = 10): array
    {
        if ($limit < 1 || $limit > 50) throw new InvalidArgumentException('WORKER_LIMIT_INVALID');
        $processed = $completed = $failed = $retried = 0;
        while ($processed < $limit) {
            $job = $this->claim();
            if ($job === null) break;
            $processed++;
            try {
                $result = $this->process($job);
            } catch (Throwable) {
                $result = $this->finishFailure($job, 'WORKER_JOB_EXCEPTION', false);
            }
            $completed += $result === 'concluido' ? 1 : 0;
            $failed += $result === 'falhou' ? 1 : 0;
            $retried += $result === 'pendente' ? 1 : 0;
        }
        return compact('processed', 'completed', 'failed', 'retried');
    }

    private function claim(): ?array
    {
        $this->pdo->beginTransaction();
        try {
            [$scopeSql, $scopeParameters] = $this->scopePredicate();
            $reset = $this->pdo->prepare(<<<SQL
                UPDATE public.topgestor_sincronizacoes_adicionais
                SET status = 'pendente', bloqueado_em = NULL,
                    disponivel_em = clock_timestamp(), atualizado_em = clock_timestamp(),
                    codigo_falha = 'WORKER_LEASE_EXPIRED'
                WHERE status = 'executando'
                  AND bloqueado_em < clock_timestamp() - INTERVAL '5 minutes'
                  {$scopeSql}
                SQL);
            $reset->execute($scopeParameters);
            $select = $this->pdo->prepare(<<<SQL
                SELECT *
                FROM public.topgestor_sincronizacoes_adicionais
                WHERE status = 'pendente' AND disponivel_em <= clock_timestamp()
                  {$scopeSql}
                ORDER BY disponivel_em, id
                FOR UPDATE SKIP LOCKED
                LIMIT 1
                SQL);
            $select->execute($scopeParameters);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                $this->pdo->commit();
                return null;
            }
            $statement = $this->pdo->prepare(<<<'SQL'
                UPDATE public.topgestor_sincronizacoes_adicionais
                SET status='executando', bloqueado_em=clock_timestamp(),
                    iniciado_em=COALESCE(iniciado_em,clock_timestamp()),
                    atualizado_em=clock_timestamp(), codigo_falha=NULL
                WHERE id=:id
                SQL);
            $statement->execute(['id'=>(int)$row['id']]);
            $this->pdo->commit();
            return $row;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function process(array $job): string
    {
        if ($this->scope !== null && !$this->scope->allows(
            (int)$job['topgestor_customer_id'],
            (int)$job['cliente_id'],
        )) return $this->finishFailure($job, 'WORKER_SCOPE_REJECTED', false);
        $system = $this->loadSystem((int)$job['sistema_id']);
        if ($system === null) return $this->finishFailure($job, 'SYSTEM_NOT_FOUND', false);
        if ((int)$system['cliente_id'] !== (int)$job['cliente_id']) {
            return $this->finishFailure($job, 'SYSTEM_CLIENT_BINDING_CHANGED', false);
        }
        $binding = hash_hmac(
            'sha256',
            (string)$system['usuario']."\0".(string)$system['senha'],
            $this->credentialHmacKey,
        );
        if (!hash_equals((string)$job['access_hmac'], $binding)) {
            return $this->finishFailure($job, 'CREDENTIAL_BINDING_CHANGED', false);
        }

        $host = $this->providerHost($system);
        if ($host === null) return $this->finishFailure($job, 'PROVIDER_HOST_INVALID', false);
        if (!$this->tryProviderLock($host)) return $this->releaseForProviderContention($job);
        try {
            if (!$this->reserveProviderSlot((int)$job['id'], $host)) {
                return $this->releaseForProviderInterval($job);
            }
            $attempt = $this->incrementAttempt((int)$job['id']);
            $baseline = SistemaVencimentoPersistencia::capturar($this->pdo, (int)$system['sistema_id']);
            if ($baseline === null) return $this->finishFailure($job, 'SYSTEM_NOT_FOUND', false);
            $system['baseline_versao'] = $baseline['versao'];
            $system['vencimento_anterior'] = $baseline['vencimento'];
            try {
                $providerResult = $this->updater->atualizar($system);
            } catch (Throwable) {
                $providerResult = ['status'=>'falha', 'codigo_falha'=>'UPDATER_EXCEPTION'];
            }
            if (($providerResult['status'] ?? 'falha') === 'falha') {
                $code = (string)($providerResult['codigo_falha'] ?? 'PROVIDER_UPDATE_FAILED');
                $transient = in_array($code, self::TRANSIENT_FAILURES, true) && $attempt < self::MAX_ATTEMPTS;
                return $this->finishFailure(
                    array_replace($job, ['tentativas'=>$attempt]),
                    $code,
                    $transient,
                );
            }
            return $this->persistSuccess($job, $baseline, $providerResult);
        } finally {
            $this->unlockProvider($host);
        }
    }

    private function persistSuccess(array $job, array $baseline, array $providerResult): string
    {
        $this->pdo->beginTransaction();
        try {
            $application = SistemaVencimentoPersistencia::aplicarEmTransacao(
                $this->pdo,
                $baseline,
                [
                    'status'=>$providerResult['status_sistema'] ?? null,
                    'exp_date'=>$providerResult['exp_date'] ?? null,
                    'vencimento'=>$providerResult['vencimento_novo'] ?? null,
                ],
                'automatic',
            );
            if (($application['status'] ?? '') !== 'atualizado') {
                $this->pdo->rollBack();
                return $this->finishFailure($job, 'CONCURRENT_UPDATE', false);
            }
            $statement = $this->pdo->prepare(<<<'SQL'
                UPDATE public.topgestor_sincronizacoes_adicionais
                SET status='concluido', finalizado_em=clock_timestamp(),
                    bloqueado_em=NULL, atualizado_em=clock_timestamp(),
                    vencimento_anterior=:old, vencimento_novo=:new,
                    versao_anterior=:old_version, versao_resultante=:new_version,
                    codigo_falha=NULL
                WHERE id=:id
                SQL);
            $this->bindNullable($statement, ':old', $baseline['vencimento'], PDO::PARAM_STR);
            $this->bindNullable($statement, ':new', $providerResult['vencimento_novo'] ?? null, PDO::PARAM_STR);
            $statement->bindValue(':old_version', (int)$baseline['versao'], PDO::PARAM_INT);
            $statement->bindValue(':new_version', (int)$application['versao_resultante'], PDO::PARAM_INT);
            $statement->bindValue(':id', (int)$job['id'], PDO::PARAM_INT);
            $statement->execute();
            $this->pdo->commit();
            return 'concluido';
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            return $this->finishFailure($job, 'PERSISTENCE_EXCEPTION', false);
        }
    }

    private function finishFailure(array $job, string $code, bool $retry): string
    {
        $attempts = (int)($job['tentativas'] ?? 0);
        $status = $retry ? 'pendente' : 'falhou';
        $delay = match ($attempts) { 1 => '1 minute', 2 => '5 minutes', default => '15 minutes' };
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE public.topgestor_sincronizacoes_adicionais
            SET status=:status, bloqueado_em=NULL, atualizado_em=clock_timestamp(),
                finalizado_em=CASE WHEN :status2='falhou' THEN clock_timestamp() ELSE NULL END,
                disponivel_em=CASE WHEN :status3='pendente'
                    THEN clock_timestamp() + CAST(:delay AS interval) ELSE disponivel_em END,
                codigo_falha=:code
            WHERE id=:id
            SQL);
        $statement->execute([
            'status'=>$status, 'status2'=>$status, 'status3'=>$status,
            'delay'=>$delay, 'code'=>$code, 'id'=>(int)$job['id'],
        ]);
        return $status;
    }

    private function releaseForProviderContention(array $job): string
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE public.topgestor_sincronizacoes_adicionais
            SET status='pendente', bloqueado_em=NULL,
                disponivel_em=clock_timestamp()+INTERVAL '30 seconds',
                atualizado_em=clock_timestamp(), codigo_falha='PROVIDER_CONCURRENCY_LIMIT'
            WHERE id=:id
            SQL);
        $statement->execute(['id'=>(int)$job['id']]);
        return 'pendente';
    }

    private function releaseForProviderInterval(array $job): string
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE public.topgestor_sincronizacoes_adicionais
            SET status='pendente', bloqueado_em=NULL,
                disponivel_em=clock_timestamp()+INTERVAL '5 seconds',
                atualizado_em=clock_timestamp(), codigo_falha='PROVIDER_MINIMUM_INTERVAL'
            WHERE id=:id
            SQL);
        $statement->execute(['id'=>(int)$job['id']]);
        return 'pendente';
    }

    private function reserveProviderSlot(int $jobId, string $host): bool
    {
        $providerHmac = hash_hmac('sha256', $host, $this->credentialHmacKey);
        $statement = $this->pdo->prepare(<<<'SQL'
            SELECT NOT EXISTS (
                SELECT 1
                FROM public.topgestor_sincronizacoes_adicionais
                WHERE provider_hmac=:provider
                  AND consulta_iniciada_em > clock_timestamp()-INTERVAL '5 seconds'
                  AND id<>:id
            )
            SQL);
        $statement->execute(['provider'=>$providerHmac, 'id'=>$jobId]);
        if (!in_array($statement->fetchColumn(), [true, 1, '1', 't'], true)) return false;

        $update = $this->pdo->prepare(<<<'SQL'
            UPDATE public.topgestor_sincronizacoes_adicionais
            SET provider_hmac=:provider, consulta_iniciada_em=clock_timestamp(),
                atualizado_em=clock_timestamp()
            WHERE id=:id
            SQL);
        $update->execute(['provider'=>$providerHmac, 'id'=>$jobId]);
        return true;
    }

    private function loadSystem(int $id): ?array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            SELECT s.id AS sistema_id, s.cliente_id, s.usuario, s.senha,
                   s.url, s.m3u_url, s.vencimento::text AS vencimento_anterior
            FROM public.sistemas AS s
            WHERE s.id=:id
            SQL);
        $statement->execute(['id'=>$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function incrementAttempt(int $id): int
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE public.topgestor_sincronizacoes_adicionais
            SET tentativas=tentativas+1, atualizado_em=clock_timestamp()
            WHERE id=:id AND tentativas<3
            RETURNING tentativas
            SQL);
        $statement->execute(['id'=>$id]);
        $attempt = $statement->fetchColumn();
        if ($attempt === false) throw new RuntimeException('WORKER_ATTEMPTS_EXHAUSTED');
        return (int)$attempt;
    }

    private function providerHost(array $system): ?string
    {
        foreach ([$system['url'] ?? null, $system['m3u_url'] ?? null] as $url) {
            if (!is_string($url) || trim($url) === '') continue;
            $candidate = str_contains($url, '://') ? $url : 'http://'.$url;
            $host = parse_url($candidate, PHP_URL_HOST);
            if (is_string($host) && $host !== '') return strtolower($host);
        }
        return null;
    }

    private function tryProviderLock(string $host): bool
    {
        $statement = $this->pdo->prepare('SELECT pg_try_advisory_lock(hashtextextended(:host, 0))');
        $statement->execute(['host'=>'topgestor-additional:'.$host]);
        return in_array($statement->fetchColumn(), [true, 1, '1', 't'], true);
    }

    private function unlockProvider(string $host): void
    {
        $statement = $this->pdo->prepare('SELECT pg_advisory_unlock(hashtextextended(:host, 0))');
        $statement->execute(['host'=>'topgestor-additional:'.$host]);
    }

    private function bindNullable(PDOStatement $statement, string $name, mixed $value, int $type): void
    {
        $statement->bindValue($name, $value, $value === null ? PDO::PARAM_NULL : $type);
    }

    /** @return array{0:string,1:array<string,int>} */
    private function scopePredicate(): array
    {
        if ($this->scope === null) return ['', []];
        $clauses = [];
        $parameters = [];
        foreach ($this->scope->pairs() as $index=>$pair) {
            $clauses[] = "(topgestor_customer_id=:scope_external_{$index} AND cliente_id=:scope_local_{$index})";
            $parameters["scope_external_{$index}"] = $pair['external_customer_id'];
            $parameters["scope_local_{$index}"] = $pair['local_client_id'];
        }
        return [' AND ('.implode(' OR ', $clauses).')', $parameters];
    }
}
