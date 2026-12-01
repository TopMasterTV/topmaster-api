#!/bin/sh
set -eu

php -r '
$url = getenv("DATABASE_URL");
$parts = is_string($url) ? parse_url($url) : false;
$database = is_array($parts) ? ltrim((string)($parts["path"] ?? ""), "/") : "";
if (getenv("TOPGESTOR_TEST_ISOLATED") !== "1"
    || $database !== "topmaster_vencimento_versoes_test") {
    fwrite(STDERR, "ISOLATED_DATABASE_REQUIRED\n");
    exit(64);
}
'

php -l top_gestor_webhook_probe/src/Probe.php
php -l top_gestor_webhook_probe/src/TopGestorPostgresProcessor.php
php -l top_gestor_webhook_probe/src/TopGestorControlledRecovery.php
php -l top_gestor_webhook_probe/public/index.php
php -l top_gestor_webhook_probe/tests/run.php
php -l excluir_cliente.php
php -l excluir_cliente_service.php
php -l sistema_vencimento_persistencia.php
php -l atualizacao_automatica_executor.php
php -l tests/atualizacao_automatica_postgres18_integration_test.php
php -l tests/topmaster_sistema_vencimento_versoes_postgres18_integration_test.php
php -l tests/topgestor_webhook_postgres18_integration_test.php
php -l tests/excluir_cliente_topgestor_postgres18_integration_test.php

php top_gestor_webhook_probe/tests/run.php
php tests/atualizacao_automatica_postgres18_integration_test.php
php tests/topmaster_sistema_vencimento_versoes_postgres18_integration_test.php
php tests/topgestor_webhook_postgres18_integration_test.php
php tests/excluir_cliente_topgestor_postgres18_integration_test.php

exec php -S "0.0.0.0:${PORT:-10000}" -t tests/topgestor_render/public
