BEGIN;

CREATE TABLE IF NOT EXISTS public.topgestor_webhook_eventos (
    id BIGSERIAL PRIMARY KEY,
    delivery_hmac CHAR(64) NOT NULL UNIQUE,
    credential_hmac CHAR(64) NOT NULL,
    evento VARCHAR(80) NOT NULL,
    topgestor_customer_id BIGINT NOT NULL,
    vencimento_confirmado DATE NOT NULL,
    ocorrido_em TIMESTAMPTZ,
    ordenacao_confiavel BOOLEAN NOT NULL DEFAULT FALSE,
    modo VARCHAR(20) NOT NULL DEFAULT 'simulate',
    status VARCHAR(30) NOT NULL DEFAULT 'confirmado',
    total_correspondencias INTEGER NOT NULL DEFAULT 0,
    total_atualizados INTEGER NOT NULL DEFAULT 0,
    total_conflitos INTEGER NOT NULL DEFAULT 0,
    codigo_falha VARCHAR(80),
    criado_em TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    atualizado_em TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT ck_topgestor_evento_delivery_hmac CHECK (delivery_hmac ~ '^[a-f0-9]{64}$'),
    CONSTRAINT ck_topgestor_evento_credential_hmac CHECK (credential_hmac ~ '^[a-f0-9]{64}$'),
    CONSTRAINT ck_topgestor_evento_modo CHECK (modo IN ('simulate', 'write')),
    CONSTRAINT ck_topgestor_evento_status CHECK (
        status IN ('confirmado','simulado','aplicando','aplicado','sem_correspondencia','conflito','falhou')
    ),
    CONSTRAINT ck_topgestor_evento_totais CHECK (
        total_correspondencias >= 0 AND total_atualizados >= 0 AND total_conflitos >= 0
    )
);

CREATE INDEX IF NOT EXISTS idx_topgestor_eventos_credencial_ordem
    ON public.topgestor_webhook_eventos (credential_hmac, ocorrido_em DESC, id DESC);

CREATE TABLE IF NOT EXISTS public.topgestor_webhook_resultados (
    id BIGSERIAL PRIMARY KEY,
    evento_id BIGINT NOT NULL REFERENCES public.topgestor_webhook_eventos (id) ON DELETE CASCADE,
    sistema_id INTEGER NOT NULL REFERENCES public.sistemas (id) ON DELETE RESTRICT,
    cliente_id INTEGER NOT NULL REFERENCES public.clientes (id) ON DELETE RESTRICT,
    baseline_versao BIGINT NOT NULL,
    baseline_vencimento DATE,
    vencimento_confirmado DATE NOT NULL,
    versao_resultante BIGINT,
    resultado VARCHAR(40) NOT NULL,
    observado_em TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    aplicado_em TIMESTAMPTZ,
    CONSTRAINT uq_topgestor_resultado_evento_sistema UNIQUE (evento_id, sistema_id),
    CONSTRAINT ck_topgestor_resultado_baseline CHECK (baseline_versao >= 1),
    CONSTRAINT ck_topgestor_resultado_status CHECK (
        resultado IN ('simulado','sem_alteracao','preservado_mais_recente','conflito','atualizado','falha')
    )
);

CREATE INDEX IF NOT EXISTS idx_topgestor_resultados_sistema
    ON public.topgestor_webhook_resultados (sistema_id, observado_em DESC);

REVOKE ALL ON TABLE public.topgestor_webhook_eventos FROM PUBLIC;
REVOKE ALL ON TABLE public.topgestor_webhook_resultados FROM PUBLIC;
REVOKE ALL ON SEQUENCE public.topgestor_webhook_eventos_id_seq FROM PUBLIC;
REVOKE ALL ON SEQUENCE public.topgestor_webhook_resultados_id_seq FROM PUBLIC;

COMMIT;
