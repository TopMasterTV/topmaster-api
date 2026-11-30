<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');

require_once __DIR__ . '/excluir_cliente_service.php';

function responderExclusaoCliente(int $status, bool $success, string $message): never
{
    http_response_code($status);
    echo json_encode([
        'success' => $success,
        'message' => $message,
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    responderExclusaoCliente(405, false, 'Metodo nao permitido');
}

$clienteId = filter_var(
    $_POST['id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
if ($clienteId === false) {
    responderExclusaoCliente(400, false, 'ID do cliente invalido');
}

$databaseUrl = getenv('DATABASE_URL');
$db = is_string($databaseUrl) && $databaseUrl !== '' ? parse_url($databaseUrl) : false;
if (!is_array($db)
    || !isset($db['host'], $db['path'], $db['user'], $db['pass'])
    || ltrim((string)$db['path'], '/') === '') {
    error_log('excluir_cliente: DATABASE_URL ausente ou invalida');
    responderExclusaoCliente(500, false, 'Erro interno ao excluir cliente');
}

try {
    $pdo = new PDO(
        sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;sslmode=require',
            (string)$db['host'],
            (int)($db['port'] ?? 5432),
            ltrim((string)$db['path'], '/')
        ),
        (string)$db['user'],
        (string)$db['pass'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );

    if (!excluirClienteFisicamente($pdo, (int)$clienteId)) {
        responderExclusaoCliente(404, false, 'Cliente nao encontrado');
    }

    responderExclusaoCliente(200, true, 'Cliente excluido com sucesso');
} catch (Throwable $e) {
    $sqlState = $e instanceof PDOException ? (string)$e->getCode() : 'n/a';
    error_log(sprintf(
        'excluir_cliente: falha cliente_id=%d sqlstate=%s tipo=%s',
        (int)$clienteId,
        preg_match('/\A[A-Z0-9]{5}\z/', $sqlState) === 1 ? $sqlState : 'n/a',
        get_class($e)
    ));
    responderExclusaoCliente(500, false, 'Erro ao excluir cliente');
}
