BEGIN;

CREATE TABLE IF NOT EXISTS public.topgestor_sincronizacoes_adicionais (
    id BIGSERIAL PRIMARY KEY,
    delivery_hmac CHAR(64) NOT NULL,
    access_hmac CHAR(64) NOT NULL,
    topgestor_customer_id BIGINT NOT NULL,
    topgestor_access_id VARCHAR(120),
    sistema_id INTEGER NOT NULL,
    cliente_id INTEGER NOT NULL,
    provedor VARCHAR(150) NOT NULL DEFAULT 'SEM_PROVEDOR',
    provider_hmac CHAR(64),
    consulta_iniciada_em TIMESTAMPTZ,
    status VARCHAR(20) NOT NULL DEFAULT 'pendente',
    tentativas SMALLINT NOT NULL DEFAULT 0,
    disponivel_em TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    bloqueado_em TIMESTAMPTZ,
    iniciado_em TIMESTAMPTZ,
    finalizado_em TIMESTAMPTZ,
    vencimento_anterior DATE,
    vencimento_novo DATE,
    versao_anterior BIGINT,
    versao_resultante BIGINT,
    codigo_falha VARCHAR(80),
    criado_em TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    atualizado_em TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT uq_topgestor_sincronizacao_adicional
        UNIQUE (delivery_hmac, access_hmac, sistema_id),
    CONSTRAINT ck_topgestor_sincronizacao_delivery
        CHECK (delivery_hmac ~ '^[a-f0-9]{64}$'),
    CONSTRAINT ck_topgestor_sincronizacao_access
        CHECK (access_hmac ~ '^[a-f0-9]{64}$'),
    CONSTRAINT ck_topgestor_sincronizacao_provider
        CHECK (provider_hmac IS NULL OR provider_hmac ~ '^[a-f0-9]{64}$'),
    CONSTRAINT ck_topgestor_sincronizacao_status
        CHECK (status IN ('pendente','executando','concluido','falhou')),
    CONSTRAINT ck_topgestor_sincronizacao_tentativas
        CHECK (tentativas BETWEEN 0 AND 3)
);

CREATE INDEX IF NOT EXISTS idx_topgestor_sincronizacoes_fila
    ON public.topgestor_sincronizacoes_adicionais (disponivel_em, id)
    WHERE status = 'pendente';

CREATE INDEX IF NOT EXISTS idx_topgestor_sincronizacoes_sistema
    ON public.topgestor_sincronizacoes_adicionais (sistema_id, criado_em DESC);

CREATE INDEX IF NOT EXISTS idx_topgestor_sincronizacoes_provider
    ON public.topgestor_sincronizacoes_adicionais (provider_hmac, consulta_iniciada_em DESC)
    WHERE provider_hmac IS NOT NULL;

COMMENT ON TABLE public.topgestor_sincronizacoes_adicionais IS
    'Fila e historico sanitizado da sincronizacao sob demanda de acessos adicionais do Top Gestor.';
COMMENT ON COLUMN public.topgestor_sincronizacoes_adicionais.access_hmac IS
    'HMAC do par usuario e senha; credenciais nunca sao persistidas nesta fila.';
COMMENT ON COLUMN public.topgestor_sincronizacoes_adicionais.sistema_id IS
    'Identificador historico e operacional do sistema, sem FK para preservar auditoria apos exclusao.';

REVOKE ALL ON TABLE public.topgestor_sincronizacoes_adicionais FROM PUBLIC;
REVOKE ALL ON SEQUENCE public.topgestor_sincronizacoes_adicionais_id_seq FROM PUBLIC;

COMMIT;
