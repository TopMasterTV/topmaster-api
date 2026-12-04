FROM php:8.2-cli-alpine

RUN apk add --no-cache curl-dev postgresql-dev \
    && docker-php-ext-install curl pdo pdo_pgsql

WORKDIR /app
COPY top_gestor_webhook_probe/src /app/src
COPY top_gestor_webhook_probe/public /app/public
COPY top_gestor_webhook_probe/bin /app/bin
COPY top_gestor_webhook_probe/tests /app/tests
COPY sistema_vencimento_persistencia.php /app/sistema_vencimento_persistencia.php
COPY atualizacao_automatica_executor.php /app/atualizacao_automatica_executor.php
COPY sistema_atualizacao_processor.php /app/sistema_atualizacao_processor.php

RUN php -l /app/src/Probe.php \
    && php -l /app/src/TopGestorConnectionDiagnostic.php \
    && php -l /app/src/TopGestorPilotSimulation.php \
    && php -l /app/src/TopGestorPilotApplication.php \
    && php -l /app/public/index.php \
    && php -l /app/src/TopGestorPostgresProcessor.php \
    && php -l /app/src/TopGestorControlledRecovery.php \
    && php -l /app/src/TopGestorAdditionalSyncQueue.php \
    && php -l /app/src/TopGestorAdditionalSyncScope.php \
    && php -l /app/src/TopGestorAdditionalAccessDiagnostic.php \
    && php -l /app/src/TopGestorAdditionalSyncWorker.php \
    && php -l /app/bin/process_additional_sync.php \
    && php -l /app/sistema_vencimento_persistencia.php \
    && php -l /app/atualizacao_automatica_executor.php \
    && php -l /app/sistema_atualizacao_processor.php \
    && php -l /app/tests/run.php \
    && php /app/tests/run.php \
    && echo "TOP_GESTOR_BUILD_SUITE_PASS" \
    && echo "TOP_GESTOR_BUILD_WORKER_GUARD_START" \
    && worker_guard_output="$(TOPGESTOR_DATABASE_URL= TOPGESTOR_CREDENTIAL_HMAC_KEY= TOPGESTOR_ADDITIONAL_SYNC_SCOPE= php /app/bin/process_additional_sync.php 2>&1 || true)" \
    && printf 'TOP_GESTOR_BUILD_WORKER_GUARD_OUTPUT_LENGTH=%s\n' "${#worker_guard_output}" \
    && if [ "$worker_guard_output" = "ADDITIONAL_SYNC_CONFIGURATION_INVALID" ]; then \
        echo "TOP_GESTOR_BUILD_WORKER_GUARD_MATCH"; \
    else \
        echo "TOP_GESTOR_BUILD_WORKER_GUARD_MISMATCH"; \
        exit 1; \
    fi \
    && echo "TOP_GESTOR_BUILD_WORKER_GUARD_PASS" \
    && rm -rf /app/tests \
    && echo "TOP_GESTOR_BUILD_TESTS_REMOVED"

RUN addgroup -S probe \
    && adduser -S -G probe probe \
    && chown -R probe:probe /app

USER probe
EXPOSE 10000
CMD ["sh", "-c", "php -S 0.0.0.0:${PORT:-10000} -t public public/index.php"]
