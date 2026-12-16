BEGIN;

ALTER TABLE clientes
    ADD COLUMN IF NOT EXISTS roku_bloqueado_administrativamente BOOLEAN NOT NULL DEFAULT FALSE;

CREATE OR REPLACE FUNCTION revogar_tokens_roku_ao_alterar_credenciais_cliente()
RETURNS trigger
LANGUAGE plpgsql
AS $$
BEGIN
    IF current_setting('topmaster.skip_roku_credential_revocation', true) IS DISTINCT FROM '1'
       AND (
           NEW.usuario IS DISTINCT FROM OLD.usuario
           OR NEW.senha IS DISTINCT FROM OLD.senha
       ) THEN
        UPDATE cliente_tokens
        SET
            revogado_em = clock_timestamp(),
            motivo_revogacao = 'CLIENT_CREDENTIALS_CHANGED'
        WHERE cliente_id = NEW.id
          AND app_tipo = 'roku'
          AND revogado_em IS NULL;
    END IF;

    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_clientes_revogar_tokens_roku_credenciais ON clientes;

CREATE TRIGGER trg_clientes_revogar_tokens_roku_credenciais
AFTER UPDATE OF usuario, senha ON clientes
FOR EACH ROW
EXECUTE FUNCTION revogar_tokens_roku_ao_alterar_credenciais_cliente();

CREATE TABLE IF NOT EXISTS roku_migration_018_token_expirations_backup (
    token_id BIGINT PRIMARY KEY,
    expira_em_anterior TIMESTAMPTZ NOT NULL,
    expira_em_migrado TIMESTAMPTZ,
    registrado_em TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()
);

INSERT INTO roku_migration_018_token_expirations_backup (
    token_id,
    expira_em_anterior
)
SELECT
    id,
    expira_em
FROM cliente_tokens
WHERE app_tipo = 'roku'
  AND revogado_em IS NULL
  AND expira_em > clock_timestamp()
ON CONFLICT (token_id) DO NOTHING;

UPDATE cliente_tokens
SET expira_em = GREATEST(
    expira_em,
    criado_em + INTERVAL '180 days',
    clock_timestamp() + INTERVAL '180 days'
)
WHERE app_tipo = 'roku'
  AND revogado_em IS NULL
  AND expira_em > clock_timestamp();

UPDATE roku_migration_018_token_expirations_backup AS backup
SET expira_em_migrado = token.expira_em
FROM cliente_tokens AS token
WHERE token.id = backup.token_id
  AND backup.expira_em_migrado IS NULL;

COMMIT;
