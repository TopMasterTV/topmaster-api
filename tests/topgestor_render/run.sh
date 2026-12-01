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
php -l top_gestor_webhook_probe/src/TopGestorAdditionalSyncQueue.php
php -l top_gestor_webhook_probe/src/TopGestorAdditionalSyncWorker.php
php -l top_gestor_webhook_probe/public/index.php
php -l top_gestor_webhook_probe/tests/run.php
php -l excluir_cliente.php
php -l excluir_cliente_service.php
php -l sistema_vencimento_persistencia.php
php -l atualizacao_automatica_executor.php
php -l atualizar_sistemas_cliente.php
php -l atualizar_status_sistemas.php
php -l tests/atualizacao_automatica_contract_test.php
php -l tests/atualizacao_automatica_executor_contract_test.php
php -l tests/atualizacao_automatica_executor_test.php
php -l tests/atualizacao_automatica_historico_contract_test.php
php -l tests/atualizacao_automatica_historico_repository_test.php
php -l tests/atualizacao_automatica_repository_test.php
php -l tests/atualizacao_automatica_xtream_updater_test.php
php -l tests/atualizar_status_sistemas_security_test.php
php -l tests/atualizacao_automatica_postgres18_integration_test.php
php -l tests/atualizacao_automatica_historico_postgres18_integration_test.php
php -l tests/topmaster_sistema_vencimento_versoes_postgres18_integration_test.php
php -l tests/topgestor_webhook_postgres18_integration_test.php
php -l tests/excluir_cliente_topgestor_postgres18_integration_test.php
php -l tests/topgestor_additional_sync_postgres18_integration_test.php

for rodada in 1 2; do
  echo "POSTGRES18_ISOLATED_SUITE_RUN_${rodada}_START"
  php top_gestor_webhook_probe/tests/run.php
  php tests/atualizacao_automatica_contract_test.php
  php tests/atualizacao_automatica_executor_contract_test.php
  php tests/atualizacao_automatica_executor_test.php
  php tests/atualizacao_automatica_historico_contract_test.php
  php tests/atualizacao_automatica_historico_repository_test.php
  php tests/atualizacao_automatica_repository_test.php
  php tests/atualizacao_automatica_xtream_updater_test.php
  php tests/atualizar_status_sistemas_security_test.php
  php tests/atualizacao_automatica_postgres18_integration_test.php
  php tests/atualizacao_automatica_historico_postgres18_integration_test.php
  php tests/topmaster_sistema_vencimento_versoes_postgres18_integration_test.php
  php tests/topgestor_webhook_postgres18_integration_test.php
  php tests/excluir_cliente_topgestor_postgres18_integration_test.php
  php tests/topgestor_additional_sync_postgres18_integration_test.php
  echo "POSTGRES18_ISOLATED_SUITE_RUN_${rodada}_PASS"
done

exec php -S "0.0.0.0:${PORT:-10000}" -t tests/topgestor_render/public
