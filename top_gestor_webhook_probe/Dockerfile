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
    && php -l /app/tests/run.php \
    && php /app/tests/run.php \
    && test "$(TOPGESTOR_DATABASE_URL= TOPGESTOR_CREDENTIAL_HMAC_KEY= TOPGESTOR_ADDITIONAL_SYNC_SCOPE= php /app/bin/process_additional_sync.php 2>&1 || true)" = "ADDITIONAL_SYNC_CONFIGURATION_INVALID" \
    && rm -rf /app/tests

RUN addgroup -S probe \
    && adduser -S -G probe probe \
    && chown -R probe:probe /app

USER probe
EXPOSE 10000
CMD ["sh", "-c", "php -S 0.0.0.0:${PORT:-10000} -t public public/index.php"]
