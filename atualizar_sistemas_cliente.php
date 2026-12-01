<?php
header("Content-Type: application/json");
require_once __DIR__ . '/sistema_vencimento_persistencia.php';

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

foreach ($sistemas as $s) {

    $url = rtrim($s['url'], '/');
    $user = $s['usuario'];
    $pass = $s['senha'];

    if (!$url || !$user || !$pass) { $falhas++; continue; }

    $status = null;
    $exp_date = null;
    $vencimento = null;

    // 🔥 PLAYER API
    try {
        $apiUrl = "$url/player_api.php?username=$user&password=$pass";

        $response = @file_get_contents($apiUrl);

        if ($response) {
            $data = json_decode($response, true);

            if (isset($data['user_info'])) {
                $status = $data['user_info']['status'] ?? null;
                $exp_date = $data['user_info']['exp_date'] ?? null;

                if ($exp_date) {
                    $vencimento = date('Y-m-d', $exp_date);
                }
            }
        }
    } catch (Exception $e) {}

    // 🔥 FALLBACK M3U
    if (!$status) {
        try {
            if (!empty($s['m3u_url'])) {
                $m3u = @file_get_contents($s['m3u_url']);

                if ($m3u && strpos($m3u, "#EXTM3U") !== false) {
                    $status = 'Active';
                }
            }
        } catch (Exception $e) {}
    }

    // 🔥 SE NÃO TEM DATA NOVA → MANTÉM ANTIGA
    if (!$vencimento && !empty($s['vencimento'])) {
        $vencimento = $s['vencimento'];
    }

    // 🔥 UPDATE SEM TRAVAS
    $pdo->beginTransaction();
    try {
        $aplicacao = SistemaVencimentoPersistencia::aplicarEmTransacao($pdo,[
            'sistema_id'=>(int)$s['id'],'cliente_id'=>(int)$s['cliente_id'],
            'versao'=>(int)$s['baseline_versao'],'vencimento'=>$s['vencimento']??null,
        ],['status'=>$status,'exp_date'=>$exp_date,'vencimento'=>$vencimento],'manual');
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
