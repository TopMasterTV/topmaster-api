<?php

declare(strict_types=1);

require_once dirname(__DIR__).'/sistema_vencimento_persistencia.php';
require_once dirname(__DIR__).'/atualizacao_automatica_executor.php';
require_once dirname(__DIR__).'/top_gestor_webhook_probe/src/TopGestorAdditionalSyncScope.php';
require_once dirname(__DIR__).'/top_gestor_webhook_probe/src/TopGestorAdditionalSyncQueue.php';
require_once dirname(__DIR__).'/top_gestor_webhook_probe/src/TopGestorAdditionalSyncWorker.php';

function additionalOk(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FALHA: '.$message);
    fwrite(STDOUT, 'OK: '.$message.PHP_EOL);
}

final class AdditionalFakeUpdater implements AtualizacaoAutomaticaSistemaUpdater
{
    /** @var array<int,list<array<string,mixed>>> */
    public array $results = [];
    /** @var list<int> */
    public array $calls = [];
    public ?Closure $beforeReturn = null;

    public function atualizar(array $sistema): array
    {
        $id = (int)$sistema['sistema_id'];
        $this->calls[] = $id;
        if ($this->beforeReturn !== null) ($this->beforeReturn)($id);
        $queue = $this->results[$id] ?? [];
        if ($queue === []) throw new RuntimeException('TEST_RESULT_MISSING');
        $result = array_shift($queue);
        $this->results[$id] = $queue;
        return $result;
    }
}

$url = getenv('DATABASE_URL');
$parts = is_string($url) ? parse_url($url) : false;
$database = is_array($parts) ? ltrim((string)($parts['path'] ?? ''), '/') : '';
if (getenv('TOPGESTOR_TEST_ISOLATED') !== '1' || $database !== 'topmaster_vencimento_versoes_test') {
    throw new RuntimeException('Teste recusou banco nao descartavel e isolado');
}
$pdo = new PDO(
    sprintf('pgsql:host=%s;port=%d;dbname=%s', $parts['host'], (int)($parts['port'] ?? 5432), $database),
    (string)($parts['user'] ?? ''),
    (string)($parts['pass'] ?? ''),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC],
);
$pdo->exec('DROP SCHEMA public CASCADE; CREATE SCHEMA public');
$pdo->exec(<<<'SQL'
    CREATE TABLE admins(id INTEGER PRIMARY KEY);
    CREATE TABLE clientes(id INTEGER PRIMARY KEY, nome TEXT NOT NULL, ativo BOOLEAN NOT NULL DEFAULT FALSE);
    CREATE TABLE modelos_sistemas(id INTEGER PRIMARY KEY, nome TEXT);
    CREATE TABLE sistemas(
        id INTEGER PRIMARY KEY, cliente_id INTEGER NOT NULL REFERENCES clientes(id),
        modelo_id INTEGER REFERENCES modelos_sistemas(id), usuario TEXT, senha TEXT,
        url TEXT, m3u_url TEXT, status TEXT, exp_date BIGINT, vencimento DATE
    );
    SQL);
$migrationNames = [
    12=>'012_criar_provedor_blocos.sql',
    13=>'013_criar_atualizacao_automatica_config.sql',
    14=>'014_criar_administrative_refresh_tokens.sql',
    15=>'015_criar_atualizacao_automatica_execucoes.sql',
    16=>'016_criar_topmaster_sistema_vencimento_versoes.sql',
    17=>'017_criar_topgestor_webhook_eventos.sql',
    18=>'018_desvincular_historico_topgestor.sql',
    19=>'019_configurar_exclusoes_atualizacao_automatica.sql',
    20=>'020_criar_topgestor_sincronizacoes_adicionais.sql',
];
foreach ($migrationNames as $number=>$name) {
    $directory = dirname(__DIR__).'/migrations';
    $path = $directory.'/'.$name;
    $matches = glob(sprintf('%s/%03d_*.sql', $directory, $number));
    sort($matches);
    if ($matches !== [$path]) {
        throw new RuntimeException('Migration ausente, inesperada ou ambigua: '.$number);
    }
    $sql = file_get_contents($path);
    if (!is_string($sql)) throw new RuntimeException('Migration ilegivel: '.$name);
    $pdo->exec($sql);
}
$pdo->exec(<<<'SQL'
    INSERT INTO provedor_blocos(id,nome) VALUES (1,'GP'),(2,'INVICTUS'),(3,'CYBER');
    INSERT INTO modelos_sistemas(id,nome,bloco_id) VALUES (1,'GP',1),(2,'INVICTUS',2),(3,'CYBER',3);
    INSERT INTO clientes VALUES (10,'A',FALSE),(20,'B',FALSE),(30,'C',TRUE);
    INSERT INTO sistemas VALUES
      (100,10,1,'MAIN_USER','MAIN_PASS','https://gp.invalid',NULL,NULL,NULL,'2026-12-10'),
      (101,10,2,'INV_USER','INV_PASS','https://inv.invalid',NULL,NULL,NULL,'2026-12-05'),
      (102,20,2,'INV_USER','INV_PASS','https://inv-secondary.invalid',NULL,NULL,NULL,'2026-12-06'),
      (103,20,3,'INV_USER','OTHER_PASS','https://cyber.invalid',NULL,NULL,NULL,'2026-12-07'),
      (104,30,1,'GP_EXTRA','GP_EXTRA_PASS','https://gp.invalid',NULL,NULL,NULL,'2026-12-08'),
      (105,30,3,'RETRY_USER','RETRY_PASS','https://retry.invalid',NULL,NULL,NULL,'2026-12-09');
    SQL);

