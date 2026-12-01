<?php

declare(strict_types=1);

function vencimentoVersaoOk(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FALHA: ' . $message);
    fwrite(STDOUT, 'OK: ' . $message . PHP_EOL);
}

/** @return array<string, mixed> */
function vencimentoVersao(PDO $pdo, int $systemId): array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT sistema_id, versao, vencimento::text AS vencimento, origem
        FROM public.topmaster_sistema_vencimento_versoes
        WHERE sistema_id = :sistema_id
        SQL);
    $statement->execute(['sistema_id'=>$systemId]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) throw new RuntimeException('Versao de vencimento ausente');
    return $row;
}

$databaseUrl = getenv('DATABASE_URL');
if (getenv('TOPGESTOR_TEST_ISOLATED') !== '1'
    || !is_string($databaseUrl) || $databaseUrl === '') {
    throw new RuntimeException('DATABASE_URL isolada obrigatoria');
}
$parts = parse_url($databaseUrl);
$host = (string)($parts['host'] ?? '');
$database = ltrim((string)($parts['path'] ?? ''), '/');
if ($host === '' || $database !== 'topmaster_vencimento_versoes_test') {
    throw new RuntimeException('Teste recusou banco que nao e descartavel e isolado');
}
$port = (int)($parts['port'] ?? 5432);
$user = (string)($parts['user'] ?? '');
$password = (string)($parts['pass'] ?? '');
$dsn = "pgsql:host={$host};port={$port};dbname={$database}";
$options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
$pdo = new PDO($dsn, $user, $password, $options);
$pdo->exec('DROP SCHEMA public CASCADE; CREATE SCHEMA public');
$staleRole = $pdo->query("SELECT 1 FROM pg_roles WHERE rolname='topmaster_vencimento_limited_test'")->fetchColumn();
if ($staleRole !== false) {
    $pdo->exec('DROP ROLE topmaster_vencimento_limited_test');
}
$pdo->exec(<<<'SQL'
    CREATE TABLE public.clientes (id SERIAL PRIMARY KEY, nome TEXT NOT NULL, ativo BOOLEAN NOT NULL DEFAULT TRUE);
    CREATE TABLE public.sistemas (
        id SERIAL PRIMARY KEY,
        cliente_id INTEGER NOT NULL REFERENCES public.clientes (id),
        usuario TEXT NOT NULL,
        senha TEXT NOT NULL,
        vencimento DATE,
        marcador TEXT NOT NULL
    );
    INSERT INTO public.clientes (id, nome) VALUES (1, 'CLIENTE TESTE');
    INSERT INTO public.sistemas (id, cliente_id, usuario, senha, vencimento, marcador)
    VALUES (1, 1, 'USUARIO_FIXTURE', 'SENHA_FIXTURE', DATE '2026-11-30', 'preservar');
    SQL);

$migration = file_get_contents(dirname(__DIR__) . '/migrations/016_criar_topmaster_sistema_vencimento_versoes.sql');
if (!is_string($migration)) throw new RuntimeException('Migration 016 ausente');
$brokenMigration = str_replace('COMMIT;', "SELECT instalacao_deliberadamente_invalida;\nCOMMIT;", $migration);
$installationFailed = false;
try { $pdo->exec($brokenMigration); } catch (PDOException) { $installationFailed = true; }
if ($pdo->inTransaction()) $pdo->rollBack();
vencimentoVersaoOk(
    $installationFailed
        && $pdo->query("SELECT to_regclass('public.topmaster_sistema_vencimento_versoes') IS NULL")->fetchColumn(),
    'falha durante instalacao reverte tabela, funcao, trigger e inicializacao',
);
$pdo->exec($migration);

vencimentoVersaoOk(
    (int)$pdo->query("SELECT current_setting('server_version_num')")->fetchColumn() >= 180000,
    'execucao usa PostgreSQL 18',
);
$initial = vencimentoVersao($pdo, 1);
vencimentoVersaoOk(
    (int)$initial['versao'] === 1
        && $initial['vencimento'] === '2026-11-30'
        && $initial['origem'] === 'unknown/manual',
    'registros existentes recebem baseline seguro',
);

$insert = $pdo->prepare(<<<'SQL'
    INSERT INTO public.sistemas (id, cliente_id, usuario, senha, vencimento, marcador)
    VALUES (2, 1, :usuario, :senha, DATE '2026-12-01', 'preservar-concorrencia')
    SQL);
