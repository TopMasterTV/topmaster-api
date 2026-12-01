<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/excluir_cliente_service.php';
require_once dirname(__DIR__) . '/top_gestor_webhook_probe/src/TopGestorPostgresProcessor.php';

function exclusaoTopGestorOk(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FALHA: '.$message);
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
CREATE TABLE clientes(id INTEGER PRIMARY KEY,nome TEXT NOT NULL,ativo BOOLEAN NOT NULL DEFAULT TRUE);
CREATE TABLE sistemas(
    id INTEGER PRIMARY KEY,
    cliente_id INTEGER NOT NULL REFERENCES clientes(id) ON DELETE CASCADE,
    usuario TEXT NOT NULL,
    senha TEXT NOT NULL,
    vencimento DATE,
    marcador TEXT
);
SQL);
foreach(['016_criar_topmaster_sistema_vencimento_versoes.sql','017_criar_topgestor_webhook_eventos.sql','018_desvincular_historico_topgestor.sql'] as $file){
    $sql=file_get_contents(dirname(__DIR__).'/migrations/'.$file);
    if(!is_string($sql))throw new RuntimeException('Migration ausente: '.$file);
    $pdo->exec($sql);
}

exclusaoTopGestorOk((int)$pdo->query("SELECT COUNT(*) FROM pg_constraint WHERE conrelid='topgestor_webhook_resultados'::regclass AND contype='f' AND confrelid IN ('clientes'::regclass,'sistemas'::regclass)")->fetchColumn()===0,'migration remove somente vinculos historicos com clientes e sistemas');
exclusaoTopGestorOk((int)$pdo->query("SELECT COUNT(*) FROM pg_constraint WHERE conrelid='topgestor_webhook_resultados'::regclass AND contype='f' AND confrelid='topgestor_webhook_eventos'::regclass")->fetchColumn()===1,'migration preserva integridade entre resultados e eventos');

$pdo->exec(<<<'SQL'
INSERT INTO clientes(id,nome,ativo) VALUES
    (2000,'CLIENTE EXCLUIR',TRUE),
    (2001,'CLIENTE COMPARTILHADO',TRUE),
    (2002,'CLIENTE PRESERVADO',TRUE);
INSERT INTO sistemas(id,cliente_id,usuario,senha,vencimento,marcador) VALUES
    (2100,2000,'SHARED_USER','SHARED_PASSWORD','2099-01-01','historico'),
    (2101,2000,'OTHER_USER','OTHER_PASSWORD','2099-01-01','segundo-sistema'),
    (2200,2001,'SHARED_USER','SHARED_PASSWORD','2099-01-01','sobrevivente'),
    (2300,2002,'PRESERVED_USER','PRESERVED_PASSWORD','2099-07-01','intocado');
SQL);

$key='TEST_ONLY_CREDENTIAL_HMAC_KEY_32_BYTES_MINIMUM';
$processor=new TopGestorPdoWebhookProcessor($pdo,$key,[],true);
$shared=['usuario'=>'SHARED_USER','password'=>'SHARED_PASSWORD','data_de_vencimento'=>'2099-03-01'];
$sharedRest=static fn(): array => ['data'=>['id'=>9001]+$shared];
$context=static fn(string $name,callable $rest): array => ['event_key'=>hash('sha256',$name),'customer_id'=>9001,'ordering_trusted'=>false,'reconcile_current_rest'=>true,'rest_confirmation'=>$rest];
$baseline=$processor->process($shared,$context('delete-shared-baseline',$sharedRest),'write');
exclusaoTopGestorOk($baseline['status']==='aplicado'&&$baseline['matched_count']===2&&$baseline['writes_executed']===2,'primeiro webhook aplica credenciais compartilhadas para todos os clientes');
$applyContext=$context('delete-shared-apply',$sharedRest);
$applied=$processor->process($shared,$applyContext,'write');
exclusaoTopGestorOk($applied['status']==='aplicado'&&$applied['matched_count']===2&&$applied['writes_executed']===0,'confirmacao seguinte preserva sistemas ja atualizados com usuario e senha identicos');
$duplicate=$processor->process($shared,$applyContext,'write');
exclusaoTopGestorOk(($duplicate['code']??null)==='EVENT_DUPLICATE'&&$duplicate['writes_executed']===0,'evento repetido permanece idempotente');
$historyBefore=(int)$pdo->query('SELECT COUNT(*) FROM topgestor_webhook_resultados WHERE sistema_id IN (2100,2200)')->fetchColumn();
exclusaoTopGestorOk($historyBefore===4,'historico compartilhado existe antes da exclusao');