$key = 'TEST_ONLY_ADDITIONAL_CREDENTIAL_KEY_32_BYTES';
$enqueuer = new TopGestorPdoAdditionalSyncEnqueuer($pdo, $key);
$customer = [
    'usuario'=>'MAIN_USER', 'password'=>'MAIN_PASS',
    'accesses'=>[
        ['id'=>'inv-1','username'=>'INV_USER','password'=>'INV_PASS','due_date'=>null],
        ['id'=>'inv-duplicate','usuario'=>'INV_USER','senha'=>'INV_PASS','due_date'=>null],
        ['id'=>'main-duplicate','usuario'=>'MAIN_USER','senha'=>'MAIN_PASS'],
        ['id'=>'gp-additional','usuario'=>'GP_EXTRA','senha'=>'GP_EXTRA_PASS'],
        ['id'=>'retry-additional','usuario'=>'RETRY_USER','senha'=>'RETRY_PASS'],
        ['id'=>'incomplete','usuario'=>'NO_PASSWORD'],
    ],
];
$context = ['event_key'=>hash('sha256','delivery-1'), 'customer_id'=>777];
$first = $enqueuer->enqueue($customer, $context);
additionalOk($first['accesses_considered'] === 3 && $first['jobs_queued'] === 4, 'deduplica principal e pares repetidos e enfileira correspondencias globais exatas');
additionalOk((int)$pdo->query('SELECT COUNT(*) FROM topgestor_sincronizacoes_adicionais')->fetchColumn() === 4, 'fila contem somente correspondencias exatas, incluindo GP e retry adicionais');
additionalOk((int)$pdo->query('SELECT COUNT(*) FROM topgestor_sincronizacoes_adicionais WHERE sistema_id=103')->fetchColumn() === 0, 'senha divergente nunca e associada');
$duplicate = $enqueuer->enqueue($customer, $context);
additionalOk($duplicate['jobs_queued'] === 0, 'reentrega e idempotente por entrega acesso e sistema');

$updater = new AdditionalFakeUpdater();
$success = static fn(string $date, int $epoch): array => [
    'status'=>'atualizado', 'status_sistema'=>'Active', 'exp_date'=>$epoch,
    'vencimento_novo'=>$date, 'elegivel_novamente_em'=>'+24 hours',
];
$updater->results = [
    101=>[$success('2027-01-05', 1799107200)],
    102=>[['status'=>'falha','codigo_falha'=>'CREDENCIAIS_INCOMPLETAS']],
    104=>[$success('2027-01-10', 1799539200)],
    105=>[
        ['status'=>'falha','codigo_falha'=>'TIMEOUT_PROVEDOR'],
        $success('2027-01-09', 1799452800),
    ],
];
$worker = new TopGestorAdditionalSyncWorker($pdo, $updater, $key);
$run = $worker->run(10);
additionalOk($run === ['processed'=>4,'completed'=>2,'failed'=>1,'retried'=>1], 'falhas permanente e transitoria ficam isoladas por sistema');
additionalOk((int)$pdo->query("SELECT tentativas FROM topgestor_sincronizacoes_adicionais WHERE sistema_id=105")->fetchColumn() === 1, 'tentativa transitoria e contabilizada');
$retryScheduled = $pdo->query("SELECT disponivel_em >= criado_em + INTERVAL '50 seconds' FROM topgestor_sincronizacoes_adicionais WHERE sistema_id=105")->fetchColumn();
additionalOk(in_array($retryScheduled, [true, 1, '1', 't'], true), 'primeiro retry respeita intervalo de aproximadamente um minuto');
$pdo->exec("UPDATE topgestor_sincronizacoes_adicionais SET disponivel_em=clock_timestamp() WHERE sistema_id=105");
$retryRun = $worker->run(1);
additionalOk($retryRun === ['processed'=>1,'completed'=>1,'failed'=>0,'retried'=>0], 'retry posterior conclui somente o trabalho pendente');
additionalOk($pdo->query("SELECT vencimento::text FROM sistemas WHERE id=101")->fetchColumn() === '2027-01-05', 'Invictus recebe vencimento real individual');
additionalOk($pdo->query("SELECT vencimento::text FROM sistemas WHERE id=102")->fetchColumn() === '2026-12-06', 'falha preserva vencimento anterior');
additionalOk($pdo->query("SELECT vencimento::text FROM sistemas WHERE id=104")->fetchColumn() === '2027-01-10', 'GP adicional participa da sincronizacao sob demanda');
$history = $pdo->query(<<<'SQL'
    SELECT sistema_id, status, vencimento_anterior::text, vencimento_novo::text,
           versao_anterior, versao_resultante, codigo_falha
    FROM topgestor_sincronizacoes_adicionais
    ORDER BY sistema_id
    SQL)->fetchAll(PDO::FETCH_ASSOC);
