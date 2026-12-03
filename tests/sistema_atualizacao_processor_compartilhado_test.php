<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/sistema_atualizacao_processor.php';
require_once dirname(__DIR__).'/atualizacao_automatica_executor.php';

function compartilhadoOk(bool $condicao, string $mensagem): void {
    if (!$condicao) throw new RuntimeException('FALHA: '.$mensagem);
    fwrite(STDOUT, 'OK: '.$mensagem.PHP_EOL);
}

$pdo=(new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
$chamadas=[];
$respostas=[
    'POWER'=>['user_info'=>['status'=>'Active','exp_date'=>'1806883200']],
    'LIVE'=>['user_info'=>['status'=>'Active','exp_date'=>'1810332800']],
    'INVICTUS'=>['user_info'=>['status'=>'Active','exp_date'=>'1813011200']],
];
$transporte=function(string $url,int $timeout)use(&$chamadas,$respostas):array{
    $nome=str_contains($url,'/power/')?'POWER':(str_contains($url,'/live/')?'LIVE':'INVICTUS');
    $chamadas[]=['nome'=>$nome,'url'=>$url,'timeout'=>$timeout];
    return ['ok'=>true,'corpo'=>json_encode($respostas[$nome])];
};

$manual=new SistemaAtualizacaoProcessor(10,$transporte);
$automatico=new AtualizacaoAutomaticaXtreamUpdater($pdo,10,$transporte);
foreach (['POWER'=>'power','LIVE'=>'live','INVICTUS'=>'invictus'] as $nome=>$path) {
    $sistema=['sistema_id'=>count($chamadas)+1,'url'=>'https://painel.test/'.$path,'usuario'=>'user','senha'=>'pass','vencimento_anterior'=>'2027-01-01'];
    $resultadoManual=$manual->processar($sistema);
    $resultadoAutomatico=$automatico->atualizar($sistema);
    compartilhadoOk($resultadoManual===$resultadoAutomatico,$nome.' manual e automatico delegam ao mesmo processador');
    compartilhadoOk(str_contains($chamadas[array_key_last($chamadas)]['url'],'/'.$path.'/player_api.php'),$nome.' preserva o caminho configurado');
}

$apiComplexa=$manual->montarApi([
    'url'=>'https://painel.test:8443/subdiretorio/player_api.php?token=abc#fragmento',
    'usuario'=>'usuario com espaco','senha'=>'senha&especial',
]);
compartilhadoOk($apiComplexa==='https://painel.test:8443/subdiretorio/player_api.php?token=abc&username=usuario%20com%20espaco&password=senha%26especial','montagem preserva porta, subdiretorio e parametros sem duplicar player_api.php');

$anterior='2027-09-10';
$invalido=new SistemaAtualizacaoProcessor(10,fn()=>['ok'=>true,'corpo'=>'{"user_info":{"exp_date":null}}']);
$falha=$invalido->processar(['url'=>'https://painel.test/live','usuario'=>'u','senha'=>'s','vencimento_anterior'=>$anterior]);
compartilhadoOk($falha['status']==='falha'&&!array_key_exists('vencimento_novo',$falha),'resposta invalida nao produz data para sobrescrever a anterior');

$executorFonte=file_get_contents(dirname(__DIR__).'/atualizacao_automatica_executor.php');
$manualFonte=file_get_contents(dirname(__DIR__).'/atualizar_sistema_compartilhado.php');
compartilhadoOk(str_contains($executorFonte,'new SistemaAtualizacaoProcessor')&&str_contains($manualFonte,'new SistemaAtualizacaoProcessor'),'manual e Cron instanciam a mesma classe compartilhada');
compartilhadoOk(!str_contains(file_get_contents(dirname(__DIR__).'/sistema_atualizacao_processor.php'),"'api_consultada'"),'resultado nao expoe URL com credenciais');
compartilhadoOk(str_contains($manualFonte,'autenticarTokenAdministrativo($pdo)')&&str_contains($manualFonte,"!== 'master'")&&str_contains($manualFonte,"'FORBIDDEN'"),'endpoint manual exige token Master e rejeita Revendedor');
compartilhadoOk(str_contains($executorFonte,'atualizacao_automatica_provedores_excluidos excluido')&&str_contains($executorFonte,'excluido.bloco_id IS NULL'),'GP e demais exclusoes usam vinculo real por bloco no Cron');
compartilhadoOk(!str_contains($manualFonte,'atualizacao_automatica_provedores_excluidos'),'exclusao GP nao contamina a atualizacao manual');

$listarClientes=file_get_contents(dirname(__DIR__).'/listar_clientes.php');
compartilhadoOk(str_contains($listarClientes,'SELECT MIN(s.vencimento)'),'vencimento geral continua derivado da menor data de sistema');

$agendamento=file_get_contents(dirname(__DIR__).'/atualizacao_automatica_executor.php');
foreach (["private readonly int \$limiteClientes = 25","elegivel_novamente_em<=clock_timestamp()","ON CONFLICT (versao_ciclo,agendado_para) DO NOTHING","21=>'#'","23=>'#'"] as $invariante) {
    compartilhadoOk(str_contains($agendamento,$invariante),'controle de seguranca/agendamento preservado: '.$invariante);
}
