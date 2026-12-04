<?php

declare(strict_types=1);

interface TopGestorExactSystemQuery
{
    /**
     * The implementation must use exact equality for both values and must not
     * scope the search by customer, reseller, provider or customer name. Each
     * row must carry a baseline_token that binds the row version, expiration
     * and exact credential pair without exposing the credentials in results.
     *
     * @return list<array<string, mixed>>
     */
    public function findByExactCredentials(string $usuario, string $senha): array;
}

interface TopGestorRenewalEventControl
{
    /**
     * Atomically reserves an already authenticated and REST-confirmed event.
     * Expected states are reserved, duplicate and stale.
     *
     * @param array<string, mixed> $event
     * @return array{state:string}
     */
    public function reserveConfirmedEvent(array $event): array;

    /** @param array<string, mixed> $plan */
    public function recordSimulation(string $eventKey, array $plan): void;

    /** @return array<string, mixed>|null */
    public function loadConfirmedPlan(string $eventKey): ?array;
}

interface TopGestorWebhookPersistenceProcessor
{
    /** @return array<string,mixed> */
    public function process(array $mainCustomer, array $eventContext, string $mode = 'simulate'): array;
}

final class TopGestorPostgresProcessor implements TopGestorWebhookPersistenceProcessor
{
    public const MODE_SIMULATE = 'simulate';

    public function __construct(
        private readonly TopGestorExactSystemQuery $query,
        private readonly TopGestorRenewalEventControl $events,
    ) {}

    /**
     * @param array<string, mixed> $mainCustomer REST main customer object only
     * @param array<string, mixed> $eventContext Sanitized, authenticated event metadata
     * @return array<string, mixed>
     */
    public function process(
        array $mainCustomer,
        array $eventContext,
        string $mode = self::MODE_SIMULATE,
    ): array {
        if ($mode !== self::MODE_SIMULATE) {
            return $this->failure('WRITE_MODE_NOT_IMPLEMENTED');
        }

        $credentials = $this->credentials($mainCustomer);
        if ($credentials === null) return $this->failure('MAIN_CREDENTIALS_INVALID');
        $targetExpiration = $this->validDate($mainCustomer['data_de_vencimento'] ?? null);
        if ($targetExpiration === null) return $this->failure('MAIN_EXPIRATION_INVALID');

        $context = $this->eventContext($eventContext);
        if ($context === null) return $this->failure('EVENT_CONTEXT_INVALID');

        $reservation = $this->events->reserveConfirmedEvent([
            'event_key'=>$context['event_key'],
            'source_sequence'=>$context['source_sequence'],
            'occurred_at'=>$context['occurred_at'],
            'target_expiration'=>$targetExpiration,
            'mode'=>self::MODE_SIMULATE,
        ]);
        $reservationState = $reservation['state'] ?? '';
        if ($reservationState === 'duplicate') return $this->conflict('EVENT_DUPLICATE');
        if ($reservationState === 'stale') return $this->conflict('EVENT_STALE');
        if ($reservationState !== 'reserved') return $this->failure('EVENT_RESERVATION_FAILED');

        try {
            $systems = $this->query->findByExactCredentials($credentials['usuario'], $credentials['senha']);
            $results = [];
            foreach ($systems as $system) {
                $results[] = $this->simulateSystem(
                    $system,
                    $targetExpiration,
                    $context['source_sequence'],
                    $context['occurred_at'],
                );
            }
            $status = $results === [] ? 'sem_correspondencia' : 'simulado';
            $plan = [
                'status'=>$status,
                'mode'=>self::MODE_SIMULATE,
                'target_expiration'=>$targetExpiration,
                'matched_count'=>count($results),
                'results'=>$results,
                'writes_executed'=>0,
            ];
            $this->events->recordSimulation($context['event_key'], $plan);
            return $plan;
        } catch (Throwable) {
            return $this->failure('SIMULATION_FAILED');
        }
    }

    /**
     * Loads the sanitized plan of a previously confirmed event. A future
     * writer must revalidate each baseline token, exact credential binding and
     * source precedence before applying it; this method performs no write.
     *
     * @return array<string, mixed>
     */
    public function prepareControlledApplication(string $eventKey): array
    {
        if (!$this->validEventKey($eventKey)) return $this->failure('EVENT_KEY_INVALID');
        $plan = $this->events->loadConfirmedPlan($eventKey);
        if ($plan === null) return $this->failure('CONFIRMED_EVENT_NOT_FOUND');
        return ['status'=>'simulado','ready_for_controlled_application'=>true,'plan'=>$plan,'writes_executed'=>0];
    }

