BEGIN;

CREATE TABLE IF NOT EXISTS public.atualizacao_automatica_provedores_excluidos (
    bloco_id BIGINT PRIMARY KEY,
    criado_em TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT fk_atualizacao_automatica_provedor_excluido
        FOREIGN KEY (bloco_id)
        REFERENCES public.provedor_blocos (id)
        ON UPDATE RESTRICT
        ON DELETE CASCADE
);

COMMENT ON TABLE public.atualizacao_automatica_provedores_excluidos IS
    'Blocos de provedor excluidos somente da rotina automatica diaria.';

COMMIT;