$insert->execute(['usuario'=>'OUTRO_USUARIO_FIXTURE','senha'=>'OUTRA_SENHA_FIXTURE']);
$insertVersion = vencimentoVersao($pdo, 2);
vencimentoVersaoOk(
    (int)$insertVersion['versao'] === 1 && $insertVersion['vencimento'] === '2026-12-01',
    'INSERT cria primeira versao sem alterar vencimento',
);

$pdo->exec("UPDATE public.sistemas SET vencimento=DATE '2026-12-28' WHERE id=1");
$updated = vencimentoVersao($pdo, 1);
vencimentoVersaoOk(
    (int)$updated['versao'] === 2
        && $updated['vencimento'] === '2026-12-28'
        && $updated['origem'] === 'unknown/manual',
    'UPDATE altera data e incrementa versao com origem segura',
);

$pdo->exec("UPDATE public.sistemas SET vencimento=DATE '2026-12-28' WHERE id=1");
vencimentoVersaoOk((int)vencimentoVersao($pdo, 1)['versao'] === 3, 'UPDATE com mesma data incrementa versao');

$pdo->exec("UPDATE public.sistemas SET vencimento=DATE '2027-01-10' WHERE id=1");
$pdo->exec("UPDATE public.sistemas SET vencimento=DATE '2026-12-28' WHERE id=1");
$aba = vencimentoVersao($pdo, 1);
vencimentoVersaoOk(
    (int)$aba['versao'] === 5 && $aba['vencimento'] === '2026-12-28',
    'alteracao ABA e detectavel mesmo restaurando a data',
);

$pdo->beginTransaction();
$pdo->exec("SET LOCAL topmaster.vencimento_origem = 'automatic'");
$pdo->exec("UPDATE public.sistemas SET vencimento=DATE '2027-02-01' WHERE id=1");
$duringTransaction = vencimentoVersao($pdo, 1);
vencimentoVersaoOk(
    (int)$duringTransaction['versao'] === 6 && $duringTransaction['origem'] === 'automatic',
    'origem explicita e registrada dentro da transacao',
);
$pdo->rollBack();
$afterRollback = vencimentoVersao($pdo, 1);
vencimentoVersaoOk(
    (int)$afterRollback['versao'] === 5 && $afterRollback['vencimento'] === '2026-12-28',
    'rollback reverte sistema e versao atomicamente',
);

$pdo->beginTransaction();
$pdo->exec("SET LOCAL topmaster.vencimento_origem = 'automatic'");
$pdo->exec("UPDATE public.sistemas SET vencimento=DATE '2027-02-02' WHERE id=1");
$pdo->commit();
$automatic = vencimentoVersao($pdo, 1);
vencimentoVersaoOk(
    (int)$automatic['versao'] === 6
        && $automatic['vencimento'] === '2027-02-02'
        && $automatic['origem'] === 'automatic',
    'alteracao confirmada da rotina automatica recebe nova versao',
);

$pdo->exec("UPDATE public.sistemas SET marcador='preservado-apos-update' WHERE id=1");
vencimentoVersaoOk(
    (int)vencimentoVersao($pdo, 1)['versao'] === 6,
    'UPDATE sem mencionar vencimento nao incrementa versao',
);
$preserved = $pdo->query("SELECT cliente_id, usuario, senha, marcador FROM public.sistemas WHERE id=1")->fetch(PDO::FETCH_ASSOC);
vencimentoVersaoOk(
    is_array($preserved)
        && (int)$preserved['cliente_id'] === 1
        && $preserved['usuario'] === 'USUARIO_FIXTURE'
        && $preserved['senha'] === 'SENHA_FIXTURE'
        && $preserved['marcador'] === 'preservado-apos-update',
    'trigger preserva todas as demais colunas',
);

$secondPdo = new PDO($dsn, $user, $password, $options);
$pdo->beginTransaction();
$pdo->exec("UPDATE public.sistemas SET vencimento=DATE '2027-03-01' WHERE id=2");
$secondPdo->exec("SET lock_timeout='200ms'");
$concurrentBlocked = false;
try {
    $secondPdo->exec("UPDATE public.sistemas SET vencimento=DATE '2027-04-01' WHERE id=2");
} catch (PDOException $exception) {
    $concurrentBlocked = in_array($exception->getCode(), ['55P03','57014'], true);
}
vencimentoVersaoOk($concurrentBlocked, 'UPDATE concorrente aguarda ou falha pelo bloqueio da linha');
$pdo->commit();
$secondPdo->exec("UPDATE public.sistemas SET vencimento=DATE '2027-04-01' WHERE id=2");
$concurrent = vencimentoVersao($secondPdo, 2);
vencimentoVersaoOk(
    (int)$concurrent['versao'] === 3 && $concurrent['vencimento'] === '2027-04-01',
    'atualizacoes concorrentes confirmadas sao serializadas sem perder versao',
);

