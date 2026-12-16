<?php

declare(strict_types=1);

function rokuAuthorizationAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$source = file_get_contents(dirname(__DIR__) . '/roku_obter_contexto_xtream.php');
rokuAuthorizationAssert(is_string($source), 'Endpoint Roku indisponivel');
$start = strpos($source, 'function sistemaRokuEstaAutorizado');
$brace = $start === false ? false : strpos($source, '{', $start);
rokuAuthorizationAssert($start !== false && $brace !== false, 'Helper de autorizacao ausente');
$depth = 0;
$end = null;
for ($index = $brace, $length = strlen($source); $index < $length; $index++) {
    if ($source[$index] === '{') {
        $depth++;
    } elseif ($source[$index] === '}') {
        $depth--;
        if ($depth === 0) {
            $end = $index + 1;
            break;
        }
    }
}
rokuAuthorizationAssert($end !== null, 'Corpo do helper incompleto');
eval(substr($source, $start, $end - $start));

$today = new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo'));
$reason = null;
rokuAuthorizationAssert(sistemaRokuEstaAutorizado(['status' => 'Active', 'vencimento' => $today->format('Y-m-d')], $reason), 'Sistema que vence hoje deve estar autorizado');
rokuAuthorizationAssert($reason === null, 'Sistema autorizado nao deve ter motivo de bloqueio');

$reason = null;
rokuAuthorizationAssert(!sistemaRokuEstaAutorizado(['status' => 'Expired', 'vencimento' => $today->modify('-1 day')->format('Y-m-d')], $reason), 'Sistema vencido ontem deve ser negado');
rokuAuthorizationAssert($reason === 'VENCIMENTO_EXPIRED', 'Motivo de vencimento incorreto');

$reason = null;
rokuAuthorizationAssert(sistemaRokuEstaAutorizado(['status' => 'Active', 'vencimento' => $today->modify('+30 days')->format('Y-m-d')], $reason), 'Sistema ativo com vencimento futuro deve estar autorizado');
rokuAuthorizationAssert($reason === null, 'Sistema futuro ativo nao deve ter motivo de bloqueio');

$reason = null;
rokuAuthorizationAssert(sistemaRokuEstaAutorizado(['status' => 'Expired', 'vencimento' => $today->modify('+30 days')->format('Y-m-d')], $reason), 'Status informativo Expired nao deve antecipar o vencimento canonico');
rokuAuthorizationAssert($reason === null, 'Status informativo nao deve gerar bloqueio antes do vencimento');

foreach ([null, '', '2026-02-30', '29/10/2026'] as $invalidDate) {
    $reason = null;
    rokuAuthorizationAssert(!sistemaRokuEstaAutorizado(['vencimento' => $invalidDate], $reason), 'Vencimento invalido deve ser negado');
    rokuAuthorizationAssert($reason === 'VENCIMENTO_INVALID', 'Motivo de data invalida incorreto');
}

echo "ROKU_SYSTEM_AUTHORIZATION_TEST_PASS\n";
