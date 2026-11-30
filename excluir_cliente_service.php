<?php

declare(strict_types=1);

function excluirClienteFisicamente(PDO $pdo, int $clienteId): bool
{
    if ($clienteId <= 0) {
        throw new InvalidArgumentException('CLIENT_ID_INVALID');
    }
    if ($pdo->inTransaction()) {
        throw new LogicException('CLIENT_DELETE_REQUIRES_OWN_TRANSACTION');
    }

    $pdo->beginTransaction();
    try {
        $bloqueio = $pdo->prepare('SELECT id FROM clientes WHERE id = :id FOR UPDATE');
        $bloqueio->execute([':id' => $clienteId]);
        if ($bloqueio->fetchColumn() === false) {
            $pdo->rollBack();
            return false;
        }

        $exclusao = $pdo->prepare('DELETE FROM clientes WHERE id = :id');
        $exclusao->execute([':id' => $clienteId]);
        if ($exclusao->rowCount() !== 1) {
            throw new RuntimeException('CLIENT_DELETE_NOT_APPLIED');
        }

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
