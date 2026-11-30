BEGIN;

DO $migration$
DECLARE
    cliente_constraint TEXT;
    sistema_constraint TEXT;
    cliente_constraint_count INTEGER;
    sistema_constraint_count INTEGER;
BEGIN
    SELECT COUNT(*) INTO cliente_constraint_count
    FROM pg_constraint AS con
    JOIN pg_attribute AS att ON att.attrelid = con.conrelid AND att.attnum = con.conkey[1]
    WHERE con.contype = 'f'
      AND con.conrelid = 'public.topgestor_webhook_resultados'::regclass
      AND con.confrelid = 'public.clientes'::regclass
      AND array_length(con.conkey, 1) = 1
      AND att.attname = 'cliente_id';

    SELECT con.conname INTO cliente_constraint
    FROM pg_constraint AS con
    JOIN pg_attribute AS att ON att.attrelid = con.conrelid AND att.attnum = con.conkey[1]
    WHERE con.contype = 'f'
      AND con.conrelid = 'public.topgestor_webhook_resultados'::regclass
      AND con.confrelid = 'public.clientes'::regclass
      AND array_length(con.conkey, 1) = 1
      AND att.attname = 'cliente_id';

    SELECT COUNT(*) INTO sistema_constraint_count
    FROM pg_constraint AS con
    JOIN pg_attribute AS att ON att.attrelid = con.conrelid AND att.attnum = con.conkey[1]
    WHERE con.contype = 'f'
      AND con.conrelid = 'public.topgestor_webhook_resultados'::regclass
      AND con.confrelid = 'public.sistemas'::regclass
      AND array_length(con.conkey, 1) = 1
      AND att.attname = 'sistema_id';

    SELECT con.conname INTO sistema_constraint
    FROM pg_constraint AS con
    JOIN pg_attribute AS att ON att.attrelid = con.conrelid AND att.attnum = con.conkey[1]
    WHERE con.contype = 'f'
      AND con.conrelid = 'public.topgestor_webhook_resultados'::regclass
      AND con.confrelid = 'public.sistemas'::regclass
      AND array_length(con.conkey, 1) = 1
      AND att.attname = 'sistema_id';

    IF cliente_constraint_count <> 1 OR sistema_constraint_count <> 1 THEN
        RAISE EXCEPTION 'TOPGESTOR_HISTORICAL_FK_COUNT_INVALID cliente=%, sistema=%',
            cliente_constraint_count, sistema_constraint_count;
    END IF;

    RAISE NOTICE 'Removing historical foreign keys cliente=% sistema=%',
        cliente_constraint, sistema_constraint;
    EXECUTE format('ALTER TABLE public.topgestor_webhook_resultados DROP CONSTRAINT %I', cliente_constraint);
    EXECUTE format('ALTER TABLE public.topgestor_webhook_resultados DROP CONSTRAINT %I', sistema_constraint);
END;
$migration$;

COMMENT ON COLUMN public.topgestor_webhook_resultados.cliente_id IS
    'Identificador historico do cliente no momento do evento; sem FK intencionalmente para preservar auditoria apos exclusao.';
COMMENT ON COLUMN public.topgestor_webhook_resultados.sistema_id IS
    'Identificador historico do sistema no momento do evento; sem FK intencionalmente para preservar auditoria apos exclusao.';

COMMIT;
