<?php
header("Content-Type: application/json");

$admin_id      = $_POST['admin_id'] ?? '';
$tipo          = $_POST['tipo'] ?? '';
$revendedor_id = $_POST['revendedor_id'] ?? null;

if ($admin_id === '' || $tipo === '') {
    echo json_encode([
        "success" => false,
        "message" => "admin_id e tipo são obrigatórios"
    ]);
    exit;
}

$DATABASE_URL = getenv("DATABASE_URL");

if (!$DATABASE_URL) {
    echo json_encode([
        "success" => false,
        "message" => "DATABASE_URL não definida"
    ]);
    exit;
}

$db = parse_url($DATABASE_URL);

try {
    $pdo = new PDO(
        "pgsql:host={$db['host']};port=" . ($db['port'] ?? 5432) .
        ";dbname=" . ltrim($db['path'], '/') .
        ";sslmode=require",
        $db['user'],
        $db['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (Exception $e) {
    echo json_encode([
        "success" => false,
        "message" => "Erro ao conectar ao banco"
    ]);
    exit;
}

/* =========================
   LISTAGEM DE CLIENTES
   ========================= */
try {

    if ($tipo === 'master') {

        $sql = "
            SELECT
                c.id,
                c.nome,
                c.usuario,
                c.m3u_url,
                c.whatsapp,
                c.link_pagamento,
                c.plano,
                c.ativo,
                c.admin_id,
                c.revendedor_id,
                c.revendedor_nome,
                COALESCE(c.tipo_cliente, 'normal') AS tipo_cliente,
                c.criado_em,

                (
                    SELECT COUNT(*)
                    FROM public.sistemas s
                    WHERE s.cliente_id = c.id
                ) AS total_sistemas,

                (
                    SELECT MIN(s.vencimento)
                    FROM public.sistemas s
                    WHERE s.cliente_id = c.id
                ) AS vencimento_principal,

                (
                    SELECT COUNT(*)
                    FROM public.sistemas s
                    WHERE s.cliente_id = c.id AND s.vencimento IS NULL
                ) AS sistemas_pendentes_vencimento

            FROM public.clientes c
            ORDER BY c.id DESC
        ";

        $stmt = $pdo->query($sql);

    } else {

        if ($revendedor_id === null || $revendedor_id === '') {
            echo json_encode([
                "success" => false,
                "message" => "revendedor_id é obrigatório"
            ]);
            exit;
        }

        $sql = "
            SELECT
                c.id,
                c.nome,
                c.usuario,
                c.m3u_url,
                c.whatsapp,
                c.link_pagamento,
                c.plano,
                c.ativo,
                c.admin_id,
                c.revendedor_id,
                c.revendedor_nome,
                COALESCE(c.tipo_cliente, 'normal') AS tipo_cliente,
                c.criado_em,

                (
                    SELECT COUNT(*)
                    FROM public.sistemas s
                    WHERE s.cliente_id = c.id
                ) AS total_sistemas,

                (
                    SELECT MIN(s.vencimento)
                    FROM public.sistemas s
                    WHERE s.cliente_id = c.id
                ) AS vencimento_principal,

                (
                    SELECT COUNT(*)
                    FROM public.sistemas s
                    WHERE s.cliente_id = c.id AND s.vencimento IS NULL
                ) AS sistemas_pendentes_vencimento

            FROM public.clientes c
            WHERE c.revendedor_id = :revendedor_id
            ORDER BY c.id DESC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':revendedor_id' => $revendedor_id
        ]);
    }

    $clientes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        "success" => true,
        "total"   => count($clientes),
        "clientes"=> $clientes
    ]);

} catch (Exception $e) {
    echo json_encode([
        "success" => false,
        "message" => "Erro ao listar clientes",
        "error"   => $e->getMessage()
    ]);
}
