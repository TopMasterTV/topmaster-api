<?php
declare(strict_types=1);

/**
 * Consulta e valida um sistema Xtream. Este e o unico caminho de consulta
 * usado tanto pela atualizacao manual quanto pela automatica.
 */
final class SistemaAtualizacaoProcessor
{
    public function __construct(
        private readonly int $timeout = 15,
        private readonly ?Closure $transporte = null,
    ) {}

    public function processar(array $sistema): array
    {
        $api = $this->montarApi($sistema);
        if ($api === null) {
            return $this->falha('CREDENCIAIS_INCOMPLETAS', 'URL, usuario ou senha ausente');
        }

        $resposta = $this->consultar($api);
        if (($resposta['ok'] ?? false) !== true) {
            return $this->falha((string)$resposta['codigo'], (string)$resposta['detalhe']);
        }

        $dados = json_decode((string)$resposta['corpo'], true);
        if (!is_array($dados) || !is_array($dados['user_info'] ?? null)) {
            return $this->falha('USER_INFO_AUSENTE', 'Resposta sem user_info valido');
        }

        $expDate = $dados['user_info']['exp_date'] ?? null;
        if (!is_numeric($expDate) || (int)$expDate <= 0) {
            return $this->falha('RESPOSTA_SEM_VENCIMENTO', 'Resposta sem vencimento valido');
        }

        $expDate = (int)$expDate;
        $fuso = new DateTimeZone('America/Sao_Paulo');
        $vencimento = (new DateTimeImmutable('@'.$expDate))->setTimezone($fuso)->format('Y-m-d');
        $anterior = $sistema['vencimento_anterior'] ?? $sistema['vencimento'] ?? null;

        return [
            'status' => $vencimento === $anterior ? 'sem_alteracao' : 'atualizado',
            'status_sistema' => (string)($dados['user_info']['status'] ??
                ($vencimento >= (new DateTimeImmutable('today', $fuso))->format('Y-m-d') ? 'Active' : 'Expired')),
            'exp_date' => $expDate,
            'vencimento_novo' => $vencimento,
            'elegivel_novamente_em' => '+24 hours',
        ];
    }

    public function montarApi(array $sistema): ?string
    {
        $url = $this->texto($sistema['url'] ?? null);
        $usuario = $this->texto($sistema['usuario'] ?? null);
        $senha = $this->texto($sistema['senha'] ?? null);
        if ($url === null || $usuario === null || $senha === null) return null;

        $partes = parse_url($url);
        if (!is_array($partes) || empty($partes['scheme']) || empty($partes['host'])) return null;

        // Mantem subdiretorio e porta configurados. Remove apenas query e
        // fragmento da base antes de anexar (ou reutilizar) player_api.php.
        $autoridade = strtolower((string)$partes['scheme']).'://';
        if (isset($partes['user'])) {
            $autoridade .= rawurlencode((string)$partes['user']);
            if (isset($partes['pass'])) $autoridade .= ':'.rawurlencode((string)$partes['pass']);
            $autoridade .= '@';
        }
        $autoridade .= (string)$partes['host'];
        if (isset($partes['port'])) $autoridade .= ':'.(int)$partes['port'];

        $caminho = rtrim((string)($partes['path'] ?? ''), '/');
        if (!str_ends_with(strtolower($caminho), '/player_api.php')) $caminho .= '/player_api.php';
        if ($caminho === '' || $caminho[0] !== '/') $caminho = '/'.$caminho;

        $parametros = [];
        if (isset($partes['query'])) parse_str((string)$partes['query'], $parametros);
        $parametros['username'] = $usuario;
        $parametros['password'] = $senha;

        return $autoridade.$caminho.'?'.http_build_query(
            $parametros, '', '&', PHP_QUERY_RFC3986
        );
    }

    private function consultar(string $api): array
    {
        if ($this->transporte !== null) return ($this->transporte)($api, $this->timeout);

        $ch = curl_init($api);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPGET => true,
            CURLOPT_USERAGENT => 'Mozilla/5.0',
        ]);
        $corpo = curl_exec($ch);
        $erro = curl_errno($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($erro !== 0) {
            return ['ok'=>false, 'codigo'=>$erro === CURLE_OPERATION_TIMEDOUT ? 'TIMEOUT_PROVEDOR' : 'ERRO_TRANSPORTE_PROVEDOR', 'detalhe'=>$erro === CURLE_OPERATION_TIMEDOUT ? 'Tempo limite ao consultar provedor' : 'Falha segura de transporte ao consultar provedor'];
        }
        if ($http < 200 || $http >= 300) return ['ok'=>false, 'codigo'=>'HTTP_PROVEDOR', 'detalhe'=>'Provedor respondeu HTTP '.$http];
        if (!is_string($corpo) || $corpo === '') return ['ok'=>false, 'codigo'=>'PROVEDOR_INDISPONIVEL', 'detalhe'=>'Provedor nao respondeu'];
        return ['ok'=>true, 'corpo'=>$corpo];
    }

    private function texto(mixed $valor): ?string
    {
        $texto = trim((string)($valor ?? ''));
        return $texto === '' || in_array(strtolower($texto), ['pendente', 'null'], true) ? null : $texto;
    }

    private function falha(string $codigo, string $detalhe): array
    {
        return ['status'=>'falha', 'codigo_falha'=>$codigo, 'detalhe_falha'=>$detalhe, 'elegivel_novamente_em'=>'+1 hour'];
    }
}
