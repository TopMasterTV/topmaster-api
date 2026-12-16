<?php

declare(strict_types=1);

function rokuSessionAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = dirname(__DIR__);
$login = file_get_contents($root . '/roku_login.php');
$deviceSession = file_get_contents($root . '/roku_device_session.php');
$tokenAuth = file_get_contents($root . '/roku_token_auth.php');
$contextEndpoint = file_get_contents($root . '/roku_obter_contexto_xtream.php');
$systemsEndpoint = file_get_contents($root . '/roku_listar_sistemas.php');
$migration = file_get_contents($root . '/migrations/018_roku_sessao_persistente_180_dias.sql');
$rokuScene = file_get_contents(dirname($root) . '/topmaster_Roku/components/MainScene.xml');

foreach ([$login, $deviceSession, $tokenAuth, $contextEndpoint, $systemsEndpoint, $migration, $rokuScene] as $source) {
    rokuSessionAssert(is_string($source), 'Fonte obrigatoria indisponivel');
}

rokuSessionAssert(substr_count($login, "INTERVAL '180 days'") === 1, 'Login deve emitir token de 180 dias');
rokuSessionAssert(str_contains($login, "'expires_in' => 15552000"), 'Login deve publicar expires_in de 180 dias');
rokuSessionAssert(substr_count($deviceSession, "INTERVAL '180 days'") === 1, 'Sessao de dispositivo deve emitir token de 180 dias');
rokuSessionAssert(str_contains($deviceSession, "'expires_in' => 15552000"), 'Sessao de dispositivo deve publicar expires_in de 180 dias');

rokuSessionAssert(str_contains($tokenAuth, "expira_em = momento.agora + INTERVAL '180 days'"), 'Renovacao deslizante ausente');
rokuSessionAssert(str_contains($tokenAuth, "INTERVAL '24 hours'"), 'Limite diario de escrita ausente');
rokuSessionAssert(str_contains($tokenAuth, "token.expira_em > momento.agora"), 'Token expirado nao pode ser renovado');
rokuSessionAssert(str_contains($tokenAuth, "token.revogado_em IS NULL"), 'Token revogado nao pode ser renovado');
rokuSessionAssert(!str_contains($tokenAuth, 'cliente.ativo'), 'clientes.ativo nao pode autenticar Roku');

foreach ([$login, $deviceSession, $tokenAuth] as $source) {
    rokuSessionAssert(str_contains($source, 'roku_bloqueado_administrativamente'), 'Bloqueio administrativo independente ausente');
}

rokuSessionAssert(str_contains($migration, "NEW.usuario IS DISTINCT FROM OLD.usuario"), 'Mudanca de usuario deve revogar');
rokuSessionAssert(str_contains($migration, "NEW.senha IS DISTINCT FROM OLD.senha"), 'Mudanca de senha deve revogar');
rokuSessionAssert(str_contains($migration, "app_tipo = 'roku'"), 'Revogacao deve ser exclusiva do Roku');
rokuSessionAssert(str_contains($migration, "motivo_revogacao = 'CLIENT_CREDENTIALS_CHANGED'"), 'Motivo de revogacao incorreto');
rokuSessionAssert(str_contains($migration, 'AND expira_em > clock_timestamp()'), 'Migracao nao pode reativar token expirado');
rokuSessionAssert(str_contains($migration, 'AND revogado_em IS NULL'), 'Migracao nao pode reativar token revogado');

rokuSessionAssert(str_contains($contextEndpoint, 'function sistemaRokuEstaAutorizado'), 'Autorizacao de sistema Roku ausente');
rokuSessionAssert(str_contains($contextEndpoint, "'SYSTEM_ACCESS_UNAVAILABLE'"), 'Sistema vencido deve negar somente o conteudo');
rokuSessionAssert(str_contains($systemsEndpoint, "'sistemas' => \$sistemas"), 'Lista vazia de sistemas deve continuar sendo resposta autenticada');
rokuSessionAssert(str_contains($systemsEndpoint, 'responderJsonRokuSistemas(200, $resposta)'), 'Ausencia de sistemas nao pode invalidar autenticacao');
rokuSessionAssert(str_contains($systemsEndpoint, '} catch (Throwable $e) {'), 'Falha temporaria deve ter tratamento separado');
rokuSessionAssert(preg_match('/catch \(Throwable \$e\).*?responderErroRokuSistemas\(\s*500,/s', $systemsEndpoint) === 1, 'Falha temporaria deve responder erro de servidor');
rokuSessionAssert(str_contains($rokuScene, 'sub logout()'), 'Logout manual Roku deve permanecer disponivel');
rokuSessionAssert(str_contains($rokuScene, 'clearPersistedSession()'), 'Logout manual deve apagar a sessao local');

echo "ROKU_PERSISTENT_SESSION_CONTRACT_TEST_PASS\n";
