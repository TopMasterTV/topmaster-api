<?php

declare(strict_types=1);

function gate03Assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

if (getenv('ROKU_GATE04_ISOLATED_TEST') !== '1'
    || getenv('ROKU_GATE04_CONFIRM') !== 'TOPMASTER_GATE04_TEST_ONLY') {
    throw new RuntimeException('Confirmacao dupla do GATE 04 obrigatoria');
}

$databaseUrl = getenv('DATABASE_URL');
if (!is_string($databaseUrl) || $databaseUrl === '') {
    throw new RuntimeException('DATABASE_URL isolada obrigatoria');
}

$parts = parse_url($databaseUrl);
$scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
$host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
$databaseName = ltrim((string) ($parts['path'] ?? ''), '/');
$databaseUser = rawurldecode((string) ($parts['user'] ?? ''));
$databasePassword = rawurldecode((string) ($parts['pass'] ?? ''));
$databasePort = (int) ($parts['port'] ?? 5432);
$expectedHost = strtolower(trim((string) getenv('ROKU_GATE04_EXPECTED_HOST')));
$productionFingerprints = [
    'host' => 'cb235ef021cb9b63da2ed22325defd0e1b50fd2de1003d486a0bf8b6684ee6c4',
    'database' => 'de4ce78f331f85cc8509a4203a1b8c454ab90972bb54f760aa2cab566bbed2e6',
    'user' => 'e506c89c8c13607986f749f8a63316d3332521df0e8e71860faa7c0103342059',
];
if (!in_array($scheme, ['postgres', 'postgresql'], true)
    || $expectedHost === ''
    || !hash_equals($expectedHost, $host)
    || !str_ends_with($host, '.oregon-postgres.render.com')
    || $databaseName !== 'topmaster_gate03_test'
    || $databaseUser !== 'topmaster_gate03_test_user'
    || $databasePort !== 5432
    || $databasePassword === '') {
    throw new RuntimeException('DATABASE_URL isolada invalida');
}
if (hash_equals($productionFingerprints['host'], hash('sha256', $host))
    || hash_equals($productionFingerprints['database'], hash('sha256', $databaseName))
    || hash_equals($productionFingerprints['user'], hash('sha256', $databaseUser))) {
    throw new RuntimeException('Identidade de producao rejeitada');
}

