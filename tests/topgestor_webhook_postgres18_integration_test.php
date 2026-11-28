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
$pdo->exec(<<<'SQL'
CREATE TABLE clientes(id INTEGER PRIMARY KEY,nome TEXT NOT NULL);
CREATE TABLE sistemas(id INTEGER PRIMARY KEY,cliente_id INTEGER NOT NULL REFERENCES clientes(id),usuario TEXT NOT NULL,senha TEXT NOT NULL,vencimento DATE,marcador TEXT);
INSERT INTO clientes VALUES(470,'CLIENTE A'),(999,'CLIENTE B');
INSERT INTO sistemas VALUES
(753,470,'USUARIO_EXATO_FIXTURE','SENHA_EXATA_FIXTURE','2026-11-30','preservar'),
(754,470,'USUARIO_EXATO_FIXTURE','OUTRA_SENHA_FIXTURE','2026-11-30','nao-alterar'),
(900,999,'USUARIO_EXATO_FIXTURE','SENHA_EXATA_FIXTURE','2026-11-30','outro-cliente');
SQL);
foreach(['016_criar_topmaster_sistema_vencimento_versoes.sql','017_criar_topgestor_webhook_eventos.sql'] as $file){$sql=file_get_contents(dirname(__DIR__).'/migrations/'.$file);if(!is_string($sql))throw new RuntimeException('Migration ausente');$pdo->exec($sql);}
topgestorPgOk((int)$pdo->query("SELECT current_setting('server_version_num')")->fetchColumn()>=180000,'processador testado em PostgreSQL 18');
topgestorPgOk((int)$pdo->query("SELECT COUNT(*) FROM information_schema.role_table_grants WHERE grantee='PUBLIC' AND table_name IN ('topmaster_sistema_vencimento_versoes','topgestor_webhook_eventos','topgestor_webhook_resultados')")->fetchColumn()===0,'tabelas de controle nao concedem acesso a PUBLIC');
$pdo->exec(<<<'SQL'
DROP ROLE IF EXISTS topgestor_test_restricted;
CREATE ROLE topgestor_test_restricted NOLOGIN;
GRANT topgestor_test_restricted TO SESSION_USER WITH INHERIT FALSE, SET TRUE;
GRANT USAGE ON SCHEMA public TO topgestor_test_restricted;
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

$serialized=json_encode([$simulation,$duplicate,$recovered,$abaRecovery,$pdo->query('SELECT delivery_hmac,credential_hmac,status FROM topgestor_webhook_eventos')->fetchAll()]);
foreach(['USUARIO_EXATO_FIXTURE','SENHA_EXATA_FIXTURE','OUTRA_SENHA_FIXTURE'] as $secret)topgestorPgOk(is_string($serialized)&&!str_contains($serialized,$secret),'resultados e historico nao expõem credenciais');
topgestorPgOk((int)$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_name IN ('topgestor_webhook_eventos','topgestor_webhook_resultados') AND column_name IN ('usuario','senha','token','assinatura')")->fetchColumn()===0,'schema persistente nao possui colunas de credenciais ou assinatura');

$pdo->exec(<<<'SQL'
REVOKE USAGE,SELECT ON SEQUENCE public.topgestor_webhook_eventos_id_seq,public.topgestor_webhook_resultados_id_seq FROM topgestor_test_restricted;
REVOKE SELECT,INSERT,UPDATE ON public.topgestor_webhook_eventos,public.topgestor_webhook_resultados FROM topgestor_test_restricted;
REVOKE SELECT ON public.topmaster_sistema_vencimento_versoes FROM topgestor_test_restricted;
REVOKE SELECT (id,cliente_id,usuario,senha,vencimento), UPDATE (vencimento) ON public.sistemas FROM topgestor_test_restricted;
REVOKE USAGE ON SCHEMA public FROM topgestor_test_restricted;
DROP ROLE topgestor_test_restricted;
SQL);

fwrite(STDOUT,"TOPGESTOR_WEBHOOK_POSTGRES18_TEST_PASS\n");
