BEGIN;

UPDATE cliente_tokens AS token
SET expira_em = backup.expira_em_anterior
FROM roku_migration_018_token_expirations_backup AS backup
WHERE token.id = backup.token_id
  AND backup.expira_em_migrado IS NOT NULL
  AND token.expira_em = backup.expira_em_migrado;

DROP TRIGGER IF EXISTS trg_clientes_revogar_tokens_roku_credenciais ON clientes;
DROP FUNCTION IF EXISTS revogar_tokens_roku_ao_alterar_credenciais_cliente();

ALTER TABLE clientes
    DROP COLUMN IF EXISTS roku_bloqueado_administrativamente;

DROP TABLE IF EXISTS roku_migration_018_token_expirations_backup;

COMMIT;
