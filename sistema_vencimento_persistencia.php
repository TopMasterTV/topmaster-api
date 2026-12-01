<?php

declare(strict_types=1);

final class SistemaVencimentoPersistencia
{
    public static function capturar(PDO $pdo, int $sistemaId): array
    {
        $stmt = $pdo->prepare('SELECT s.id sistema_id,s.cliente_id,s.vencimento::text vencimento,v.versao FROM public.sistemas s JOIN public.topmaster_sistema_vencimento_versoes v ON v.sistema_id=s.id WHERE s.id=:id');
        $stmt->execute(['id'=>$sistemaId]);
        $linha=$stmt->fetch(PDO::FETCH_ASSOC);
        if(!is_array($linha)) throw new RuntimeException('SISTEMA_BASELINE_NAO_ENCONTRADO');
        return ['sistema_id'=>(int)$linha['sistema_id'],'cliente_id'=>(int)$linha['cliente_id'],'versao'=>(int)$linha['versao'],'vencimento'=>$linha['vencimento']!==null?(string)$linha['vencimento']:null];
    }

    public static function aplicarEmTransacao(PDO $pdo,array $baseline,array $valores,string $origem): array
    {
        if(!$pdo->inTransaction()) throw new LogicException('TRANSACAO_OBRIGATORIA');
        if(!in_array($origem,['manual','automatic'],true)) throw new InvalidArgumentException('ORIGEM_INVALIDA');
        $lock=$pdo->prepare('SELECT s.cliente_id,s.vencimento::text vencimento,v.versao FROM public.sistemas s JOIN public.topmaster_sistema_vencimento_versoes v ON v.sistema_id=s.id WHERE s.id=:id FOR UPDATE OF s');
        $lock->execute(['id'=>$baseline['sistema_id']]);$atual=$lock->fetch(PDO::FETCH_ASSOC);
        if(!is_array($atual)||(int)$atual['cliente_id']!==(int)$baseline['cliente_id']||(int)$atual['versao']!==(int)$baseline['versao']||($atual['vencimento']??null)!==($baseline['vencimento']??null)) return ['status'=>'conflito','cliente_id'=>(int)$baseline['cliente_id'],'versao_resultante'=>null];
        $pdo->exec("SET LOCAL topmaster.vencimento_origem = '".$origem."'");
        $q=$pdo->prepare('UPDATE public.sistemas SET status=:status,exp_date=:exp,vencimento=:v WHERE id=:id AND cliente_id=:cliente AND vencimento IS NOT DISTINCT FROM :observado AND EXISTS(SELECT 1 FROM public.topmaster_sistema_vencimento_versoes x WHERE x.sistema_id=sistemas.id AND x.versao=:versao AND x.vencimento IS NOT DISTINCT FROM :observado)');
        $q->bindValue(':status',$valores['status']??null,($valores['status']??null)===null?PDO::PARAM_NULL:PDO::PARAM_STR);
        $q->bindValue(':exp',$valores['exp_date']??null,($valores['exp_date']??null)===null?PDO::PARAM_NULL:PDO::PARAM_INT);
        $q->bindValue(':v',$valores['vencimento']??null,($valores['vencimento']??null)===null?PDO::PARAM_NULL:PDO::PARAM_STR);
        $q->bindValue(':id',(int)$baseline['sistema_id'],PDO::PARAM_INT);$q->bindValue(':cliente',(int)$baseline['cliente_id'],PDO::PARAM_INT);
        $q->bindValue(':observado',$baseline['vencimento']??null,($baseline['vencimento']??null)===null?PDO::PARAM_NULL:PDO::PARAM_STR);$q->bindValue(':versao',(int)$baseline['versao'],PDO::PARAM_INT);$q->execute();
        if($q->rowCount()!==1) return ['status'=>'conflito','cliente_id'=>(int)$baseline['cliente_id'],'versao_resultante'=>null];
        self::recalcularClienteEmTransacao($pdo,(int)$baseline['cliente_id']);
        $v=$pdo->prepare('SELECT versao FROM public.topmaster_sistema_vencimento_versoes WHERE sistema_id=:id');$v->execute(['id'=>$baseline['sistema_id']]);
        return ['status'=>'atualizado','cliente_id'=>(int)$baseline['cliente_id'],'versao_resultante'=>(int)$v->fetchColumn()];
    }

    public static function recalcularClienteEmTransacao(PDO $pdo,int $clienteId): void
    {
        if(!$pdo->inTransaction()) throw new LogicException('TRANSACAO_OBRIGATORIA');
        $q=$pdo->prepare('UPDATE public.clientes c SET vencimento=(SELECT MIN(s.vencimento) FROM public.sistemas s WHERE s.cliente_id=c.id), ativo=EXISTS(SELECT 1 FROM public.sistemas s WHERE s.cliente_id=c.id) AND NOT EXISTS(SELECT 1 FROM public.sistemas s WHERE s.cliente_id=c.id AND (s.vencimento IS NULL OR s.vencimento<CURRENT_DATE)) WHERE c.id=:id');$q->execute(['id'=>$clienteId]);
    }
}