exclusaoTopGestorOk(excluirClienteFisicamente($pdo,2000),'exclusao fisica transacional conclui para cliente com historico');
exclusaoTopGestorOk((int)$pdo->query('SELECT COUNT(*) FROM clientes WHERE id=2000')->fetchColumn()===0,'cliente foi excluido fisicamente');
exclusaoTopGestorOk((int)$pdo->query('SELECT COUNT(*) FROM sistemas WHERE cliente_id=2000')->fetchColumn()===0,'todos os sistemas do cliente foram excluidos por cascade');
exclusaoTopGestorOk((int)$pdo->query('SELECT COUNT(*) FROM topgestor_webhook_resultados WHERE sistema_id=2100 AND cliente_id=2000')->fetchColumn()===2,'historico do cliente excluido preserva IDs de auditoria');
exclusaoTopGestorOk((int)$pdo->query('SELECT COUNT(*) FROM topgestor_webhook_resultados WHERE sistema_id=2200 AND cliente_id=2001')->fetchColumn()===2,'historico do outro cliente no mesmo fluxo permanece intacto');
exclusaoTopGestorOk((int)$pdo->query('SELECT COUNT(*) FROM sistemas WHERE id IN (2200,2300)')->fetchColumn()===2,'exclusao nao afeta sistemas de outros clientes');

$shared['data_de_vencimento']='2099-04-01';$sharedRest2=static fn(): array => ['data'=>['id'=>9001]+$shared];
$afterDelete=$processor->process($shared,$context('delete-shared-after',$sharedRest2),'write');
exclusaoTopGestorOk($afterDelete['status']==='aplicado'&&$afterDelete['matched_count']===1&&$afterDelete['writes_executed']===1,'cliente excluido nao participa e credencial compartilhada continua renovando sobrevivente');
exclusaoTopGestorOk($pdo->query("SELECT vencimento::text FROM sistemas WHERE id=2200")->fetchColumn()==='2099-04-01'&&$pdo->query("SELECT vencimento::text FROM sistemas WHERE id=2300")->fetchColumn()==='2099-07-01','renovacao preserva sistemas nao correspondentes');

$future=['usuario'=>'FUTURE_USER','password'=>'FUTURE_PASSWORD','data_de_vencimento'=>'2099-05-01'];
$futureRest=static fn(): array => ['data'=>['id'=>9002]+$future];
$futureContext=static fn(string $name): array => ['event_key'=>hash('sha256',$name),'customer_id'=>9002,'ordering_trusted'=>false,'reconcile_current_rest'=>true,'rest_confirmation'=>$futureRest];
$noMatch=$processor->process($future,$futureContext('future-no-match'),'write');
exclusaoTopGestorOk($noMatch['status']==='sem_correspondencia'&&$noMatch['writes_executed']===0,'renovacao sem correspondencia nao modifica cadastros');
$pdo->exec("INSERT INTO clientes(id,nome) VALUES(2003,'CADASTRO FUTURO'); INSERT INTO sistemas(id,cliente_id,usuario,senha,vencimento,marcador) VALUES(2400,2003,'FUTURE_USER','FUTURE_PASSWORD','2099-02-01','futuro')");
$futureBaseline=$processor->process($future,$futureContext('future-baseline'),'write');
exclusaoTopGestorOk($futureBaseline['status']==='aplicado'&&$futureBaseline['matched_count']===1&&$futureBaseline['writes_executed']===1,'primeiro webhook do cadastro posterior aplica o baseline operacional bloqueado');
$futureApplied=$processor->process($future,$futureContext('future-apply'),'write');
exclusaoTopGestorOk($futureApplied['status']==='aplicado'&&$futureApplied['writes_executed']===0&&$pdo->query("SELECT vencimento::text FROM sistemas WHERE id=2400")->fetchColumn()==='2099-05-01','cadastro posterior permanece consistente nas confirmacoes seguintes');

$pdo->exec("INSERT INTO clientes(id,nome) VALUES(2004,'ROLLBACK DELETE'); INSERT INTO sistemas(id,cliente_id,usuario,senha,vencimento,marcador) VALUES(2500,2004,'ROLLBACK_USER','ROLLBACK_PASSWORD','2099-06-01','rollback')");
$pdo->exec("CREATE FUNCTION fail_client_delete() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN IF OLD.id=2004 THEN RAISE EXCEPTION ''TEST_ONLY_DELETE_ROLLBACK''; END IF; RETURN OLD; END'; CREATE TRIGGER fail_client_delete BEFORE DELETE ON clientes FOR EACH ROW EXECUTE FUNCTION fail_client_delete()");
$rollbackObserved=false;try{excluirClienteFisicamente($pdo,2004);}catch(Throwable){$rollbackObserved=true;}
exclusaoTopGestorOk($rollbackObserved,'falha de exclusao e propagada pelo servico');
exclusaoTopGestorOk((int)$pdo->query('SELECT COUNT(*) FROM clientes WHERE id=2004')->fetchColumn()===1&&(int)$pdo->query('SELECT COUNT(*) FROM sistemas WHERE id=2500')->fetchColumn()===1,'falha reverte integralmente cliente e sistemas');

fwrite(STDOUT,"EXCLUIR_CLIENTE_TOPGESTOR_POSTGRES18_TEST_PASS\n");
