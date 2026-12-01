<?php

declare(strict_types=1);

require_once dirname(__DIR__).'/sistema_vencimento_persistencia.php';
require_once dirname(__DIR__).'/atualizacao_automatica_executor.php';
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
    CREATE TABLE clientes(id INTEGER PRIMARY KEY, nome TEXT NOT NULL, ativo BOOLEAN NOT NULL DEFAULT FALSE);
    CREATE TABLE provedor_blocos(id BIGINT PRIMARY KEY, nome TEXT NOT NULL);
    CREATE TABLE modelos_sistemas(id INTEGER PRIMARY KEY, nome TEXT, bloco_id BIGINT REFERENCES provedor_blocos(id));
    CREATE TABLE sistemas(
        id INTEGER PRIMARY KEY, cliente_id INTEGER NOT NULL REFERENCES clientes(id),
        modelo_id INTEGER REFERENCES modelos_sistemas(id), usuario TEXT, senha TEXT,
        url TEXT, m3u_url TEXT, status TEXT, exp_date BIGINT, vencimento DATE
    );
    INSERT INTO provedor_blocos VALUES (1,'GP'),(2,'INVICTUS'),(3,'CYBER');
    INSERT INTO modelos_sistemas VALUES (1,'GP',1),(2,'INVICTUS',2),(3,'CYBER',3);
    INSERT INTO clientes VALUES (10,'A',FALSE),(20,'B',FALSE),(30,'C',TRUE);
    INSERT INTO sistemas VALUES
      (100,10,1,'MAIN_USER','MAIN_PASS','https://gp.invalid',NULL,NULL,NULL,'2026-12-10'),
      (101,10,2,'INV_USER','INV_PASS','https://inv.invalid',NULL,NULL,NULL,'2026-12-05'),
      (102,20,2,'INV_USER','INV_PASS','https://inv-secondary.invalid',NULL,NULL,NULL,'2026-12-06'),
      (103,20,3,'INV_USER','OTHER_PASS','https://cyber.invalid',NULL,NULL,NULL,'2026-12-07'),
      (104,30,1,'GP_EXTRA','GP_EXTRA_PASS','https://gp.invalid',NULL,NULL,NULL,'2026-12-08');
    SQL);
foreach (['016_criar_topmaster_sistema_vencimento_versoes.sql','020_criar_topgestor_sincronizacoes_adicionais.sql'] as $migration) {
    $sql = file_get_contents(dirname(__DIR__).'/migrations/'.$migration);
    if (!is_string($sql)) throw new RuntimeException('Migration ausente');
    $pdo->exec($sql);
}

$key = 'TEST_ONLY_ADDITIONAL_CREDENTIAL_KEY_32_BYTES';
$enqueuer = new TopGestorPdoAdditionalSyncEnqueuer($pdo, $key);
$customer = [
    'usuario'=>'MAIN_USER', 'password'=>'MAIN_PASS',
    'accesses'=>[
        ['id'=>'inv-1','username'=>'INV_USER','password'=>'INV_PASS','due_date'=>null],
        ['id'=>'inv-duplicate','usuario'=>'INV_USER','senha'=>'INV_PASS','due_date'=>null],
        ['id'=>'main-duplicate','usuario'=>'MAIN_USER','senha'=>'MAIN_PASS'],
        ['id'=>'gp-additional','usuario'=>'GP_EXTRA','senha'=>'GP_EXTRA_PASS'],
        ['id'=>'incomplete','usuario'=>'NO_PASSWORD'],
    ],
];
$context = ['event_key'=>hash('sha256','delivery-1'), 'customer_id'=>777];
$first = $enqueuer->enqueue($customer, $context);
additionalOk($first['accesses_considered'] === 2 && $first['jobs_queued'] === 3, 'deduplica principal e pares repetidos e enfileira correspondencias globais exatas');
additionalOk((int)$pdo->query('SELECT COUNT(*) FROM topgestor_sincronizacoes_adicionais')->fetchColumn() === 3, 'fila contem somente dois Invictus globais e um GP adicional');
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
];
$worker = new TopGestorAdditionalSyncWorker($pdo, $updater, $key);
$run = $worker->run(10);
additionalOk($run === ['processed'=>3,'completed'=>2,'failed'=>1,'retried'=>0], 'falha permanente isolada nao impede sistemas seguintes');
additionalOk($pdo->query("SELECT vencimento::text FROM sistemas WHERE id=101")->fetchColumn() === '2027-01-05', 'Invictus recebe vencimento real individual');
additionalOk($pdo->query("SELECT vencimento::text FROM sistemas WHERE id=102")->fetchColumn() === '2026-12-06', 'falha preserva vencimento anterior');
additionalOk($pdo->query("SELECT vencimento::text FROM sistemas WHERE id=104")->fetchColumn() === '2027-01-10', 'GP adicional participa da sincronizacao sob demanda');
additionalOk((int)$pdo->query("SELECT COUNT(*) FROM topgestor_sincronizacoes_adicionais WHERE status='concluido' AND versao_resultante IS NOT NULL")->fetchColumn() === 2, 'historico registra versoes resultantes sem credenciais');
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
        $pdo->exec("SET LOCAL topmaster.vencimento_origem='manual'");
        $pdo->exec("UPDATE sistemas SET vencimento=DATE '2027-03-01' WHERE id=101");
    }
};
$concurrent = (new TopGestorAdditionalSyncWorker($pdo, $updater2, $key))->run(10);
additionalOk($concurrent['failed'] === 1 && $concurrent['completed'] === 1, 'conflito manual de um sistema nao impede outro trabalho individual');
additionalOk($pdo->query("SELECT vencimento::text FROM sistemas WHERE id=101")->fetchColumn() === '2027-03-01', 'alteracao manual concorrente prevalece');
additionalOk($pdo->query("SELECT vencimento::text FROM sistemas WHERE id=102")->fetchColumn() === '2027-02-06', 'outro sistema conclui com sua propria data');

fwrite(STDOUT, "TOPGESTOR_ADDITIONAL_SYNC_POSTGRES18_PASS\n");
