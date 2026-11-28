BEGIN;

CREATE TABLE IF NOT EXISTS public.topmaster_sistema_vencimento_versoes (
    sistema_id INTEGER PRIMARY KEY,
    versao BIGINT NOT NULL,
    vencimento DATE,
    atualizado_em TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    origem VARCHAR(30) NOT NULL DEFAULT 'unknown/manual',
    CONSTRAINT fk_topmaster_vencimento_versao_sistema
        FOREIGN KEY (sistema_id) REFERENCES public.sistemas (id) ON DELETE CASCADE,
    CONSTRAINT ck_topmaster_vencimento_versao_positiva CHECK (versao >= 1),
    CONSTRAINT ck_topmaster_vencimento_versao_origem CHECK (
        origem IN ('unknown/manual', 'manual', 'automatic', 'topgestor')
    )
);

CREATE OR REPLACE FUNCTION public.topmaster_registrar_versao_vencimento()
RETURNS TRIGGER
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, public
AS $function$
DECLARE
    origem_solicitada TEXT;
    origem_segura VARCHAR(30);
BEGIN
    origem_solicitada := current_setting('topmaster.vencimento_origem', true);
    origem_segura := CASE
        WHEN origem_solicitada IN ('manual', 'automatic', 'topgestor')
            THEN origem_solicitada
        ELSE 'unknown/manual'
    END;

    INSERT INTO public.topmaster_sistema_vencimento_versoes (
        sistema_id,
        versao,
        vencimento,
        atualizado_em,
        origem
    ) VALUES (
        NEW.id,
        1,
        NEW.vencimento,
        clock_timestamp(),
        origem_segura
    )
    ON CONFLICT (sistema_id) DO UPDATE
    SET versao = public.topmaster_sistema_vencimento_versoes.versao + 1,
        vencimento = EXCLUDED.vencimento,
        atualizado_em = EXCLUDED.atualizado_em,
        origem = EXCLUDED.origem;

    RETURN NEW;
END;
$function$;

DROP TRIGGER IF EXISTS topmaster_sistema_vencimento_versao_trigger
    ON public.sistemas;

CREATE TRIGGER topmaster_sistema_vencimento_versao_trigger
AFTER INSERT OR UPDATE OF vencimento ON public.sistemas
FOR EACH ROW
EXECUTE FUNCTION public.topmaster_registrar_versao_vencimento();

INSERT INTO public.topmaster_sistema_vencimento_versoes (
    sistema_id,
    versao,
    vencimento,
    atualizado_em,
    origem
)
SELECT
    s.id,
    1,
    s.vencimento,
    clock_timestamp(),
    'unknown/manual'
FROM public.sistemas AS s
ON CONFLICT (sistema_id) DO NOTHING;

REVOKE ALL ON FUNCTION public.topmaster_registrar_versao_vencimento() FROM PUBLIC;
REVOKE ALL ON TABLE public.topmaster_sistema_vencimento_versoes FROM PUBLIC;

COMMIT;
