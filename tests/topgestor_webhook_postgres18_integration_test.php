<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/top_gestor_webhook_probe/src/TopGestorPostgresProcessor.php';

function topgestorPgOk(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FALHA: '.$message);
    fwrite(STDOUT, 'OK: '.$message.PHP_EOL);
}

/** @param array<string,mixed> $result */
function topgestorPgResultOk(bool $condition, string $message, array $result): void
{
    if (!$condition) {
        $safe = [
            'status'=>$result['status'] ?? null,
            'code'=>$result['code'] ?? null,
            'stage'=>$result['stage'] ?? null,
            'sqlstate'=>$result['sqlstate'] ?? null,
            'matched_count'=>$result['matched_count'] ?? null,
            'writes_executed'=>$result['writes_executed'] ?? null,
            'matched_system_ids'=>array_values(array_map(
                static fn (array $row): int => (int)($row['sistema_id'] ?? 0),
                is_array($result['results'] ?? null) ? $result['results'] : []
            )),
        ];
        throw new RuntimeException('FALHA: '.$message.'; diagnostico='.json_encode($safe, JSON_UNESCAPED_SLASHES));
    }
    fwrite(STDOUT, 'OK: '.$message.PHP_EOL);
}

$url=getenv('DATABASE_URL');
if(getenv('TOPGESTOR_TEST_ISOLATED')!=='1'||!is_string($url)||$url==='')throw new RuntimeException('DATABASE_URL isolada obrigatoria');
$parts=parse_url($url);$host=(string)($parts['host']??'');$database=ltrim((string)($parts['path']??''),'/');
if($host===''||$database!=='topmaster_vencimento_versoes_test')throw new RuntimeException('Teste recusou banco nao descartavel e isolado');
$dsn=sprintf('pgsql:host=%s;port=%d;dbname=%s',$host,(int)($parts['port']??5432),$database);
$pdo=new PDO($dsn,(string)($parts['user']??''),(string)($parts['pass']??''),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('DROP SCHEMA public CASCADE; CREATE SCHEMA public');
$staleRole=$pdo->query("SELECT 1 FROM pg_roles WHERE rolname='topgestor_test_restricted'")->fetchColumn();
if($staleRole!==false){$pdo->exec('DROP ROLE topgestor_test_restricted');}
$pdo->exec(<<<'SQL'
CREATE TABLE clientes(id INTEGER PRIMARY KEY,nome TEXT NOT NULL,ativo BOOLEAN NOT NULL DEFAULT TRUE);
CREATE TABLE sistemas(id INTEGER PRIMARY KEY,cliente_id INTEGER NOT NULL REFERENCES clientes(id),usuario TEXT NOT NULL,senha TEXT NOT NULL,vencimento DATE,marcador TEXT);
INSERT INTO clientes(id,nome) VALUES(470,'CLIENTE A'),(999,'CLIENTE B');
INSERT INTO sistemas VALUES
(753,470,'USUARIO_EXATO_FIXTURE','SENHA_EXATA_FIXTURE','2026-11-30','preservar'),
(754,470,'USUARIO_EXATO_FIXTURE','OUTRA_SENHA_FIXTURE','2026-11-30','nao-alterar'),
(900,999,'USUARIO_EXATO_FIXTURE','SENHA_EXATA_FIXTURE','2026-11-30','outro-cliente');
SQL);
foreach(['016_criar_topmaster_sistema_vencimento_versoes.sql','017_criar_topgestor_webhook_eventos.sql'] as $file){$sql=file_get_contents(dirname(__DIR__).'/migrations/'.$file);if(!is_string($sql))throw new RuntimeException('Migration ausente');$pdo->exec($sql);}
topgestorPgOk((int)$pdo->query("SELECT current_setting('server_version_num')")->fetchColumn()>=180000,'processador testado em PostgreSQL 18');
topgestorPgOk((int)$pdo->query("SELECT COUNT(*) FROM information_schema.role_table_grants WHERE grantee='PUBLIC' AND table_name IN ('topmaster_sistema_vencimento_versoes','topgestor_webhook_eventos','topgestor_webhook_resultados')")->fetchColumn()===0,'tabelas de controle nao concedem acesso a PUBLIC');
$pdo->exec(<<<'SQL'
CREATE ROLE topgestor_test_restricted NOLOGIN;
GRANT topgestor_test_restricted TO SESSION_USER WITH INHERIT FALSE, SET TRUE;
GRANT USAGE ON SCHEMA public TO topgestor_test_restricted;
GRANT SELECT (id,ativo), UPDATE (ativo) ON public.clientes TO topgestor_test_restricted;
GRANT SELECT (id,cliente_id,usuario,senha,vencimento), UPDATE (vencimento) ON public.sistemas TO topgestor_test_restricted;
GRANT SELECT ON public.topmaster_sistema_vencimento_versoes TO topgestor_test_restricted;
GRANT SELECT,INSERT,UPDATE ON public.topgestor_webhook_eventos,public.topgestor_webhook_resultados TO topgestor_test_restricted;
GRANT USAGE,SELECT ON SEQUENCE public.topgestor_webhook_eventos_id_seq,public.topgestor_webhook_resultados_id_seq TO topgestor_test_restricted;
SQL);

$key='TEST_ONLY_CREDENTIAL_HMAC_KEY_32_BYTES_MINIMUM';
$pilot=['sistema_id'=>753,'cliente_id'=>470,'observed_expiration'=>'2026-11-30','confirmed_expiration'=>'2026-12-28'];
$processor=new TopGestorPdoWebhookProcessor($pdo,$key,$pilot);
$main=['usuario'=>'USUARIO_EXATO_FIXTURE','password'=>'SENHA_EXATA_FIXTURE','data_de_vencimento'=>'2026-12-28'];
$context=['event_key'=>hash('sha256','delivery-simulate'),'customer_id'=>143502,'ordering_trusted'=>false];
$pdo->exec('SET ROLE topgestor_test_restricted');
$simulation=$processor->process($main,$context);
$pdo->exec('RESET ROLE');
topgestorPgResultOk($simulation['status']==='simulado'&&$simulation['matched_count']===2&&$simulation['writes_executed']===0,'simulate encontra credenciais exatas em clientes diferentes sem escrever',$simulation);
$simulatedSystemIds=array_column($simulation['results']??[],'sistema_id');sort($simulatedSystemIds);
topgestorPgResultOk($simulatedSystemIds===[753,900],'simulate retorna somente os dois sistemas com usuario e senha exatos',$simulation);
$historyCount=$pdo->prepare('SELECT COUNT(*) FROM topgestor_webhook_resultados WHERE evento_id=(SELECT id FROM topgestor_webhook_eventos WHERE delivery_hmac=:delivery)');
$historyCount->execute(['delivery'=>$context['event_key']]);
topgestorPgOk((int)$historyCount->fetchColumn()===2,'historico registra uma linha sanitizada por correspondencia exata');
$dates=$pdo->query('SELECT id,vencimento::text,marcador FROM sistemas ORDER BY id')->fetchAll();
topgestorPgOk($dates[0]['vencimento']==='2026-11-30'&&$dates[1]['vencimento']==='2026-11-30'&&$dates[1]['marcador']==='nao-alterar','simulate e correspondencia exata preservam todos os vencimentos');
$duplicate=$processor->process($main,$context);
topgestorPgOk($duplicate['code']==='EVENT_DUPLICATE','delivery HMAC duplicado e idempotente');
topgestorPgOk((int)$pdo->query('SELECT COUNT(*) FROM topgestor_webhook_eventos')->fetchColumn()===1,'duplicidade nao cria segundo evento');

$pilotAba=['sistema_id'=>753,'cliente_id'=>470,'observed_expiration'=>'2026-11-30','confirmed_expiration'=>'2027-01-28'];
$processorAba=new TopGestorPdoWebhookProcessor($pdo,$key,$pilotAba);
$mainAba=$main;$mainAba['data_de_vencimento']='2027-01-28';$abaContext=['event_key'=>hash('sha256','delivery-aba'),'customer_id'=>143502,'ordering_trusted'=>false];
$abaSimulation=$processorAba->process($mainAba,$abaContext);
topgestorPgOk($abaSimulation['status']==='simulado','evento para teste ABA foi confirmado em simulacao');
$pdo->exec('SET ROLE topgestor_test_restricted');
$recovered=$processor->recoverConfirmedSimulation($context['event_key'],$main);
$pdo->exec('RESET ROLE');
topgestorPgOk($recovered['status']==='aplicado'&&$recovered['writes_executed']===1,'confirmacao persistida e aplicada sem nova renovacao');
$afterRecovery=$pdo->query('SELECT id,vencimento::text,marcador FROM sistemas ORDER BY id')->fetchAll();
topgestorPgOk($afterRecovery[0]['vencimento']==='2026-12-28'&&$afterRecovery[1]['vencimento']==='2026-11-30'&&$afterRecovery[2]['vencimento']==='2026-11-30','piloto altera somente sistema 753 e preserva credencial divergente e outro cliente');
$pdo->exec("UPDATE sistemas SET vencimento='2027-03-01' WHERE id=753");
$pdo->exec("UPDATE sistemas SET vencimento='2026-11-30' WHERE id=753");
$abaRecovery=$processorAba->recoverConfirmedSimulation($abaContext['event_key'],$mainAba);
topgestorPgOk($abaRecovery['status']==='conflito'&&$abaRecovery['writes_executed']===0,'versao detecta alteracao ABA posterior e bloqueia recuperacao');

$pdo->exec(<<<'SQL'
INSERT INTO clientes(id,nome,ativo) VALUES(1000,'GLOBAL A',FALSE),(1001,'GLOBAL B',TRUE);
INSERT INTO sistemas(id,cliente_id,usuario,senha,vencimento,marcador) VALUES
(1000,1000,'GLOBAL_USER_FIXTURE','GLOBAL_PASSWORD_FIXTURE','2026-12-01','global-a'),
(1001,1000,'GLOBAL_USER_FIXTURE','DIFFERENT_PASSWORD_FIXTURE','2027-05-01','preservar-diferente'),
(1002,1001,'GLOBAL_USER_FIXTURE','GLOBAL_PASSWORD_FIXTURE','2026-12-01','global-b'),
(1003,1001,'PENDING_USER_FIXTURE','PENDING_PASSWORD_FIXTURE',NULL,'pendente');
SQL);
$globalProcessor=new TopGestorPdoWebhookProcessor($pdo,$key,[],true);
$globalMain=['usuario'=>'GLOBAL_USER_FIXTURE','password'=>'GLOBAL_PASSWORD_FIXTURE','data_de_vencimento'=>'2027-03-01'];
$unknownEventContext=['event_key'=>hash('sha256','global-unknown-event'),'event_type'=>'renewal.started','customer_id'=>777,'ordering_trusted'=>false,'reconcile_current_rest'=>true];
$unknownEvent=$globalProcessor->process($globalMain,$unknownEventContext,'write');
topgestorPgOk($unknownEvent['status']==='falha'&&($unknownEvent['code']??null)==='PERSISTENCE_INPUT_INVALID','processador rejeita evento renewal nao autorizado antes da transacao');
$globalRestCustomer=$globalMain;$globalRestCustomer['data_de_vencimento']='2027-04-01';
$globalRest=static fn(): array => ['data'=>['id'=>777]+$globalRestCustomer];
$globalRestFailureContext=['event_key'=>hash('sha256','global-rest-failure'),'customer_id'=>777,'ordering_trusted'=>false,'reconcile_current_rest'=>true,'rest_confirmation'=>static fn(): array => throw new RuntimeException('TEST_ONLY_REST_FAILURE')];
$pdo->exec('SET ROLE topgestor_test_restricted');$globalRestFailure=$globalProcessor->process($globalMain,$globalRestFailureContext,'write');$pdo->exec('RESET ROLE');
topgestorPgResultOk($globalRestFailure['status']==='falha'&&$globalRestFailure['writes_executed']===0&&($globalRestFailure['stage']??null)==='confirm_current_rest','falha REST durante reconciliacao nao inicia persistencia parcial',$globalRestFailure);
$globalContextA=['event_key'=>hash('sha256','global-first-write'),'event_type'=>'renewal.panel_succeeded','customer_id'=>777,'ordering_trusted'=>false,'reconcile_current_rest'=>true,'rest_confirmation'=>$globalRest];
$pdo->exec('SET ROLE topgestor_test_restricted');
$globalFirstWrite=$globalProcessor->process($globalMain,$globalContextA,'write');
$pdo->exec('RESET ROLE');
topgestorPgResultOk($globalFirstWrite['status']==='aplicado'&&$globalFirstWrite['matched_count']===2&&$globalFirstWrite['writes_executed']===2,'primeiro webhook confirmado aplica atomicamente todas as credenciais exatas',$globalFirstWrite);
topgestorPgOk($pdo->query("SELECT COUNT(*) FROM sistemas WHERE id IN (1000,1002) AND vencimento=DATE '2027-04-01'")->fetchColumn()==2,'confirmacao REST atual prevalece sobre vencimento divergente do payload');
topgestorPgOk($pdo->query("SELECT evento FROM topgestor_webhook_eventos WHERE delivery_hmac='".$globalContextA['event_key']."'")->fetchColumn()==='renewal.panel_succeeded','historico preserva tipo explicito do evento de renovacao');
$globalRows=$pdo->query('SELECT id,vencimento::text,marcador FROM sistemas WHERE id BETWEEN 1000 AND 1003 ORDER BY id')->fetchAll();
topgestorPgOk($globalRows[0]['vencimento']==='2027-04-01'&&$globalRows[1]['vencimento']==='2027-05-01'&&$globalRows[2]['vencimento']==='2027-04-01'&&$globalRows[3]['vencimento']===null,'automacao global preserva senha diferente e sistema pendente');
$clientStates=$pdo->query('SELECT id,ativo::int ativo FROM clientes WHERE id IN (1000,1001) ORDER BY id')->fetchAll();
topgestorPgOk((int)$clientStates[0]['ativo']===1&&(int)$clientStates[1]['ativo']===0,'status do cliente considera todos os sistemas e trata vencimento nulo como pendencia');
$globalDuplicate=$globalProcessor->process($globalMain,$globalContextA,'write');
topgestorPgOk(($globalDuplicate['code']??null)==='EVENT_DUPLICATE'&&$globalDuplicate['writes_executed']===0,'automacao global mantem idempotencia persistente');
$pdo->exec("UPDATE sistemas SET vencimento='2027-06-01' WHERE id=1000");
$globalMain['data_de_vencimento']='2027-05-01';
$globalRestAfterManual=static fn(): array => ['data'=>['id'=>777]+$globalMain];
$globalContextC=['event_key'=>hash('sha256','global-after-manual'),'customer_id'=>777,'ordering_trusted'=>false,'reconcile_current_rest'=>true,'rest_confirmation'=>$globalRestAfterManual];
$pdo->exec('SET ROLE topgestor_test_restricted');
$globalConflict=$globalProcessor->process($globalMain,$globalContextC,'write');
$pdo->exec('RESET ROLE');
topgestorPgResultOk($globalConflict['status']==='conflito'&&$globalConflict['writes_executed']===0,'alteracao manual posterior bloqueia atomicamente nova reconciliacao',$globalConflict);
topgestorPgOk($pdo->query('SELECT vencimento::text FROM sistemas WHERE id=1002')->fetchColumn()==='2027-04-01','conflito em uma correspondencia impede atualizacao parcial das demais');

// Global write with exactly one system: first-event application, client status and idempotency.
$pdo->exec("INSERT INTO clientes(id,nome,ativo) VALUES(1200,'GRACIANA',FALSE); INSERT INTO sistemas(id,cliente_id,usuario,senha,vencimento,marcador) VALUES(1200,1200,'SINGLE_USER_FIXTURE','SINGLE_PASSWORD_FIXTURE','2026-12-03','gp-top')");
$singleMain=['usuario'=>'SINGLE_USER_FIXTURE','password'=>'SINGLE_PASSWORD_FIXTURE','data_de_vencimento'=>'2027-01-03'];
$singleRest=static fn(): array => ['data'=>['id'=>879]+$singleMain];
$singleApplyContext=['event_key'=>hash('sha256','single-first-apply'),'customer_id'=>879,'ordering_trusted'=>false,'reconcile_current_rest'=>true,'rest_confirmation'=>$singleRest];
$pdo->exec('SET ROLE topgestor_test_restricted');$singleApplied=$globalProcessor->process($singleMain,$singleApplyContext,'write');$pdo->exec('RESET ROLE');
topgestorPgResultOk($singleApplied['status']==='aplicado'&&$singleApplied['matched_count']===1&&$singleApplied['writes_executed']===1,'webhook global legitimo atualiza Graciana com GP unico',$singleApplied);
$singleState=$pdo->query('SELECT s.vencimento::text,v.versao,c.ativo::int ativo FROM sistemas s JOIN topmaster_sistema_vencimento_versoes v ON v.sistema_id=s.id JOIN clientes c ON c.id=s.cliente_id WHERE s.id=1200')->fetch();
topgestorPgOk(is_array($singleState)&&$singleState['vencimento']==='2027-01-03'&&(int)$singleState['versao']===2&&(int)$singleState['ativo']===1,'caso Graciana: GP unico atualiza sistema e clientes.ativo na mesma transacao com o schema real');
$singleHistory=$pdo->query("SELECT r.resultado,r.baseline_versao,r.versao_resultante,e.total_atualizados FROM topgestor_webhook_resultados r JOIN topgestor_webhook_eventos e ON e.id=r.evento_id WHERE e.delivery_hmac='".$singleApplyContext['event_key']."' AND r.sistema_id=1200")->fetch();
topgestorPgOk(is_array($singleHistory)&&$singleHistory['resultado']==='atualizado'&&(int)$singleHistory['baseline_versao']===1&&(int)$singleHistory['versao_resultante']===2&&(int)$singleHistory['total_atualizados']===1,'historico do sistema unico registra baseline e versao resultante');
$pdo->exec('SET ROLE topgestor_test_restricted');$singleDuplicate=$globalProcessor->process($singleMain,$singleApplyContext,'write');$pdo->exec('RESET ROLE');
topgestorPgOk(($singleDuplicate['code']??null)==='EVENT_DUPLICATE'&&$singleDuplicate['writes_executed']===0&&(int)$pdo->query('SELECT versao FROM topmaster_sistema_vencimento_versoes WHERE sistema_id=1200')->fetchColumn()===2,'repeticao da entrega do sistema unico permanece idempotente');

// Duas renovacoes legitimas e distintas nao possuem cooldown. Uma escrita
// manual intermediaria da mesma data tambem nao pode bloquear o novo prazo
// REST confirmado, mas o UPDATE final continua condicionado ao estado lido.
$singleMain['data_de_vencimento']='2027-02-03';
$singleRestSecond=static fn(): array => ['data'=>['id'=>879]+$singleMain];
$singleSecondContext=['event_key'=>hash('sha256','single-second-renewal'),'event_type'=>'renewal.panel_succeeded','customer_id'=>879,'ordering_trusted'=>false,'reconcile_current_rest'=>true,'rest_confirmation'=>$singleRestSecond];
$pdo->exec('SET ROLE topgestor_test_restricted');$singleSecond=$globalProcessor->process($singleMain,$singleSecondContext,'write');$pdo->exec('RESET ROLE');
topgestorPgResultOk($singleSecond['status']==='aplicado'&&$singleSecond['writes_executed']===1,'segunda renovacao valida aplica imediatamente sem janela de 24 horas',$singleSecond);
topgestorPgOk($pdo->query("SELECT vencimento::text FROM sistemas WHERE id=1200")->fetchColumn()==='2027-02-03','segunda renovacao grava a nova data confirmada');

$pdo->exec("SET LOCAL topmaster.vencimento_origem = 'manual'");
$pdo->exec("UPDATE sistemas SET vencimento='2027-02-03' WHERE id=1200");
$singleMain['data_de_vencimento']='2027-03-03';
$singleRestAfterSameDateManual=static fn(): array => ['data'=>['id'=>879]+$singleMain];
$singleAfterSameDateManualContext=['event_key'=>hash('sha256','single-after-same-date-manual'),'event_type'=>'renewal.panel_succeeded','customer_id'=>879,'ordering_trusted'=>false,'reconcile_current_rest'=>true,'rest_confirmation'=>$singleRestAfterSameDateManual];
$pdo->exec('SET ROLE topgestor_test_restricted');$singleAfterSameDateManual=$globalProcessor->process($singleMain,$singleAfterSameDateManualContext,'write');$pdo->exec('RESET ROLE');
topgestorPgResultOk($singleAfterSameDateManual['status']==='aplicado'&&$singleAfterSameDateManual['writes_executed']===1,'versao intermediaria com data anterior nao bloqueia renovacao REST posterior',$singleAfterSameDateManual);
topgestorPgOk($pdo->query("SELECT vencimento::text FROM sistemas WHERE id=1200")->fetchColumn()==='2027-03-03','renovacao posterior prevalece sobre incremento intermediario de versao');

$pdo->exec("INSERT INTO clientes(id,nome,ativo) VALUES(1210,'LIVE UNICO',TRUE); INSERT INTO sistemas(id,cliente_id,usuario,senha,vencimento,marcador) VALUES(1210,1210,'LIVE_USER_FIXTURE','LIVE_PASSWORD_FIXTURE','2027-01-10','live')");
$liveMain=['usuario'=>'LIVE_USER_FIXTURE','password'=>'LIVE_PASSWORD_FIXTURE','data_de_vencimento'=>'2027-02-10'];
$liveRest=static fn(): array => ['data'=>['id'=>882]+$liveMain];
$liveApplyContext=['event_key'=>hash('sha256','live-first-apply'),'customer_id'=>882,'ordering_trusted'=>false,'reconcile_current_rest'=>true,'rest_confirmation'=>$liveRest];
$pdo->exec('SET ROLE topgestor_test_restricted');$liveApplied=$globalProcessor->process($liveMain,$liveApplyContext,'write');$pdo->exec('RESET ROLE');
$liveState=$pdo->query('SELECT s.vencimento::text sistema_vencimento,c.ativo::int ativo FROM sistemas s JOIN clientes c ON c.id=s.cliente_id WHERE s.id=1210')->fetch();
topgestorPgResultOk($liveApplied['status']==='aplicado'&&$liveApplied['writes_executed']===1&&is_array($liveState)&&$liveState['sistema_vencimento']==='2027-02-10'&&(int)$liveState['ativo']===1,'Live unico aplica no primeiro evento o mesmo recalculo transacional de atividade do GP',$liveApplied);

// Provider-agnostic write: only the exact GP credential changes; INVICTUS and Live remain intact and define the current minimum.
$pdo->exec("INSERT INTO clientes(id,nome,ativo) VALUES(1250,'GP INVICTUS LIVE',TRUE); INSERT INTO sistemas(id,cliente_id,usuario,senha,vencimento,marcador) VALUES(1250,1250,'MULTI_GP_USER','MULTI_GP_PASSWORD','2027-02-01','gp'),(1251,1250,'MULTI_INV_USER','MULTI_INV_PASSWORD','2027-12-01','invictus'),(1252,1250,'MULTI_LIVE_USER','MULTI_LIVE_PASSWORD','2027-05-01','live')");
$multiMain=['usuario'=>'MULTI_GP_USER','password'=>'MULTI_GP_PASSWORD','data_de_vencimento'=>'2027-03-01'];
$multiRest=static fn(): array => ['data'=>['id'=>881]+$multiMain];
$multiApplyContext=['event_key'=>hash('sha256','multi-first-apply'),'customer_id'=>881,'ordering_trusted'=>false,'reconcile_current_rest'=>true,'rest_confirmation'=>$multiRest];
$pdo->exec('SET ROLE topgestor_test_restricted');$multiApplied=$globalProcessor->process($multiMain,$multiApplyContext,'write');$pdo->exec('RESET ROLE');
topgestorPgResultOk($multiApplied['status']==='aplicado'&&$multiApplied['matched_count']===1&&$multiApplied['writes_executed']===1,'primeira renovacao do GP multissistema aplica somente a correspondencia exata',$multiApplied);
$multiState=$pdo->query("SELECT c.ativo::int ativo,array_agg(s.marcador||':'||s.vencimento::text ORDER BY s.id) datas FROM clientes c JOIN sistemas s ON s.cliente_id=c.id WHERE c.id=1250 GROUP BY c.id")->fetch();
topgestorPgOk(is_array($multiState)&&(int)$multiState['ativo']===1&&$multiState['datas']==='{gp:2027-03-01,invictus:2027-12-01,live:2027-05-01}','tres sistemas preservam INVICTUS e Live e recalculam somente clientes.ativo');

// Real concurrency: a manual transaction owns the first row while a separate PHP/PDO process runs global reconciliation.
$pdo->exec("INSERT INTO clientes(id,nome,ativo) VALUES(1300,'CONCURRENT A',TRUE),(1301,'CONCURRENT B',TRUE); INSERT INTO sistemas(id,cliente_id,usuario,senha,vencimento,marcador) VALUES(1300,1300,'CONCURRENT_USER_FIXTURE','CONCURRENT_PASSWORD_FIXTURE','2099-03-01','manual-wins'),(1301,1301,'CONCURRENT_USER_FIXTURE','CONCURRENT_PASSWORD_FIXTURE','2099-03-01','must-not-partially-update')");
$concurrentMain=['usuario'=>'CONCURRENT_USER_FIXTURE','password'=>'CONCURRENT_PASSWORD_FIXTURE','data_de_vencimento'=>'2099-05-01'];
$concurrentRest=static fn(): array => ['data'=>['id'=>880]+$concurrentMain];
$concurrentBaselineContext=['event_key'=>hash('sha256','concurrent-baseline'),'customer_id'=>880,'ordering_trusted'=>false,'reconcile_current_rest'=>true,'rest_confirmation'=>$concurrentRest];
$pdo->exec('SET ROLE topgestor_test_restricted');$concurrentBaseline=$globalProcessor->process($concurrentMain,$concurrentBaselineContext,'write');$pdo->exec('RESET ROLE');
topgestorPgOk($concurrentBaseline['status']==='aplicado'&&$concurrentBaseline['matched_count']===2&&$concurrentBaseline['writes_executed']===2,'concorrencia parte de primeiro evento aplicado com baseline versionado');
$manualPdo=new PDO($dsn,(string)($parts['user']??''),(string)($parts['pass']??''),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$manualPdo->beginTransaction();
$manualPdo->exec("SET LOCAL topmaster.vencimento_origem = 'manual'");
$manualPdo->exec("UPDATE sistemas SET vencimento='2099-04-01' WHERE id=1300");
$processorFile=realpath(dirname(__DIR__).'/top_gestor_webhook_probe/src/TopGestorPostgresProcessor.php');
if(!is_string($processorFile))throw new RuntimeException('PROCESSOR_FILE_NOT_FOUND');
$workerCode=<<<'PHP'
$url=getenv('DATABASE_URL');$parts=is_string($url)?parse_url($url):false;
if(!is_array($parts))throw new RuntimeException('DATABASE_URL_INVALID');
$dsn=sprintf('pgsql:host=%s;port=%d;dbname=%s',(string)$parts['host'],(int)($parts['port']??5432),ltrim((string)$parts['path'],'/'));
$pdo=new PDO($dsn,(string)($parts['user']??''),(string)($parts['pass']??''),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec("SET application_name = 'topgestor_global_concurrency_worker'");
$pdo->exec("SET statement_timeout = '15000ms'");
$pdo->exec('SET ROLE topgestor_test_restricted');
require_once $argv[1];
$key='TEST_ONLY_CREDENTIAL_HMAC_KEY_32_BYTES_MINIMUM';
$main=['usuario'=>'CONCURRENT_USER_FIXTURE','password'=>'CONCURRENT_PASSWORD_FIXTURE','data_de_vencimento'=>'2099-05-01'];
$rest=static fn(): array => ['data'=>['id'=>880]+$main];
$context=['event_key'=>hash('sha256','concurrent-apply'),'customer_id'=>880,'ordering_trusted'=>false,'reconcile_current_rest'=>true,'rest_confirmation'=>$rest];
$result=(new TopGestorPdoWebhookProcessor($pdo,$key,[],true))->process($main,$context,'write');
fwrite(STDOUT,(string)json_encode($result,JSON_UNESCAPED_SLASHES));
PHP;
$worker=proc_open([PHP_BINARY,'-r',$workerCode,$processorFile],[['pipe','r'],['pipe','w'],['pipe','w']],$workerPipes,null,null,['bypass_shell'=>true]);
if(!is_resource($worker)){if($manualPdo->inTransaction())$manualPdo->rollBack();throw new RuntimeException('CONCURRENCY_WORKER_START_FAILED');}
fclose($workerPipes[0]);
$waitingForLock=false;$waitDeadline=microtime(true)+10.0;
$waitQuery=$pdo->prepare("SELECT wait_event_type FROM pg_stat_activity WHERE application_name='topgestor_global_concurrency_worker' AND state='active' ORDER BY backend_start DESC LIMIT 1");
while(microtime(true)<$waitDeadline){$waitQuery->execute();$waitType=$waitQuery->fetchColumn();if($waitType==='Lock'){$waitingForLock=true;break;}$workerStatus=proc_get_status($worker);if(($workerStatus['running']??false)!==true)break;usleep(50000);}
if(!$waitingForLock){if($manualPdo->inTransaction())$manualPdo->rollBack();proc_terminate($worker);$workerError=stream_get_contents($workerPipes[2]);fclose($workerPipes[1]);fclose($workerPipes[2]);proc_close($worker);throw new RuntimeException('CONCURRENCY_LOCK_NOT_OBSERVED'.($workerError===''?'':'_WORKER_FAILED'));}
$manualPdo->commit();
$workerOutput=stream_get_contents($workerPipes[1]);$workerError=stream_get_contents($workerPipes[2]);fclose($workerPipes[1]);fclose($workerPipes[2]);
$workerFinalStatus=proc_get_status($worker);$workerCloseExit=proc_close($worker);$workerExit=(($workerFinalStatus['running']??true)===false&&(int)($workerFinalStatus['exitcode']??-1)>=0)?(int)$workerFinalStatus['exitcode']:$workerCloseExit;
topgestorPgOk($workerExit===0&&$workerError===''&&is_string($workerOutput),'processador concorrente conclui depois da liberacao do lock manual');
$concurrentResult=json_decode((string)$workerOutput,true);
topgestorPgResultOk(is_array($concurrentResult)&&$concurrentResult['status']==='falha'&&($concurrentResult['code']??null)==='PERSISTENCE_TRANSACTION_FAILED'&&($concurrentResult['stage']??null)==='apply_global_system'&&$concurrentResult['writes_executed']===0&&array_key_exists('sqlstate',$concurrentResult)&&$concurrentResult['sqlstate']===null,'conflito tardio retorna falha transacional exata sem escrita',is_array($concurrentResult)?$concurrentResult:[]);
$concurrentRows=$pdo->query('SELECT s.id,s.vencimento::text,v.versao,v.origem FROM sistemas s JOIN topmaster_sistema_vencimento_versoes v ON v.sistema_id=s.id WHERE s.id IN (1300,1301) ORDER BY s.id')->fetchAll();
topgestorPgOk(count($concurrentRows)===2&&$concurrentRows[0]['vencimento']==='2099-04-01'&&(int)$concurrentRows[0]['versao']===3&&$concurrentRows[0]['origem']==='manual'&&$concurrentRows[1]['vencimento']==='2099-05-01'&&(int)$concurrentRows[1]['versao']===2,'concorrencia confirma alteracao manual mais recente e impede atualizacao parcial de qualquer sistema');
$concurrentDelivery=hash('sha256','concurrent-apply');
$concurrentEventCount=$pdo->prepare('SELECT COUNT(*) FROM topgestor_webhook_eventos WHERE delivery_hmac=:delivery');$concurrentEventCount->execute(['delivery'=>$concurrentDelivery]);
topgestorPgOk((int)$concurrentEventCount->fetchColumn()===0,'rollback remove evento da tentativa concorrente');
$concurrentHistoryCount=$pdo->prepare('SELECT COUNT(*) FROM topgestor_webhook_resultados r JOIN topgestor_webhook_eventos e ON e.id=r.evento_id WHERE e.delivery_hmac=:delivery');$concurrentHistoryCount->execute(['delivery'=>$concurrentDelivery]);
topgestorPgOk((int)$concurrentHistoryCount->fetchColumn()===0,'rollback remove historico da tentativa concorrente');

$pdo->exec("INSERT INTO clientes(id,nome) VALUES(1100,'ROLLBACK'); INSERT INTO sistemas(id,cliente_id,usuario,senha,vencimento,marcador) VALUES(1100,1100,'ROLLBACK_USER_FIXTURE','ROLLBACK_PASSWORD_FIXTURE','2027-01-01','rollback')");
$rollbackMain=['usuario'=>'ROLLBACK_USER_FIXTURE','password'=>'ROLLBACK_PASSWORD_FIXTURE','data_de_vencimento'=>'2027-04-01'];
$rollbackRest=static fn(): array => ['data'=>['id'=>778]+$rollbackMain];
$pdo->exec("CREATE FUNCTION fail_global_client_status() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN IF NEW.id=1100 THEN RAISE EXCEPTION ''TEST_ONLY_ROLLBACK''; END IF; RETURN NEW; END'; CREATE TRIGGER fail_global_client_status BEFORE UPDATE OF ativo ON clientes FOR EACH ROW EXECUTE FUNCTION fail_global_client_status()");
$rollbackApplyContext=['event_key'=>hash('sha256','rollback-first-apply'),'customer_id'=>778,'ordering_trusted'=>false,'reconcile_current_rest'=>true,'rest_confirmation'=>$rollbackRest];
$pdo->exec('SET ROLE topgestor_test_restricted');$rollbackFailure=$globalProcessor->process($rollbackMain,$rollbackApplyContext,'write');$pdo->exec('RESET ROLE');
topgestorPgResultOk($rollbackFailure['status']==='falha'&&$rollbackFailure['writes_executed']===0,'falha PostgreSQL posterior reverte toda a transacao',$rollbackFailure);
topgestorPgOk($pdo->query("SELECT vencimento::text FROM sistemas WHERE id=1100")->fetchColumn()==='2027-01-01','rollback preserva vencimento original');
topgestorPgOk((int)$pdo->query("SELECT COUNT(*) FROM topgestor_webhook_eventos WHERE delivery_hmac='".$rollbackApplyContext['event_key']."'")->fetchColumn()===0,'rollback remove reserva e historico incompletos');
$pdo->exec('DROP TRIGGER fail_global_client_status ON clientes; DROP FUNCTION fail_global_client_status()');

$serialized=json_encode([$simulation,$duplicate,$recovered,$abaRecovery,$pdo->query('SELECT delivery_hmac,credential_hmac,status FROM topgestor_webhook_eventos')->fetchAll()]);
foreach(['USUARIO_EXATO_FIXTURE','SENHA_EXATA_FIXTURE','OUTRA_SENHA_FIXTURE'] as $secret)topgestorPgOk(is_string($serialized)&&!str_contains($serialized,$secret),'resultados e historico nao expõem credenciais');
topgestorPgOk((int)$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_name IN ('topgestor_webhook_eventos','topgestor_webhook_resultados') AND column_name IN ('usuario','senha','token','assinatura')")->fetchColumn()===0,'schema persistente nao possui colunas de credenciais ou assinatura');

$pdo->exec(<<<'SQL'
REVOKE USAGE,SELECT ON SEQUENCE public.topgestor_webhook_eventos_id_seq,public.topgestor_webhook_resultados_id_seq FROM topgestor_test_restricted;
REVOKE SELECT,INSERT,UPDATE ON public.topgestor_webhook_eventos,public.topgestor_webhook_resultados FROM topgestor_test_restricted;
REVOKE SELECT ON public.topmaster_sistema_vencimento_versoes FROM topgestor_test_restricted;
REVOKE SELECT (id,cliente_id,usuario,senha,vencimento), UPDATE (vencimento) ON public.sistemas FROM topgestor_test_restricted;
REVOKE SELECT (id,ativo), UPDATE (ativo) ON public.clientes FROM topgestor_test_restricted;
REVOKE USAGE ON SCHEMA public FROM topgestor_test_restricted;
DROP ROLE topgestor_test_restricted;
SQL);

fwrite(STDOUT,"TOPGESTOR_WEBHOOK_POSTGRES18_TEST_PASS\n");