$pdo = new PDO("pgsql:host={$host};port={$databasePort};dbname={$databaseName};sslmode=require", $databaseUser, $databasePassword, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$identity = $pdo->query(<<<'SQL'
    SELECT
        current_database() AS database_name,
        current_user AS database_user,
        current_setting('server_version_num')::integer AS version_number
    SQL)->fetch();
gate03Assert(is_array($identity)
    && $identity['database_name'] === 'topmaster_gate03_test'
    && $identity['database_user'] === 'topmaster_gate03_test_user'
    && (int) $identity['version_number'] >= 180000
    && (int) $identity['version_number'] < 190000,
    'Identidade PostgreSQL remota divergente');
$schema = 'roku_gate03_' . bin2hex(random_bytes(6));
gate03Assert(preg_match('/\A[a-z0-9_]+\z/', $schema) === 1, 'Schema de teste invalido');
$pdo->exec('CREATE SCHEMA ' . $schema);

try {
    $pdo->exec('SET search_path TO ' . $schema);
    $pdo->exec(<<<'SQL'
        CREATE TABLE clientes (
            id INTEGER PRIMARY KEY,
            nome TEXT NOT NULL,
            usuario TEXT NOT NULL,
            senha TEXT NOT NULL,
            plano TEXT,
            ativo BOOLEAN NOT NULL DEFAULT TRUE
        );
        CREATE TABLE cliente_tokens (
            id BIGSERIAL PRIMARY KEY,
            cliente_id INTEGER NOT NULL REFERENCES clientes(id),
            token_hash CHAR(64) NOT NULL UNIQUE,
            app_tipo VARCHAR(30) NOT NULL,
            app_version VARCHAR(30) NOT NULL,
            device_id_hash CHAR(64),
            criado_em TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
            expira_em TIMESTAMPTZ NOT NULL,
            ultimo_uso_em TIMESTAMPTZ,
            revogado_em TIMESTAMPTZ,
            motivo_revogacao VARCHAR(100)
        );
        CREATE TABLE sistemas (
            id INTEGER PRIMARY KEY,
            cliente_id INTEGER NOT NULL REFERENCES clientes(id),
            status TEXT NOT NULL,
            vencimento DATE
        );
        SQL);

    $tokens = [
        'valid' => str_repeat('1', 64),
        'expired' => str_repeat('2', 64),
        'revoked' => str_repeat('3', 64),
        'samsung' => str_repeat('4', 64),
        'username' => str_repeat('5', 64),
        'password' => str_repeat('6', 64),
        'blocked' => str_repeat('7', 64),
        'no_systems' => str_repeat('8', 64),
    ];
    for ($id = 1; $id <= 5; $id++) {
        $statement = $pdo->prepare('INSERT INTO clientes(id,nome,usuario,senha,plano,ativo) VALUES(:id,:nome,:usuario,:senha,\'mensal\',FALSE)');
        $statement->execute(['id' => $id, 'nome' => 'Cliente ' . $id, 'usuario' => 'usuario' . $id, 'senha' => 'hash' . $id]);
    }
    $insertToken = $pdo->prepare(<<<'SQL'
        INSERT INTO cliente_tokens(cliente_id,token_hash,app_tipo,app_version,criado_em,expira_em,ultimo_uso_em,revogado_em)
        VALUES(:cliente_id,:token_hash,:app_tipo,'test',clock_timestamp() - INTERVAL '10 days',clock_timestamp() + CAST(:offset AS interval),clock_timestamp(),:revogado_em)
        SQL);
    $insertToken->execute(['cliente_id'=>1,'token_hash'=>hash('sha256',$tokens['valid']),'app_tipo'=>'roku','offset'=>'10 days','revogado_em'=>null]);
    $insertToken->execute(['cliente_id'=>1,'token_hash'=>hash('sha256',$tokens['expired']),'app_tipo'=>'roku','offset'=>'-1 day','revogado_em'=>null]);
    $insertToken->execute(['cliente_id'=>1,'token_hash'=>hash('sha256',$tokens['revoked']),'app_tipo'=>'roku','offset'=>'10 days','revogado_em'=>(new DateTimeImmutable())->format(DateTimeInterface::ATOM)]);
    $insertToken->execute(['cliente_id'=>1,'token_hash'=>hash('sha256',$tokens['samsung']),'app_tipo'=>'samsung','offset'=>'10 days','revogado_em'=>null]);
    $insertToken->execute(['cliente_id'=>2,'token_hash'=>hash('sha256',$tokens['username']),'app_tipo'=>'roku','offset'=>'10 days','revogado_em'=>null]);
    $insertToken->execute(['cliente_id'=>3,'token_hash'=>hash('sha256',$tokens['password']),'app_tipo'=>'roku','offset'=>'10 days','revogado_em'=>null]);
    $insertToken->execute(['cliente_id'=>4,'token_hash'=>hash('sha256',$tokens['blocked']),'app_tipo'=>'roku','offset'=>'170 days','revogado_em'=>null]);
    $insertToken->execute(['cliente_id'=>5,'token_hash'=>hash('sha256',$tokens['no_systems']),'app_tipo'=>'roku','offset'=>'170 days','revogado_em'=>null]);
    $pdo->exec(<<<'SQL'
        INSERT INTO sistemas(id,cliente_id,status,vencimento) VALUES
            (1,4,'Expired',(CURRENT_TIMESTAMP AT TIME ZONE 'America/Sao_Paulo')::date - 1),
            (2,4,'Active',(CURRENT_TIMESTAMP AT TIME ZONE 'America/Sao_Paulo')::date),
            (3,4,'Active',(CURRENT_TIMESTAMP AT TIME ZONE 'America/Sao_Paulo')::date + 30),
            (4,4,'Expired',(CURRENT_TIMESTAMP AT TIME ZONE 'America/Sao_Paulo')::date + 30)
        SQL);

    $migration = file_get_contents(dirname(__DIR__) . '/migrations/018_roku_sessao_persistente_180_dias.sql');
    gate03Assert(is_string($migration), 'Migration 018 indisponivel');
    $pdo->exec($migration);
    $pdo->exec('SET search_path TO ' . $schema);

    $row = $pdo->query("SELECT app_tipo,revogado_em,expira_em > clock_timestamp() + INTERVAL '179 days' AS extended FROM cliente_tokens ORDER BY id")->fetchAll();
    gate03Assert($row[0]['extended'] === true, 'Token Roku valido nao foi preservado por 180 dias');
    gate03Assert($row[1]['extended'] === false, 'Token expirado foi reativado');
    gate03Assert($row[2]['revogado_em'] !== null && $row[2]['extended'] === false, 'Token revogado foi reativado');
    gate03Assert($row[3]['app_tipo'] === 'samsung' && $row[3]['extended'] === false, 'Token de outra plataforma foi alterado');

    $pdo->exec("UPDATE clientes SET nome='Nome alterado' WHERE id=2");
    gate03Assert($pdo->query('SELECT revogado_em IS NULL FROM cliente_tokens WHERE cliente_id=2')->fetchColumn() === true, 'Dado cadastral revogou token');
    $pdo->exec("UPDATE clientes SET usuario='usuario2-novo' WHERE id=2");
    gate03Assert($pdo->query("SELECT motivo_revogacao='CLIENT_CREDENTIALS_CHANGED' FROM cliente_tokens WHERE cliente_id=2")->fetchColumn() === true, 'Mudanca de usuario nao revogou token');
    $pdo->exec("UPDATE clientes SET senha='hash3-novo' WHERE id=3");
    gate03Assert($pdo->query("SELECT motivo_revogacao='CLIENT_CREDENTIALS_CHANGED' FROM cliente_tokens WHERE cliente_id=3")->fetchColumn() === true, 'Mudanca de senha nao revogou token');

    require_once dirname(__DIR__) . '/roku_token_auth.php';
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens['blocked'];
    $pdo->exec('SET search_path TO ' . $schema);
    $authentication = autenticarTokenRoku($pdo);
    gate03Assert($authentication['cliente_id'] === 4, 'Cliente com ativo=false deveria permanecer autenticado');
    $renewed = $pdo->query("SELECT expira_em > clock_timestamp() + INTERVAL '179 days' FROM cliente_tokens WHERE cliente_id=4")->fetchColumn();
    gate03Assert($renewed === true, 'Token nao foi renovado para 180 dias');

    $pdo->exec('UPDATE clientes SET roku_bloqueado_administrativamente=TRUE WHERE id=4');
    try {
        autenticarTokenRoku($pdo);
        throw new RuntimeException('Bloqueio administrativo nao foi aplicado');
    } catch (RokuAuthException $exception) {
        gate03Assert($exception->getCodigoPublico() === 'CLIENT_ADMIN_BLOCKED', 'Codigo de bloqueio administrativo incorreto');
    }
    $pdo->exec('UPDATE clientes SET roku_bloqueado_administrativamente=FALSE WHERE id=4');
    gate03Assert(autenticarTokenRoku($pdo)['cliente_id'] === 4, 'Desbloqueio administrativo falhou');

    require_once dirname(__DIR__) . '/roku_obter_contexto_xtream.php';
    $expiredSystem = $pdo->query('SELECT cliente_id, status, vencimento::text AS vencimento FROM sistemas WHERE id=1')->fetch();
    gate03Assert(is_array($expiredSystem) && (int) $expiredSystem['cliente_id'] === $authentication['cliente_id'], 'Sistema vencido nao pertence ao cliente autenticado');
    $reason = null;
    gate03Assert(!sistemaRokuEstaAutorizado($expiredSystem, $reason), 'Sistema vencido ontem obteve acesso ao conteudo');
    gate03Assert($reason === 'VENCIMENTO_EXPIRED', 'Motivo de bloqueio de conteudo incorreto');

    $todaySystem = $pdo->query('SELECT status, vencimento::text AS vencimento FROM sistemas WHERE id=2')->fetch();
    $reason = null;
    gate03Assert(is_array($todaySystem) && sistemaRokuEstaAutorizado($todaySystem, $reason), 'Sistema que vence hoje foi bloqueado antecipadamente');
    gate03Assert($reason === null, 'Sistema que vence hoje recebeu motivo de bloqueio');

    $futureActiveSystem = $pdo->query('SELECT status, vencimento::text AS vencimento FROM sistemas WHERE id=3')->fetch();
    $reason = null;
    gate03Assert(is_array($futureActiveSystem) && sistemaRokuEstaAutorizado($futureActiveSystem, $reason), 'Sistema ativo com vencimento futuro foi bloqueado');

    $futureExpiredStatusSystem = $pdo->query('SELECT status, vencimento::text AS vencimento FROM sistemas WHERE id=4')->fetch();
    $reason = null;
    gate03Assert(is_array($futureExpiredStatusSystem) && sistemaRokuEstaAutorizado($futureExpiredStatusSystem, $reason), 'Status informativo Expired antecipou o bloqueio antes do vencimento');

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens['no_systems'];
    $clientWithoutSystems = autenticarTokenRoku($pdo);
    gate03Assert($clientWithoutSystems['cliente_id'] === 5, 'Cliente sem sistemas perdeu a autenticacao');
    $systemCount = $pdo->query('SELECT COUNT(*) FROM sistemas WHERE cliente_id=5')->fetchColumn();
    gate03Assert((int) $systemCount === 0, 'Fixture de cliente sem sistemas invalida');

    $rollback = file_get_contents(dirname(__DIR__) . '/migrations/018_roku_sessao_persistente_180_dias_rollback.sql');
    gate03Assert(is_string($rollback), 'Rollback da migration 018 indisponivel');
    $pdo->exec($rollback);
    $pdo->exec('SET search_path TO ' . $schema);
    gate03Assert($pdo->query("SELECT expira_em < clock_timestamp() + INTERVAL '11 days' FROM cliente_tokens WHERE token_hash='" . hash('sha256', $tokens['valid']) . "'")->fetchColumn() === true, 'Rollback nao restaurou expiracao original preservada');
    gate03Assert($pdo->query("SELECT COUNT(*)=0 FROM information_schema.columns WHERE table_schema=current_schema() AND table_name='clientes' AND column_name='roku_bloqueado_administrativamente'")->fetchColumn() === true, 'Rollback nao removeu campo administrativo');
    gate03Assert($pdo->query("SELECT COUNT(*)=0 FROM pg_trigger WHERE tgname='trg_clientes_revogar_tokens_roku_credenciais' AND NOT tgisinternal")->fetchColumn() === true, 'Rollback nao removeu trigger');

    echo "ROKU_PERSISTENT_SESSION_POSTGRES_INTEGRATION_TEST_PASS\n";
} finally {
    $pdo->exec('SET search_path TO public');
    $pdo->exec('DROP SCHEMA ' . $schema . ' CASCADE');
}