$history = array_map(static function (array $row): array {
    $row['sistema_id'] = (int)$row['sistema_id'];
    $row['versao_anterior'] = $row['versao_anterior'] === null ? null : (int)$row['versao_anterior'];
    $row['versao_resultante'] = $row['versao_resultante'] === null ? null : (int)$row['versao_resultante'];
    return $row;
}, $history);
$expectedHistory = [
    ['sistema_id'=>101, 'status'=>'concluido', 'vencimento_anterior'=>'2026-12-05', 'vencimento_novo'=>'2027-01-05', 'versao_anterior'=>1, 'versao_resultante'=>2, 'codigo_falha'=>null],
    ['sistema_id'=>102, 'status'=>'falhou', 'vencimento_anterior'=>'2026-12-06', 'vencimento_novo'=>null, 'versao_anterior'=>1, 'versao_resultante'=>null, 'codigo_falha'=>'CREDENCIAIS_INCOMPLETAS'],
    ['sistema_id'=>104, 'status'=>'concluido', 'vencimento_anterior'=>'2026-12-08', 'vencimento_novo'=>'2027-01-10', 'versao_anterior'=>1, 'versao_resultante'=>2, 'codigo_falha'=>null],
    ['sistema_id'=>105, 'status'=>'concluido', 'vencimento_anterior'=>'2026-12-09', 'vencimento_novo'=>'2027-01-09', 'versao_anterior'=>1, 'versao_resultante'=>2, 'codigo_falha'=>null],
];
if ($history !== $expectedHistory) {
    fwrite(STDERR, 'HISTORICO_SANITIZADO='.json_encode($history, JSON_UNESCAPED_SLASHES).PHP_EOL);
}
additionalOk($history === $expectedHistory, 'historico registra vencimentos e versoes exatos de sucesso e falha');
$historyColumns = $pdo->query(<<<'SQL'
    SELECT column_name
    FROM information_schema.columns
    WHERE table_schema='public' AND table_name='topgestor_sincronizacoes_adicionais'
    ORDER BY column_name
    SQL)->fetchAll(PDO::FETCH_COLUMN);
$forbiddenHistoryColumns = array_intersect(
    $historyColumns,
    ['usuario','username','senha','password','token','url','m3u_url','credenciais'],
);
additionalOk($forbiddenHistoryColumns === [], 'historico nao possui campos de usuario senha token ou URL');
additionalOk((int)$pdo->query("SELECT ativo::int FROM clientes WHERE id=30")->fetchColumn() === 1, 'clientes.ativo e recalculado pelo mecanismo protegido');

$secondContext = ['event_key'=>hash('sha256','delivery-2'), 'customer_id'=>778];
$enqueuer->enqueue(['usuario'=>'OTHER_MAIN','password'=>'OTHER_MAIN_PASS','accesses'=>[
    ['id'=>'concurrent','usuario'=>'INV_USER','senha'=>'INV_PASS'],
]], $secondContext);
$updater2 = new AdditionalFakeUpdater();
$updater2->results = [
    101=>[$success('2027-02-05', 1801785600)],
    102=>[$success('2027-02-06', 1801872000)],
];
$updater2->beforeReturn = static function (int $id) use ($pdo): void {
    if ($id === 101) {
        $pdo->beginTransaction();
        $pdo->exec("SET LOCAL topmaster.vencimento_origem='manual'");
        $pdo->exec("UPDATE sistemas SET vencimento=DATE '2027-03-01' WHERE id=101");
        $pdo->commit();
    }
};
$worker2 = new TopGestorAdditionalSyncWorker($pdo, $updater2, $key);
$rateLimited = $worker2->run(10);
additionalOk($rateLimited === ['processed'=>2,'completed'=>0,'failed'=>0,'retried'=>2], 'intervalo minimo adia os dois hosts consultados recentemente');
$secondDelivery = $secondContext['event_key'];
$limitedStatement = $pdo->prepare(<<<'SQL'
    SELECT sistema_id, status, codigo_falha
    FROM topgestor_sincronizacoes_adicionais
    WHERE delivery_hmac=:delivery
    ORDER BY sistema_id
    SQL);