    /** @return array{usuario:string,senha:string}|null */
    private function credentials(array $customer): ?array
    {
        $usuario = $this->filledString($customer['usuario'] ?? null);
        $password = $this->filledString($customer['password'] ?? null);
        $senha = $this->filledString($customer['senha'] ?? null);
        if ($usuario === null || ($password === null && $senha === null)) return null;
        if ($password !== null && $senha !== null && !hash_equals($password, $senha)) return null;
        return ['usuario'=>$usuario,'senha'=>$password ?? $senha];
    }

    /** @return array{event_key:string,source_sequence:int,occurred_at:string}|null */
    private function eventContext(array $context): ?array
    {
        $eventKey = $context['event_key'] ?? null;
        $sequence = filter_var($context['source_sequence'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $occurredAt = $context['occurred_at'] ?? null;
        if (!is_string($eventKey) || !$this->validEventKey($eventKey) || $sequence === false || !is_string($occurredAt)) return null;
        if (!$this->validTimestamp($occurredAt)) return null;
        return ['event_key'=>$eventKey,'source_sequence'=>(int)$sequence,'occurred_at'=>$occurredAt];
    }

    /** @param array<string, mixed> $system @return array<string, mixed> */
    private function simulateSystem(array $system, string $target, int $sourceSequence, string $occurredAt): array
    {
        $systemId = $this->positiveId($system['sistema_id'] ?? null);
        $customerId = $this->positiveId($system['cliente_id'] ?? null);
        $baseline = $this->validDate($system['vencimento'] ?? null, true);
        $baselineToken = $system['baseline_token'] ?? null;
        if ($systemId === null || $customerId === null || $baselineToken === null || !is_string($baselineToken) || trim($baselineToken) === '') {
            return ['status'=>'falha','code'=>'SYSTEM_BASELINE_INVALID'];
        }

        $result = [
            'sistema_id'=>$systemId,
            'cliente_id'=>$customerId,
            'baseline_expiration'=>$baseline,
            'baseline_token'=>$baselineToken,
            'target_expiration'=>$target,
        ];
        $lastSequence = $this->positiveId($system['last_topgestor_sequence'] ?? null);
        if ($lastSequence !== null && $lastSequence > $sourceSequence) {
            return $result + ['status'=>'conflito','code'=>'NEWER_TOPGESTOR_EVENT_PRECEDES'];
        }

        $changedAt = $system['changed_at'] ?? null;
        $changeSource = $system['change_source'] ?? null;
        if (is_string($changedAt) && $this->validTimestamp($changedAt)
            && new DateTimeImmutable($changedAt) > new DateTimeImmutable($occurredAt)
            && in_array($changeSource, ['manual','automatic'], true)) {
            return $result + ['status'=>'conflito','code'=>'LATER_LOCAL_CHANGE_PRECEDES'];
        }
        if ($baseline === $target) return $result + ['status'=>'sem_alteracao'];
        if ($baseline !== null && $baseline > $target) return $result + ['status'=>'preservado_mais_recente'];
        return $result + ['status'=>'simulado'];
    }

    private function filledString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private function positiveId(mixed $value): ?int
    {
        $validated = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        return $validated === false ? null : (int)$validated;
    }

    private function validDate(mixed $value, bool $nullable = false): ?string
    {
        if ($nullable && $value === null) return null;
        if (!is_string($value)) return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) return null;
        return $date->format('Y-m-d') === $value ? $value : null;
    }

    private function validTimestamp(string $value): bool
    {
        try { new DateTimeImmutable($value); return preg_match('/T/', $value) === 1; }
        catch (Throwable) { return false; }
    }

    private function validEventKey(string $value): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }

    /** @return array{status:string,code:string,writes_executed:int} */
    private function failure(string $code): array
    {
        return ['status'=>'falha','code'=>$code,'writes_executed'=>0];
    }

    /** @return array{status:string,code:string,writes_executed:int} */
    private function conflict(string $code): array
    {
        return ['status'=>'conflito','code'=>$code,'writes_executed'=>0];
    }
}

