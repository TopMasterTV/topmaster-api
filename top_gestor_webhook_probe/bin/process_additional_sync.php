<?php

declare(strict_types=1);

require_once dirname(__DIR__).'/src/TopGestorPostgresProcessor.php';
require_once dirname(__DIR__).'/src/TopGestorAdditionalSyncScope.php';
require_once dirname(__DIR__).'/src/TopGestorAdditionalSyncWorker.php';

$applicationRoot = dirname(__DIR__);
if (!is_file($applicationRoot.'/sistema_vencimento_persistencia.php')) {
    $applicationRoot = dirname(__DIR__, 2);
}
require_once $applicationRoot.'/sistema_vencimento_persistencia.php';
require_once $applicationRoot.'/atualizacao_automatica_executor.php';

$databaseUrl = getenv('TOPGESTOR_DATABASE_URL');
$credentialKey = getenv('TOPGESTOR_CREDENTIAL_HMAC_KEY');
$scopeConfiguration = getenv('TOPGESTOR_ADDITIONAL_SYNC_SCOPE');
$limitRaw = getenv('TOPGESTOR_ADDITIONAL_SYNC_BATCH_LIMIT');
$limit = is_string($limitRaw) && ctype_digit($limitRaw) ? (int)$limitRaw : 10;
if (!is_string($databaseUrl) || trim($databaseUrl) === ''
    || !is_string($credentialKey) || strlen($credentialKey) < 32
    || !is_string($scopeConfiguration) || trim($scopeConfiguration) === '') {
    fwrite(STDERR, "ADDITIONAL_SYNC_CONFIGURATION_INVALID\n");
    exit(1);
}

try {
    $pdo = TopGestorRestrictedPdoFactory::connect(trim($databaseUrl));
    $worker = new TopGestorAdditionalSyncWorker(
        $pdo,
        new AtualizacaoAutomaticaXtreamUpdater($pdo),
        $credentialKey,
        new TopGestorAdditionalSyncScope(trim($scopeConfiguration)),
    );
    $result = $worker->run($limit);
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES).PHP_EOL);
} catch (Throwable) {
    fwrite(STDERR, "ADDITIONAL_SYNC_WORKER_FAILED\n");
    exit(1);
}
