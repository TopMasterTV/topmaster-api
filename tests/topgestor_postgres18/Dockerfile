FROM php:8.2-cli-alpine

RUN apk add --no-cache postgresql-dev \
    && docker-php-ext-install pdo pdo_pgsql

WORKDIR /workspace
COPY . /workspace

CMD ["sh", "-c", "php -l top_gestor_webhook_probe/src/TopGestorPostgresProcessor.php && php -l top_gestor_webhook_probe/src/TopGestorControlledRecovery.php && php -l excluir_cliente.php && php -l excluir_cliente_service.php && php -l tests/topmaster_sistema_vencimento_versoes_postgres18_integration_test.php && php -l tests/topgestor_webhook_postgres18_integration_test.php && php -l tests/excluir_cliente_topgestor_postgres18_integration_test.php && php -l top_gestor_webhook_probe/src/TopGestorAdditionalSyncQueue.php && php -l top_gestor_webhook_probe/src/TopGestorAdditionalSyncWorker.php && php -l tests/topgestor_additional_sync_postgres18_integration_test.php && php top_gestor_webhook_probe/tests/run.php && php tests/topmaster_sistema_vencimento_versoes_postgres18_integration_test.php && php tests/topgestor_webhook_postgres18_integration_test.php && php tests/excluir_cliente_topgestor_postgres18_integration_test.php && php tests/topgestor_additional_sync_postgres18_integration_test.php"]
