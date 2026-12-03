<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__.'/db.php';
require_once __DIR__.'/administrative_token_auth.php';
require_once __DIR__.'/sistema_vencimento_persistencia.php';
require_once __DIR__.'/sistema_atualizacao_processor.php';

function responderAtualizacaoSistemaCompartilhada(int $status, array $conteudo): never
{
    http_response_code($status);
    echo json_encode($conteudo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    responderAtualizacaoSistemaCompartilhada(405, ['success'=>false, 'code'=>'METHOD_NOT_ALLOWED', 'message'=>'Metodo nao permitido']);
}

try {
    $ator = autenticarTokenAdministrativo($pdo);
} catch (AdministrativeAuthException $e) {
    responderAtualizacaoSistemaCompartilhada($e->getStatusHttp(), ['success'=>false, 'code'=>$e->getCodigoPublico(), 'message'=>$e->getMensagemPublica()]);
} catch (Throwable) {
    responderAtualizacaoSistemaCompartilhada(500, ['success'=>false, 'code'=>'INTERNAL_ERROR', 'message'=>'Erro ao autenticar administrador']);
}
if (($ator['actor_type'] ?? null) !== 'master') {
    responderAtualizacaoSistemaCompartilhada(403, ['success'=>false, 'code'=>'FORBIDDEN', 'message'=>'Acesso nao autorizado']);
}

$entrada = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($entrada)) $entrada = [];
$sistemaId = filter_var($entrada['sistema_id'] ?? null, FILTER_VALIDATE_INT);
$clienteId = filter_var($entrada['cliente_id'] ?? null, FILTER_VALIDATE_INT);
if (!$sistemaId || !$clienteId) {
    responderAtualizacaoSistemaCompartilhada(400, ['success'=>false, 'code'=>'INVALID_PARAMETERS', 'message'=>'cliente_id e sistema_id obrigatorios', 'status'=>'falha', 'codigo_falha'=>'PARAMETROS_INVALIDOS', 'detalhe_falha'=>'cliente_id e sistema_id obrigatorios']);
}

$stmt = $pdo->prepare(<<<'SQL'
    SELECT s.id AS sistema_id, s.cliente_id, s.url, s.usuario, s.senha,
           s.m3u_url, s.status, s.exp_date, s.vencimento::text AS vencimento_anterior,
           v.versao AS baseline_versao
      FROM sistemas s
      JOIN topmaster_sistema_vencimento_versoes v ON v.sistema_id = s.id
     WHERE s.id = :sistema_id AND s.cliente_id = :cliente_id
SQL);
$stmt->execute(['sistema_id'=>$sistemaId, 'cliente_id'=>$clienteId]);
$sistema = $stmt->fetch(PDO::FETCH_ASSOC);
if (!is_array($sistema)) {
    responderAtualizacaoSistemaCompartilhada(404, ['success'=>false, 'code'=>'SYSTEM_NOT_FOUND', 'message'=>'Sistema nao encontrado para o cliente', 'status'=>'falha', 'codigo_falha'=>'SISTEMA_NAO_ENCONTRADO', 'detalhe_falha'=>'Sistema nao encontrado para o cliente']);
}

$resultado = (new SistemaAtualizacaoProcessor())->processar($sistema);
if (($resultado['status'] ?? 'falha') === 'falha') {
    responderAtualizacaoSistemaCompartilhada(200, ['success'=>false, 'code'=>'PROVIDER_UPDATE_FAILED', 'message'=>'Falha ao consultar o sistema'] + $resultado);
}

$pdo->beginTransaction();
try {
    $aplicacao = SistemaVencimentoPersistencia::aplicarEmTransacao($pdo, [
        'sistema_id'=>(int)$sistema['sistema_id'],
        'cliente_id'=>(int)$sistema['cliente_id'],
        'versao'=>(int)$sistema['baseline_versao'],
        'vencimento'=>$sistema['vencimento_anterior'] ?? null,
    ], [
        'status'=>$resultado['status_sistema'],
        'exp_date'=>$resultado['exp_date'],
        'vencimento'=>$resultado['vencimento_novo'],
    ], 'manual');

    if (($aplicacao['status'] ?? '') !== 'atualizado') {
        $pdo->rollBack();
        responderAtualizacaoSistemaCompartilhada(409, ['success'=>false, 'code'=>'CONCURRENT_UPDATE', 'message'=>'Sistema alterado durante a consulta ao provedor', 'status'=>'falha', 'codigo_falha'=>'CONCURRENT_UPDATE', 'detalhe_falha'=>'Sistema alterado durante a consulta ao provedor', 'elegivel_novamente_em'=>'+1 hour']);
    }
    $pdo->commit();
    responderAtualizacaoSistemaCompartilhada(200, ['success'=>true, 'code'=>'SYSTEM_UPDATED', 'message'=>'Sistema processado com sucesso'] + $resultado);
} catch (Throwable) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    responderAtualizacaoSistemaCompartilhada(500, ['success'=>false, 'code'=>'INTERNAL_ERROR', 'message'=>'Falha ao aplicar atualizacao', 'status'=>'falha', 'codigo_falha'=>'PERSISTENCE_EXCEPTION', 'detalhe_falha'=>'Falha transacional ao aplicar atualizacao']);
}