$limitedStatement->execute(['delivery'=>$secondDelivery]);
$limitedJobs = $limitedStatement->fetchAll(PDO::FETCH_ASSOC);
$expectedLimitedJobs = [
    ['sistema_id'=>101, 'status'=>'pendente', 'codigo_falha'=>'PROVIDER_MINIMUM_INTERVAL'],
    ['sistema_id'=>102, 'status'=>'pendente', 'codigo_falha'=>'PROVIDER_MINIMUM_INTERVAL'],
];
foreach ($limitedJobs as &$limitedJob) $limitedJob['sistema_id'] = (int)$limitedJob['sistema_id'];
unset($limitedJob);
if ($limitedJobs !== $expectedLimitedJobs) {
    fwrite(STDERR, 'LIMITACAO_SANITIZADA='.json_encode($limitedJobs, JSON_UNESCAPED_SLASHES).PHP_EOL);
}
additionalOk($limitedJobs === $expectedLimitedJobs, 'trabalhos limitados permanecem pendentes com codigo seguro');
$beforeRelease = $pdo->query(<<<'SQL'
    SELECT s.id, s.vencimento::text, v.versao
    FROM sistemas s
    JOIN topmaster_sistema_vencimento_versoes v ON v.sistema_id=s.id
    WHERE s.id IN (101,102)
    ORDER BY s.id
    SQL)->fetchAll(PDO::FETCH_ASSOC);
foreach ($beforeRelease as &$row) {
    $row['id'] = (int)$row['id'];
    $row['versao'] = (int)$row['versao'];
}
unset($row);
additionalOk($beforeRelease === [
    ['id'=>101, 'vencimento'=>'2027-01-05', 'versao'=>2],
    ['id'=>102, 'vencimento'=>'2026-12-06', 'versao'=>1],
], 'limitacao nao altera vencimentos nem versoes');
$pdo->exec("UPDATE topgestor_sincronizacoes_adicionais SET consulta_iniciada_em=clock_timestamp()-INTERVAL '6 seconds' WHERE consulta_iniciada_em IS NOT NULL");
$releaseStatement = $pdo->prepare(<<<'SQL'
    UPDATE topgestor_sincronizacoes_adicionais
    SET disponivel_em=clock_timestamp()
    WHERE delivery_hmac=:delivery AND status='pendente'
    SQL);
$releaseStatement->execute(['delivery'=>$secondDelivery]);
$concurrent = $worker2->run(10);
additionalOk($concurrent === ['processed'=>2,'completed'=>1,'failed'=>1,'retried'=>0], 'conflito manual de um sistema nao impede outro trabalho individual');
$finalSystems = $pdo->query(<<<'SQL'
    SELECT s.id, s.vencimento::text, v.versao, v.origem
    FROM sistemas s
    JOIN topmaster_sistema_vencimento_versoes v ON v.sistema_id=s.id
    WHERE s.id IN (101,102)
    ORDER BY s.id
    SQL)->fetchAll(PDO::FETCH_ASSOC);
foreach ($finalSystems as &$row) {
    $row['id'] = (int)$row['id'];
    $row['versao'] = (int)$row['versao'];
}
unset($row);
if ($finalSystems !== [
    ['id'=>101, 'vencimento'=>'2027-03-01', 'versao'=>3, 'origem'=>'manual'],
    ['id'=>102, 'vencimento'=>'2027-02-06', 'versao'=>2, 'origem'=>'automatic'],
]) {
    fwrite(STDERR, 'SISTEMAS_FINAIS_SANITIZADOS='.json_encode($finalSystems, JSON_UNESCAPED_SLASHES).PHP_EOL);
}
additionalOk($finalSystems === [
    ['id'=>101, 'vencimento'=>'2027-03-01', 'versao'=>3, 'origem'=>'manual'],
    ['id'=>102, 'vencimento'=>'2027-02-06', 'versao'=>2, 'origem'=>'automatic'],
], 'manual prevalece e trabalho independente atualiza data versao e origem');
$finalJobsStatement = $pdo->prepare(<<<'SQL'
    SELECT sistema_id, status, versao_anterior, versao_resultante, codigo_falha
    FROM topgestor_sincronizacoes_adicionais
    WHERE delivery_hmac=:delivery
    ORDER BY sistema_id
    SQL);