final class TopGestorRestrictedPdoFactory
{
    public static function connect(string $databaseUrl): PDO
    {
        $parts = parse_url($databaseUrl);
        if (!is_array($parts) || !in_array(($parts['scheme'] ?? ''), ['postgres','postgresql'], true)) throw new InvalidArgumentException('DATABASE_URL_INVALID');
        foreach (['host','path','user','pass'] as $required) if (!isset($parts[$required]) || $parts[$required] === '') throw new InvalidArgumentException('DATABASE_URL_INVALID');
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=require', $parts['host'], (int)($parts['port'] ?? 5432), ltrim((string)$parts['path'],'/'));
        $pdo = new PDO($dsn, rawurldecode((string)$parts['user']), rawurldecode((string)$parts['pass']), [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES=>false,
        ]);
        $pdo->exec('SET search_path TO pg_catalog, public');
        return $pdo;
    }
}

final class TopGestorPdoWebhookProcessor implements TopGestorWebhookPersistenceProcessor
{
    private const ACCEPTED_EVENTS = ['customer.renewed','renewal.panel_succeeded'];
    /** @param array<string,mixed> $pilot */
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $credentialHmacKey,
        private readonly array $pilot = [],
        private readonly bool $globalAutomationEnabled = false,
    ) {
        if (strlen($credentialHmacKey) < 32) throw new InvalidArgumentException('CREDENTIAL_HMAC_KEY_INVALID');
    }

    public function process(array $mainCustomer, array $eventContext, string $mode = 'simulate'): array
    {
        if (!in_array($mode, ['simulate','write'], true)) return $this->failure('PERSISTENCE_MODE_INVALID');
        $credentials = $this->credentials($mainCustomer);
        $expiration = $this->date($mainCustomer['data_de_vencimento'] ?? null);
        $deliveryHmac = $eventContext['event_key'] ?? null;
        $eventType = $eventContext['event_type'] ?? 'customer.renewed';
        $customerId = filter_var($eventContext['customer_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($credentials === null || $expiration === null || !is_string($deliveryHmac)
            || preg_match('/\A[a-f0-9]{64}\z/', $deliveryHmac) !== 1 || $customerId === false
            || !is_string($eventType) || !in_array($eventType,self::ACCEPTED_EVENTS,true)) return $this->failure('PERSISTENCE_INPUT_INVALID');
        $globalReconciliation = $this->globalAutomationEnabled
            && ($eventContext['reconcile_current_rest'] ?? false) === true;
        $restConfirmation = $eventContext['rest_confirmation'] ?? null;
        if ($mode === 'write' && !$globalReconciliation && !$this->pilotIsComplete($expiration)) {
            return $this->failure('WRITE_PILOT_NOT_AUTHORIZED');
        }
        if ($mode === 'write' && $globalReconciliation && !is_callable($restConfirmation)) {
            return $this->failure('GLOBAL_REST_CONFIRMATION_REQUIRED');
        }
        $credentialHmac = hash_hmac('sha256', $credentials['usuario']."\0".$credentials['senha'], $this->credentialHmacKey);
        $occurredAt = is_string($eventContext['occurred_at'] ?? null) ? $eventContext['occurred_at'] : null;
        $trustedOrder = ($eventContext['ordering_trusted'] ?? false) === true && $occurredAt !== null;

        $stage = 'begin_transaction';
        try {
            $this->pdo->beginTransaction();
            if ($mode === 'write' && $globalReconciliation) {
                $stage = 'lock_global_credential';
                $this->lockGlobalCredential($credentialHmac);
                $stage = 'confirm_current_rest';
                $confirmed = $this->confirmedRestCustomer($restConfirmation,(int)$customerId,$credentialHmac);
                if ($confirmed === null) throw new RuntimeException('GLOBAL_REST_CONFIRMATION_INVALID');
                $credentials = $confirmed['credentials'];
                $expiration = $confirmed['expiration'];
            }
            $stage = 'reserve_event';
            $eventId = $this->reserveEvent($deliveryHmac,$credentialHmac,$eventType,(int)$customerId,$expiration,$occurredAt,$trustedOrder,$mode);
            if ($eventId === null) { $this->pdo->rollBack(); return ['status'=>'conflito','code'=>'EVENT_DUPLICATE','writes_executed'=>0]; }
            $stage = 'order_check';
            if (!$globalReconciliation && !$this->orderAccepted($eventId,$credentialHmac,$occurredAt,$trustedOrder)) {
                $stage = 'finish_unproven_order';
                $this->finishEvent($eventId,'conflito',0,0,1,'EVENT_ORDER_UNPROVEN');
                $stage = 'commit_unproven_order';
                $this->pdo->commit(); return ['status'=>'conflito','code'=>'EVENT_ORDER_UNPROVEN','writes_executed'=>0];
            }
            $stage = 'matching_systems';
            $systems = $this->matchingSystems($credentials['usuario'],$credentials['senha']);
            $results=[];$writes=0;$conflicts=0;
            if ($mode==='write') {
                $stage = 'set_write_origin';
                $this->pdo->exec("SET LOCAL topmaster.vencimento_origem = 'topgestor'");
            }
            if ($mode === 'write' && $globalReconciliation) {
                $stage = 'prepare_global_reconciliation';
                [$globalResults,$globalBlocked] = $this->prepareGlobalReconciliation(
                    $systems,$credentialHmac,$eventId,$expiration
                );
                if (!$globalBlocked) {
                    foreach ($systems as $index=>$system) {
                        if ($globalResults[$index]['resultado'] !== 'simulado') continue;
                        $stage = 'apply_global_system';
                        $globalResults[$index] = $this->applyGlobal(
                            $system,$credentials,$expiration,(int)$globalResults[$index]['expected_version']
                        );
                        if ($globalResults[$index]['resultado'] !== 'atualizado') {
                            throw new RuntimeException('GLOBAL_CONDITIONAL_UPDATE_CONFLICT');
                        }
                        $writes++;
                    }
                    if ($writes > 0) {
                        $stage = 'recalculate_customer_status';
                        $this->recalculateCustomerStatus($systems,$globalResults);
                    }
                }
                foreach ($systems as $index=>$system) {
                    $result=$globalResults[$index];
                    if ($result['resultado']==='conflito') $conflicts++;
                    $stage = 'insert_result';
                    $this->insertResult($eventId,$system,$expiration,$result);
                    $results[]=['sistema_id'=>(int)$system['sistema_id'],'cliente_id'=>(int)$system['cliente_id'],'status'=>$result['resultado']];
                }
            } else foreach ($systems as $system) {
                $result=$this->classify($system,$expiration);
                if ($mode==='write' && (int)$system['sistema_id']===(int)($this->pilot['sistema_id'] ?? 0)) {
                    $stage = 'apply_pilot';
                    $result=$this->applyPilot($system,$credentials,$expiration);
                    if ($result['resultado']==='atualizado') $writes++; else if ($result['resultado']==='conflito') $conflicts++;
                }
                $stage = 'insert_result';
                $this->insertResult($eventId,$system,$expiration,$result);
                $results[]=['sistema_id'=>(int)$system['sistema_id'],'cliente_id'=>(int)$system['cliente_id'],'status'=>$result['resultado']];
            }
            if ($mode === 'write' && !$globalReconciliation && $writes > 0) {
                $stage = 'recalculate_pilot_customer';
                $this->recalculateCustomerIds(array_values(array_unique(array_map(
                    static fn(array $result): int => (int)$result['cliente_id'],
                    array_filter($results, static fn(array $result): bool => $result['status'] === 'atualizado')
                ))));
            }
            $globalPending = $globalReconciliation && $mode === 'write' && $systems !== [] && $writes === 0
                && $conflicts === 0 && array_filter($results, static fn(array $r): bool => $r['status'] === 'simulado') !== [];
            $status=$systems===[]?'sem_correspondencia':($mode==='simulate'||$globalPending?'simulado':($conflicts>0?'conflito':'aplicado'));
            $stage = 'finish_event';
            $this->finishEvent($eventId,$status,count($systems),$writes,$conflicts,null);
            $stage = 'commit';
            $this->pdo->commit();
            return ['status'=>$status,'matched_count'=>count($systems),'results'=>$results,'writes_executed'=>$writes];
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            return $this->transactionFailure('PERSISTENCE_TRANSACTION_FAILED',$stage,$exception);
        }
    }

    /** Reuses a persisted simulation after a fresh read-only REST confirmation. @return array<string,mixed> */
    public function recoverConfirmedSimulation(string $deliveryHmac, array $mainCustomer): array
    {
        $credentials=$this->credentials($mainCustomer);$expiration=$this->date($mainCustomer['data_de_vencimento']??null);
        if ($credentials===null||$expiration===null||preg_match('/\A[a-f0-9]{64}\z/',$deliveryHmac)!==1||!$this->pilotIsComplete($expiration)) return $this->failure('RECOVERY_INPUT_INVALID');
        $binding=hash_hmac('sha256',$credentials['usuario']."\0".$credentials['senha'],$this->credentialHmacKey);
        $stage='begin_recovery_transaction';
        try {
            $this->pdo->beginTransaction();
            $stage='load_recovery_event';
            $stmt=$this->pdo->prepare("SELECT id,credential_hmac,vencimento_confirmado::text,status FROM topgestor_webhook_eventos WHERE delivery_hmac=:delivery FOR UPDATE");
            $stmt->execute(['delivery'=>$deliveryHmac]);$event=$stmt->fetch();
            if (!is_array($event)||$event['status']!=='simulado'||!hash_equals((string)$event['credential_hmac'],$binding)||$event['vencimento_confirmado']!==$expiration) throw new RuntimeException('RECOVERY_CONFLICT');
            $stage='load_recovery_targets';
            $targets=$this->pdo->prepare('SELECT r.*,s.usuario,s.senha,v.versao versao_atual,v.vencimento::text vencimento_atual FROM topgestor_webhook_resultados r JOIN sistemas s ON s.id=r.sistema_id JOIN topmaster_sistema_vencimento_versoes v ON v.sistema_id=s.id WHERE r.evento_id=:evento FOR UPDATE OF s');
            $targets->execute(['evento'=>(int)$event['id']]);$targetRows=$targets->fetchAll();$writes=0;
            $stage='set_recovery_origin';
            $this->pdo->exec("SET LOCAL topmaster.vencimento_origem = 'topgestor'");
            $updatedClientIds=[];
            foreach($targetRows as $target){if((int)$target['sistema_id']!==(int)$this->pilot['sistema_id'])continue;$target['vencimento']=$target['baseline_vencimento'];$stage='apply_recovery_pilot';$result=$this->applyPilot($target,$credentials,$expiration);if($result['resultado']==='atualizado'){$writes++;$updatedClientIds[]=(int)$target['cliente_id'];}$stage='update_recovery_result';$updateResult=$this->pdo->prepare('UPDATE topgestor_webhook_resultados SET resultado=:resultado,versao_resultante=:versao,aplicado_em=CASE WHEN :resultado2=\'atualizado\' THEN clock_timestamp() ELSE NULL END WHERE evento_id=:evento AND sistema_id=:sistema');$updateResult->bindValue(':resultado',$result['resultado'],PDO::PARAM_STR);$this->bindNullable($updateResult,':versao',$result['versao_resultante'],PDO::PARAM_INT);$updateResult->bindValue(':resultado2',$result['resultado'],PDO::PARAM_STR);$updateResult->bindValue(':evento',(int)$event['id'],PDO::PARAM_INT);$updateResult->bindValue(':sistema',(int)$target['sistema_id'],PDO::PARAM_INT);$updateResult->execute();}
            if($updatedClientIds!==[]){$stage='recalculate_recovery_customer';$this->recalculateCustomerIds(array_values(array_unique($updatedClientIds)));}
            $stage='finish_recovery_event';
            $this->finishEvent((int)$event['id'],$writes===1?'aplicado':'conflito',count($targetRows),$writes,$writes===1?0:1,$writes===1?null:'RECOVERY_BASELINE_CONFLICT');
            $stage='commit_recovery';
            $this->pdo->commit();return ['status'=>$writes===1?'aplicado':'conflito','writes_executed'=>$writes];
        } catch(Throwable $exception){if($this->pdo->inTransaction())$this->pdo->rollBack();return $this->transactionFailure('RECOVERY_CONFLICT',$stage,$exception);}
    }

    private function reserveEvent(string $delivery,string $binding,string $eventType,int $customer,string $expiration,?string $occurred,bool $trusted,string $mode): ?int
    {
        $s=$this->pdo->prepare("INSERT INTO topgestor_webhook_eventos(delivery_hmac,credential_hmac,evento,topgestor_customer_id,vencimento_confirmado,ocorrido_em,ordenacao_confiavel,modo) VALUES(:d,:c,:event,:customer,:v,:o,:t,:m) ON CONFLICT(delivery_hmac) DO NOTHING RETURNING id");
        $s->bindValue(':d',$delivery,PDO::PARAM_STR);
        $s->bindValue(':c',$binding,PDO::PARAM_STR);
        $s->bindValue(':event',$eventType,PDO::PARAM_STR);
        $s->bindValue(':customer',$customer,PDO::PARAM_INT);
        $s->bindValue(':v',$expiration,PDO::PARAM_STR);
        $this->bindNullable($s,':o',$occurred,PDO::PARAM_STR);
        $s->bindValue(':t',$trusted,PDO::PARAM_BOOL);
        $s->bindValue(':m',$mode,PDO::PARAM_STR);
        $s->execute();
        $id=$s->fetchColumn();return $id===false?null:(int)$id;
    }
    private function orderAccepted(int $id,string $binding,?string $occurred,bool $trusted): bool
    {if(!$trusted)return !$this->hasPriorApplied($id,$binding);$s=$this->pdo->prepare("SELECT 1 FROM topgestor_webhook_eventos WHERE id<>:id AND credential_hmac=:c AND status='aplicado' AND (ordenacao_confiavel=FALSE OR ocorrido_em>=:o) LIMIT 1");$s->execute(['id'=>$id,'c'=>$binding,'o'=>$occurred]);return $s->fetchColumn()===false;}
    private function hasPriorApplied(int $id,string $binding): bool{$s=$this->pdo->prepare("SELECT 1 FROM topgestor_webhook_eventos WHERE id<>:id AND credential_hmac=:c AND status='aplicado' LIMIT 1");$s->execute(['id'=>$id,'c'=>$binding]);return $s->fetchColumn()!==false;}
    private function matchingSystems(string $u,string $p): array{$s=$this->pdo->prepare('SELECT s.id sistema_id,s.cliente_id,s.vencimento::text,v.versao baseline_versao,v.vencimento::text baseline_vencimento FROM sistemas s JOIN topmaster_sistema_vencimento_versoes v ON v.sistema_id=s.id WHERE s.usuario=:u AND s.senha=:p ORDER BY s.id FOR UPDATE OF s');$s->execute(['u'=>$u,'p'=>$p]);return $s->fetchAll();}
    private function classify(array $s,string $target): array{$current=$s['vencimento'];return ['resultado'=>$current===$target?'sem_alteracao':($current!==null&&$current>$target?'preservado_mais_recente':'simulado'),'versao_resultante'=>null];}
    private function lockGlobalCredential(string $binding): void
    {
        $q=$this->pdo->prepare('SELECT pg_advisory_xact_lock(hashtextextended(:binding,0))');$q->execute(['binding'=>$binding]);
    }
    /** @return array{credentials:array{usuario:string,senha:string},expiration:string}|null */
    private function confirmedRestCustomer(callable $confirmation,int $customerId,string $binding): ?array
    {
        $response=$confirmation();$customer=is_array($response)?($response['data']??$response):null;
        if(!is_array($customer)||filter_var($customer['id']??null,FILTER_VALIDATE_INT)!==$customerId)return null;
        $credentials=$this->credentials($customer);$expiration=$this->date($customer['data_de_vencimento']??null);
        if($credentials===null||$expiration===null)return null;
        $confirmedBinding=hash_hmac('sha256',$credentials['usuario']."\0".$credentials['senha'],$this->credentialHmacKey);
        return hash_equals($binding,$confirmedBinding)?['credentials'=>$credentials,'expiration'=>$expiration]:null;
    }
    /** @return array{0:list<array<string,mixed>>,1:bool} */
    private function prepareGlobalReconciliation(array $systems,string $binding,int $eventId,string $target): array
    {
        $results=[];$blocked=false;
        foreach($systems as $system){
            $prior=$this->trustedBaseline((int)$system['sistema_id'],$binding,$eventId);
            if($prior===null){
                $results[]=['resultado'=>$system['vencimento']===$target?'sem_alteracao':'simulado','versao_resultante'=>null,'expected_version'=>(int)$system['baseline_versao']];
                continue;
            }
            $expected=(int)($prior['versao_resultante']??$prior['baseline_versao']);
            if((int)$system['baseline_versao']!==$expected){
                if($system['vencimento']===$target){
                    $results[]=['resultado'=>'sem_alteracao','versao_resultante'=>null,'expected_version'=>(int)$system['baseline_versao']];
                    continue;
                }
                if($system['vencimento']===null||$system['vencimento']<$target){
                    $results[]=['resultado'=>'simulado','versao_resultante'=>null,'expected_version'=>(int)$system['baseline_versao']];
                    continue;
                }
                $results[]=['resultado'=>'conflito','versao_resultante'=>null,'expected_version'=>$expected];
                $blocked=true;continue;
            }
            $results[]=['resultado'=>$system['vencimento']===$target?'sem_alteracao':'simulado','versao_resultante'=>null,'expected_version'=>$expected];
        }
        return [$results,$blocked];
    }
    private function trustedBaseline(int $systemId,string $binding,int $eventId): ?array
    {
        $q=$this->pdo->prepare("SELECT r.baseline_versao,r.versao_resultante FROM topgestor_webhook_resultados r JOIN topgestor_webhook_eventos e ON e.id=r.evento_id WHERE r.sistema_id=:system AND e.credential_hmac=:binding AND e.id<>:event AND r.resultado IN ('simulado','sem_alteracao','preservado_mais_recente','atualizado') ORDER BY e.id DESC,r.id DESC LIMIT 1");
        $q->execute(['system'=>$systemId,'binding'=>$binding,'event'=>$eventId]);$row=$q->fetch();return is_array($row)?$row:null;
    }
    private function applyGlobal(array $s,array $credentials,string $target,int $expectedVersion): array
    {
        $q=$this->pdo->prepare('UPDATE sistemas SET vencimento=:target WHERE id=:id AND cliente_id=:client AND usuario=:u AND senha=:p AND vencimento IS NOT DISTINCT FROM :observed AND EXISTS(SELECT 1 FROM topmaster_sistema_vencimento_versoes v WHERE v.sistema_id=sistemas.id AND v.versao=:version AND v.vencimento IS NOT DISTINCT FROM :observed)');
        $q->bindValue(':target',$target,PDO::PARAM_STR);$q->bindValue(':id',(int)$s['sistema_id'],PDO::PARAM_INT);$q->bindValue(':client',(int)$s['cliente_id'],PDO::PARAM_INT);$q->bindValue(':u',$credentials['usuario'],PDO::PARAM_STR);$q->bindValue(':p',$credentials['senha'],PDO::PARAM_STR);$this->bindNullable($q,':observed',$s['vencimento'],PDO::PARAM_STR);$q->bindValue(':version',$expectedVersion,PDO::PARAM_INT);$q->execute();
        if($q->rowCount()!==1)return ['resultado'=>'conflito','versao_resultante'=>null];
        $v=$this->pdo->prepare('SELECT versao FROM topmaster_sistema_vencimento_versoes WHERE sistema_id=:id');$v->execute(['id'=>(int)$s['sistema_id']]);return ['resultado'=>'atualizado','versao_resultante'=>(int)$v->fetchColumn()];
    }
    private function recalculateCustomerStatus(array $systems,array $results): void
    {
        $ids=[];foreach($systems as $index=>$system){if(($results[$index]['resultado']??null)==='atualizado')$ids[(int)$system['cliente_id']]=true;}
        $this->recalculateCustomerIds(array_keys($ids));
    }
    private function recalculateCustomerIds(array $ids): void
    {
        $q=$this->pdo->prepare('UPDATE clientes c SET ativo=EXISTS(SELECT 1 FROM sistemas s WHERE s.cliente_id=c.id) AND NOT EXISTS(SELECT 1 FROM sistemas s WHERE s.cliente_id=c.id AND (s.vencimento IS NULL OR s.vencimento<CURRENT_DATE)) WHERE c.id=:id');
        foreach($ids as $id){$q->execute(['id'=>$id]);}
    }
    private function applyPilot(array $s,array $credentials,string $target): array
    {if((int)$s['cliente_id']!==(int)$this->pilot['cliente_id']||$s['vencimento']!==$this->pilot['observed_expiration']||$target!==$this->pilot['confirmed_expiration'])return ['resultado'=>'conflito','versao_resultante'=>null];$q=$this->pdo->prepare('UPDATE sistemas SET vencimento=:target WHERE id=:id AND cliente_id=:client AND usuario=:u AND senha=:p AND vencimento IS NOT DISTINCT FROM :observed AND EXISTS(SELECT 1 FROM topmaster_sistema_vencimento_versoes v WHERE v.sistema_id=sistemas.id AND v.versao=:version AND v.vencimento IS NOT DISTINCT FROM :observed)');$q->execute(['target'=>$target,'id'=>(int)$s['sistema_id'],'client'=>(int)$s['cliente_id'],'u'=>$credentials['usuario'],'p'=>$credentials['senha'],'observed'=>$s['vencimento'],'version'=>(int)($s['baseline_versao']??$s['versao_atual']??0)]);if($q->rowCount()!==1)return ['resultado'=>'conflito','versao_resultante'=>null];$v=$this->pdo->prepare('SELECT versao FROM topmaster_sistema_vencimento_versoes WHERE sistema_id=:id');$v->execute(['id'=>(int)$s['sistema_id']]);return ['resultado'=>'atualizado','versao_resultante'=>(int)$v->fetchColumn()];}
    private function insertResult(int $eventId,array $s,string $target,array $result): void
    {$q=$this->pdo->prepare('INSERT INTO topgestor_webhook_resultados(evento_id,sistema_id,cliente_id,baseline_versao,baseline_vencimento,vencimento_confirmado,versao_resultante,resultado,aplicado_em) VALUES(:e,:s,:c,:bv,:bd,:v,:rv,:r,CASE WHEN :r2=\'atualizado\' THEN clock_timestamp() ELSE NULL END)');$q->bindValue(':e',$eventId,PDO::PARAM_INT);$q->bindValue(':s',(int)$s['sistema_id'],PDO::PARAM_INT);$q->bindValue(':c',(int)$s['cliente_id'],PDO::PARAM_INT);$q->bindValue(':bv',(int)$s['baseline_versao'],PDO::PARAM_INT);$this->bindNullable($q,':bd',$s['baseline_vencimento'],PDO::PARAM_STR);$q->bindValue(':v',$target,PDO::PARAM_STR);$this->bindNullable($q,':rv',$result['versao_resultante'],PDO::PARAM_INT);$q->bindValue(':r',$result['resultado'],PDO::PARAM_STR);$q->bindValue(':r2',$result['resultado'],PDO::PARAM_STR);$q->execute();}
    private function finishEvent(int $id,string $status,int $matched,int $updated,int $conflicts,?string $code): void
    {$q=$this->pdo->prepare('UPDATE topgestor_webhook_eventos SET status=:s,total_correspondencias=:m,total_atualizados=:u,total_conflitos=:c,codigo_falha=:f,atualizado_em=clock_timestamp() WHERE id=:id');$q->bindValue(':s',$status,PDO::PARAM_STR);$q->bindValue(':m',$matched,PDO::PARAM_INT);$q->bindValue(':u',$updated,PDO::PARAM_INT);$q->bindValue(':c',$conflicts,PDO::PARAM_INT);$this->bindNullable($q,':f',$code,PDO::PARAM_STR);$q->bindValue(':id',$id,PDO::PARAM_INT);$q->execute();}
    private function pilotIsComplete(string $target): bool{return filter_var($this->pilot['sistema_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])!==false&&filter_var($this->pilot['cliente_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])!==false&&$this->date($this->pilot['observed_expiration']??null)!==null&&($this->pilot['confirmed_expiration']??null)===$target;}
    private function credentials(array $c): ?array{$u=$c['usuario']??null;$p=$c['password']??($c['senha']??null);return is_string($u)&&trim($u)!==''&&is_string($p)&&trim($p)!==''?['usuario'=>$u,'senha'=>$p]:null;}
    private function date(mixed $v): ?string{if(!is_string($v))return null;$d=DateTimeImmutable::createFromFormat('!Y-m-d',$v);return $d!==false&&$d->format('Y-m-d')===$v?$v:null;}
    private function failure(string $code): array{return ['status'=>'falha','code'=>$code,'writes_executed'=>0];}
    private function bindNullable(PDOStatement $statement,string $parameter,mixed $value,int $type): void
    {$statement->bindValue($parameter,$value,$value===null?PDO::PARAM_NULL:$type);}
    private function transactionFailure(string $code,string $stage,Throwable $exception): array
    {
        $sqlState=$exception instanceof PDOException?(string)$exception->getCode():'';
        return ['status'=>'falha','code'=>$code,'stage'=>$stage,
            'sqlstate'=>preg_match('/\A[A-Z0-9]{5}\z/',$sqlState)===1?$sqlState:null,'writes_executed'=>0];
    }
}