$beforeFailure = $pdo->query("SELECT vencimento::text FROM public.sistemas WHERE id=1")->fetchColumn();
$pdo->exec("UPDATE public.topmaster_sistema_vencimento_versoes SET versao=9223372036854775807 WHERE sistema_id=1");
$triggerFailed = false;
try {
    $pdo->exec("UPDATE public.sistemas SET vencimento=DATE '2027-05-01' WHERE id=1");
} catch (PDOException) {
    $triggerFailed = true;
}
$afterFailure = $pdo->query("SELECT vencimento::text FROM public.sistemas WHERE id=1")->fetchColumn();
vencimentoVersaoOk(
    $triggerFailed && $beforeFailure === $afterFailure
        && (string)vencimentoVersao($pdo, 1)['versao'] === '9223372036854775807',
    'falha no trigger reverte UPDATE sem auditoria parcial',
);
$pdo->exec('UPDATE public.topmaster_sistema_vencimento_versoes SET versao=6 WHERE sistema_id=1');

$pdo->exec('DELETE FROM public.sistemas WHERE id=2');
vencimentoVersaoOk(
    (int)$pdo->query('SELECT COUNT(*) FROM public.topmaster_sistema_vencimento_versoes WHERE sistema_id=2')->fetchColumn() === 0,
    'exclusao do sistema remove versao por integridade referencial',
);

$columns = $pdo->query(<<<'SQL'
    SELECT column_name
    FROM information_schema.columns
    WHERE table_schema='public'
      AND table_name='topmaster_sistema_vencimento_versoes'
    ORDER BY ordinal_position
    SQL)->fetchAll(PDO::FETCH_COLUMN);
vencimentoVersaoOk(
    !in_array('usuario', $columns, true) && !in_array('senha', $columns, true),
    'tabela de versoes nao armazena credenciais IPTV',
);

$pdo->exec("CREATE ROLE topmaster_vencimento_limited_test NOLOGIN");
$pdo->exec('GRANT topmaster_vencimento_limited_test TO SESSION_USER WITH INHERIT FALSE, SET TRUE');
$pdo->exec('GRANT USAGE ON SCHEMA public TO topmaster_vencimento_limited_test');
$pdo->exec('GRANT SELECT (id), UPDATE (vencimento) ON public.sistemas TO topmaster_vencimento_limited_test');
$pdo->exec('SET ROLE topmaster_vencimento_limited_test');
$directAuditDenied = false;
try { $pdo->query('SELECT * FROM public.topmaster_sistema_vencimento_versoes')->fetchAll(); }
catch (PDOException) { $directAuditDenied = true; }
$pdo->exec("UPDATE public.sistemas SET vencimento=DATE '2027-06-01' WHERE id=1");
$pdo->exec('RESET ROLE');
$limitedVersion = vencimentoVersao($pdo, 1);
vencimentoVersaoOk(
    $directAuditDenied && $limitedVersion['vencimento'] === '2027-06-01',
    'SECURITY DEFINER permite trigger sem conceder acesso direto a auditoria',
);
vencimentoVersaoOk(
    in_array($pdo->query("SELECT prosecdef FROM pg_proc WHERE oid='public.topmaster_registrar_versao_vencimento()'::regprocedure")->fetchColumn(), [true,1,'1','t'], true),
    'funcao do trigger permanece SECURITY DEFINER',
);
$pdo->exec('REVOKE SELECT (id), UPDATE (vencimento) ON public.sistemas FROM topmaster_vencimento_limited_test');
$pdo->exec('REVOKE USAGE ON SCHEMA public FROM topmaster_vencimento_limited_test');
$pdo->exec('DROP ROLE topmaster_vencimento_limited_test');

fwrite(STDOUT, "TOPMASTER_VENCIMENTO_VERSOES_POSTGRES18_TEST_PASS\n");
