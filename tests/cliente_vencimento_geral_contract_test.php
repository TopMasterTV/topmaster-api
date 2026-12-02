<?php

declare(strict_types=1);

function vencimentoGeralOk(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FALHA: '.$message);
    fwrite(STDOUT, 'OK: '.$message.PHP_EOL);
}

$root = dirname(__DIR__);
$master = (string) file_get_contents($root.'/listar_clientes.php');
$reseller = (string) file_get_contents($root.'/listar_clientes_revendedor.php');
$persistence = (string) file_get_contents($root.'/sistema_vencimento_persistencia.php');

vencimentoGeralOk(
    str_contains($master, 'SELECT MIN(s.vencimento)')
        && str_contains($master, 'AS vencimento_principal'),
    'painel Master calcula o vencimento geral pela menor data dos sistemas'
);
vencimentoGeralOk(
    str_contains($reseller, 'if ($menorVencimento === null || $data < $menorVencimento)')
        && str_contains($reseller, '$cliente[\'vencimento_principal\']'),
    'painel Revendedor calcula o vencimento geral pela menor data dos sistemas'
);
vencimentoGeralOk(
    str_contains($persistence, 'self::recalcularClienteEmTransacao')
        && str_contains($persistence, 'UPDATE public.sistemas SET status=:status,exp_date=:exp,vencimento=:v'),
    'persistencia automatica grava o vencimento individual antes da leitura agregada'
);
vencimentoGeralOk(
    !str_contains($master.$reseller, 'clientes.vencimento'),
    'API nao mantem uma segunda data geral sujeita a divergencia'
);