$finalJobsStatement->execute(['delivery'=>$secondDelivery]);
$finalJobs = $finalJobsStatement->fetchAll(PDO::FETCH_ASSOC);
foreach ($finalJobs as &$row) {
    $row['sistema_id'] = (int)$row['sistema_id'];
    $row['versao_anterior'] = (int)$row['versao_anterior'];
    $row['versao_resultante'] = $row['versao_resultante'] === null ? null : (int)$row['versao_resultante'];
}
unset($row);
$expectedFinalJobs = [
    ['sistema_id'=>101, 'status'=>'falhou', 'versao_anterior'=>2, 'versao_resultante'=>null, 'codigo_falha'=>'CONCURRENT_UPDATE'],
    ['sistema_id'=>102, 'status'=>'concluido', 'versao_anterior'=>1, 'versao_resultante'=>2, 'codigo_falha'=>null],
];
if ($finalJobs !== $expectedFinalJobs) {
    fwrite(STDERR, 'TRABALHOS_FINAIS_SANITIZADOS='.json_encode($finalJobs, JSON_UNESCAPED_SLASHES).PHP_EOL);
}
additionalOk($finalJobs === $expectedFinalJobs, 'historico separa conflito manual e conclusao independente');

$pilotScope = new TopGestorAdditionalSyncScope('777:10');
$pilotEnqueuer = new TopGestorPdoAdditionalSyncEnqueuer($pdo, $key, $pilotScope);
$pilotContext = ['event_key'=>hash('sha256','delivery-pilot-scope'), 'customer_id'=>777];
$pilotQueued = $pilotEnqueuer->enqueue([
    'usuario'=>'PILOT_MAIN','password'=>'PILOT_MAIN_PASSWORD',
    'accesses'=>[['usuario'=>'INV_USER','senha'=>'INV_PASS']],
], $pilotContext);
additionalOk($pilotQueued === ['accesses_considered'=>1,'jobs_queued'=>1],
    'enfileirador piloto restringe correspondencia global ao cliente local vinculado');
$pilotSystemIds = $pdo->prepare(<<<'SQL'
    SELECT sistema_id FROM topgestor_sincronizacoes_adicionais
    WHERE delivery_hmac=:delivery ORDER BY sistema_id
    SQL);
$pilotSystemIds->execute(['delivery'=>$pilotContext['event_key']]);
additionalOk(array_map('intval',$pilotSystemIds->fetchAll(PDO::FETCH_COLUMN)) === [101],
    'enfileirador piloto nao cria trabalho para outro cliente com credenciais iguais');

$outsideContext = ['event_key'=>hash('sha256','delivery-outside-scope'), 'customer_id'=>778];
$enqueuer->enqueue([
    'usuario'=>'OUTSIDE_MAIN','password'=>'OUTSIDE_MAIN_PASSWORD',
    'accesses'=>[['usuario'=>'INV_USER','senha'=>'INV_PASS']],
], $outsideContext);
$pdo->exec("UPDATE topgestor_sincronizacoes_adicionais SET consulta_iniciada_em=clock_timestamp()-INTERVAL '6 seconds' WHERE consulta_iniciada_em IS NOT NULL");
$pilotUpdater = new AdditionalFakeUpdater();
$pilotUpdater->results = [101=>[$success('2027-04-01', 1806537600)]];
$pilotWorker = new TopGestorAdditionalSyncWorker($pdo, $pilotUpdater, $key, $pilotScope);
$pilotRun = $pilotWorker->run(10);
additionalOk($pilotRun === ['processed'=>1,'completed'=>1,'failed'=>0,'retried'=>0]
    && $pilotUpdater->calls === [101], 'worker piloto processa somente o escopo externo e local autorizado');
$outsidePending = $pdo->prepare(<<<'SQL'
    SELECT COUNT(*) FROM topgestor_sincronizacoes_adicionais
    WHERE delivery_hmac=:delivery AND status='pendente'
    SQL);
$outsidePending->execute(['delivery'=>$outsideContext['event_key']]);
additionalOk((int)$outsidePending->fetchColumn()===2,
    'worker piloto deixa trabalhos externos ao escopo intocados e pendentes');

fwrite(STDOUT, "TOPGESTOR_ADDITIONAL_SYNC_POSTGRES18_PASS\n");
