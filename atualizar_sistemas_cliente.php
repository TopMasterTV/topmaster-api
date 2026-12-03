<?php
header("Content-Type: application/json");
require_once __DIR__ . '/sistema_vencimento_persistencia.php';
require_once __DIR__ . '/sistema_atualizacao_processor.php';

$cliente_id = $_POST['cliente_id'] ?? '';

if (!$cliente_id) {
    echo json_encode([
        "success" => false,
        "message" => "cliente_id obrigatório"
    ]);
    exit;
}

$DATABASE_URL = getenv("DATABASE_URL");
$db = parse_url($DATABASE_URL);

try {
    $pdo = new PDO(
        "pgsql:host={$db['host']};port={$db['port']};dbname=" . ltrim($db['path'], '/') . ";sslmode=require",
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

// 🔥 BUSCA SISTEMAS
$stmt = $pdo->prepare("SELECT s.*, v.versao AS baseline_versao FROM sistemas s INNER JOIN topmaster_sistema_vencimento_versoes v ON v.sistema_id=s.id WHERE s.cliente_id = :cliente_id");
$stmt->execute([':cliente_id' => $cliente_id]);

$sistemas = $stmt->fetchAll(PDO::FETCH_ASSOC);
$falhas = 0;
$processor = new SistemaAtualizacaoProcessor();

foreach ($sistemas as $s) {

    $resultado = $processor->processar($s + ['vencimento_anterior'=>$s['vencimento'] ?? null]);
    if (($resultado['status'] ?? 'falha') === 'falha') {
        // Nao persiste valores parciais: a data/status anteriores permanecem.
        $falhas++;
        continue;
    }

    // 🔥 UPDATE SEM TRAVAS
    $pdo->beginTransaction();
    try {
        $aplicacao = SistemaVencimentoPersistencia::aplicarEmTransacao($pdo,[
            'sistema_id'=>(int)$s['id'],'cliente_id'=>(int)$s['cliente_id'],
            'versao'=>(int)$s['baseline_versao'],'vencimento'=>$s['vencimento']??null,
        ],['status'=>$resultado['status_sistema'],'exp_date'=>$resultado['exp_date'],'vencimento'=>$resultado['vencimento_novo']],'manual');
        $pdo->commit();
        if (($aplicacao['status'] ?? 'falha') !== 'atualizado') $falhas++;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $falhas++;
    }
}

echo json_encode([
    "success" => $falhas === 0,
    "message" => $falhas === 0
        ? "Sistemas atualizados e salvos corretamente"
        : "Falha ao atualizar um ou mais sistemas"
]);
