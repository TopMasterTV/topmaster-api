<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/TopGestorPostgresProcessor.php';
require_once dirname(__DIR__) . '/src/TopGestorConnectionDiagnostic.php';
require_once dirname(__DIR__) . '/src/Probe.php';
require_once dirname(__DIR__) . '/src/TopGestorPilotSimulation.php';
require_once dirname(__DIR__) . '/src/TopGestorPilotApplication.php';
require_once dirname(__DIR__) . '/src/TopGestorControlledRecovery.php';
define('TOPGESTOR_INDEX_BOOTSTRAP_TEST_ONLY', true);
require_once dirname(__DIR__) . '/public/index.php';

ok(topGestorRecoveryOption(['--customer=143502'], 'customer') === '143502', 'recovery CLI parses valued options');
ok(topGestorRecoveryHasFlag(['--prepare-rest-confirmation'], 'prepare-rest-confirmation'), 'recovery CLI parses flags');

final class FakeProbeApi implements TopGestorProbeApiClient
{
    public int $calls = 0;
    /** @var list<string> */
    public array $customerIds = [];
    /** @param array<string, mixed>|Throwable $response */
    public function __construct(private readonly array|Throwable $response) {}
    public function fetchCustomer(string $customerId): array
    {
        $this->calls++;
        $this->customerIds[] = $customerId;
        if ($this->response instanceof Throwable) throw $this->response;
        return $this->response;
    }
}

function ok(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    fwrite(STDOUT, 'OK: ' . $message . PHP_EOL);
}

function fixture(string $productId = '4409', string $productName = 'Sistema GP', int $customerId = 143502): array
{
    return ['success'=>true,'data'=>[
        'id'=>$customerId,'name'=>'PERSONAL_FIXTURE','usuario'=>'USER_FIXTURE','password'=>'PASSWORD_FIXTURE',
        'product'=>['id'=>(int)$productId,'name'=>$productName], 'product_name'=>$productName,
        'data_de_vencimento'=>'2027-02-25','updated_at'=>'2026-11-26T12:34:56Z','accesses'=>[],
    ]];
}

function signed(string $secret, ?int $customer = null, string $delivery = 'delivery-1', string $event = 'customer.renewed'): array
{
    $customer ??= (int) TopGestorWebhookProbe::ALLOWED_CUSTOMER_ID;
    $body = json_encode(['event'=>$event,'delivery_id'=>$delivery,'customer'=>['id'=>$customer]], JSON_UNESCAPED_SLASHES);
    if (!is_string($body)) throw new RuntimeException('FIXTURE_INVALID');
    return ['body'=>$body,'signature'=>'sha256=' . hash_hmac('sha256', $body, $secret)];
}

function directory(string $name): string
{
    return sys_get_temp_dir() . '/topgestor-probe-' . $name . '-' . bin2hex(random_bytes(5));
}

function cleanup(string $directory): void
{
    foreach (glob($directory . '/*') ?: [] as $path) if (is_file($path)) unlink($path);
    if (is_dir($directory)) rmdir($directory);
}

function probe(
    FakeProbeApi $api,
    string $directory,
    string $secret,
    array &$logs,
    ?TopGestorRenewalCapture $capture = null,
    bool $globalAutomationEnabled = false,
    ?TopGestorWebhookPersistenceProcessor $persistenceProcessor = null,
    string $persistenceMode = 'simulate',
    ?string $persistenceEventHmacKey = null,
    ?TopGestorAdditionalSyncEnqueuer $additionalSyncEnqueuer = null,
): TopGestorWebhookProbe
{
    return new TopGestorWebhookProbe(
        $api, new TopGestorProbeDeliveryGuard($directory, $secret), $secret, '4409', 'Sistema GP', '2027-01-25',
        static function (array $metadata) use (&$logs): void { $logs[] = $metadata; },
        $capture,
        $persistenceProcessor,
        $persistenceMode,
        $persistenceEventHmacKey,
        $globalAutomationEnabled,
        $additionalSyncEnqueuer,
    );
}

/** @return array{result:array{status:int,body:array<string,mixed>},logs:list<array<string,mixed>>} */
function diagnostic(array $headers, string $body): array
{
    $logs = [];
    $service = new TopGestorWebhookDiagnostic(static function (array $metadata) use (&$logs): void { $logs[] = $metadata; });
    return ['result'=>$service->observe('POST','/webhooks/top-gestor',$headers,$body),'logs'=>$logs];
}

$secret = 'TEST_ONLY_WEBHOOK_SECRET_WITH_AT_LEAST_32_BYTES';
$jsonHeaders = ['Content-Type'=>'application/json'];
$event = signed($secret);
$validHeaders = $jsonHeaders + ['X-Hub-Signature-256'=>$event['signature']];

// Diagnostic mode is opt-in and never authenticates or processes a request.
ok(TopGestorWebhookDiagnostic::isEnabled(false)===false,'modo diagnostico desativado por padrao');
ok(TopGestorWebhookDiagnostic::isEnabled('true')===false,'modo diagnostico exige valor exato');
ok(TopGestorWebhookDiagnostic::isEnabled('1')===true,'modo diagnostico ativado somente por 1');
ok(TopGestorRenewalCapture::isEnabled(false)===false,'captura de renovacao desativada por padrao');
ok(TopGestorRenewalCapture::isEnabled('true')===false,'captura exige valor exato');
ok(TopGestorRenewalCapture::isEnabled('1')===true,'captura ativada somente por 1');
ok(TopGestorAdditionalSyncFeature::isEnqueueEnabled(false)===false,'fila adicional desligada quando variavel ausente');
ok(TopGestorAdditionalSyncFeature::isEnqueueEnabled('0')===false,'fila adicional desligada com valor 0');
ok(TopGestorAdditionalSyncFeature::isEnqueueEnabled('1')===true,'fila adicional habilitada somente com valor 1');
ok(TopGestorAdditionalSyncFeature::isEnqueueEnabled('true')===false,'fila adicional desligada com valor invalido');

$diagnostic=diagnostic($jsonHeaders,'{}');$diagnosticLog=$diagnostic['logs'][0]??[];
ok(($diagnosticLog['hmac_header_present']??true)===false,'diagnostico identifica HMAC ausente');
ok(($diagnosticLog['hmac_header_format']??'')==='absent','formato ausente registrado');
ok(($diagnosticLog['content_type']??'')==='application_json','tipo de conteudo categorizado sem valor livre');
ok(($diagnostic['result']['body']['accepted']??true)===false,'diagnostico nao aceita entrega');
ok(($diagnostic['result']['body']['authenticated']??true)===false,'diagnostico nao autentica entrega');
ok(($diagnostic['result']['body']['processed']??true)===false,'diagnostico nao processa entrega');

$diagnostic=diagnostic($jsonHeaders+['X-Hub-Signature-256'=>$event['signature']],$event['body']);
$diagnosticLog=$diagnostic['logs'][0]??[];
ok(($diagnosticLog['hmac_header_present']??false)===true,'diagnostico identifica HMAC presente');
ok(($diagnosticLog['hmac_header_format']??'')==='sha256_equals_hex_64_lowercase','formato HMAC esperado identificado');

$unexpectedSignature='not-a-supported-signature-format';
$diagnostic=diagnostic($jsonHeaders+['X-Hub-Signature-256'=>$unexpectedSignature],'{}');
ok((($diagnostic['logs'][0]??[])['hmac_header_format']??'')==='unexpected','formato HMAC inesperado identificado');

$headerSecret='TEST_ONLY_HEADER_SECRET_MUST_NOT_APPEAR';
$diagnostic=diagnostic($jsonHeaders+['X-Webhook-Secret'=>$headerSecret],'{}');
ok((($diagnostic['logs'][0]??[])['webhook_secret_header_present']??false)===true,'X-Webhook-Secret presente identificado');

$diagnostic=diagnostic($jsonHeaders+['X-Hub-Signature-256'=>$event['signature'],'X-Webhook-Secret'=>$headerSecret],$event['body']);
$diagnosticLog=$diagnostic['logs'][0]??[];
ok(($diagnosticLog['hmac_header_present']??false)===true&&($diagnosticLog['webhook_secret_header_present']??false)===true,'ambos os cabecalhos identificados');
$encodedDiagnostic=json_encode($diagnostic['logs']);
ok(is_string($encodedDiagnostic)&&!str_contains($encodedDiagnostic,$event['signature']),'assinatura ausente dos logs diagnosticos');
ok(is_string($encodedDiagnostic)&&!str_contains($encodedDiagnostic,$headerSecret),'segredo ausente dos logs diagnosticos');
ok(is_string($encodedDiagnostic)&&!str_contains($encodedDiagnostic,$event['body']),'corpo ausente dos logs diagnosticos');
ok(($diagnosticLog['database_accessed']??true)===false,'diagnostico nao acessa PostgreSQL');

$diagnostic=diagnostic($jsonHeaders,str_repeat('A',65537));
ok($diagnostic['result']['status']===413,'corpo acima do limite rejeitado no diagnostico');
ok((($diagnostic['logs'][0]??[])['validation_result']??'')==='DIAGNOSTIC_BODY_REJECTED','rejeicao por tamanho registrada');

// Sanitized customer.renewed capture.
$correlationKey='TEST_ONLY_DISTINCT_CORRELATION_KEY_32_BYTES_MINIMUM';
$capture=new TopGestorRenewalCapture($correlationKey);
$sameKeyRejected=false;
$sameKeyDirectory=directory('same-key');
try {
    $sameKeyLogs=[];
    probe(new FakeProbeApi(fixture()),$sameKeyDirectory,$secret,$sameKeyLogs,new TopGestorRenewalCapture($secret));
} catch (InvalidArgumentException $exception) {
    $sameKeyRejected=$exception->getMessage()==='CAPTURE_CORRELATION_KEY_MUST_BE_DISTINCT';
}
ok($sameKeyRejected,'chave de correlacao igual ao segredo HMAC rejeitada');
cleanup($sameKeyDirectory);
$captureBody=json_encode([
    'event'=>'customer.renewed','delivery_id'=>'delivery_capture_opaque_001','customer'=>[
        'id'=>(int) TopGestorWebhookProbe::ALLOWED_CUSTOMER_ID,'name'=>'PERSONAL_CAPTURE_FIXTURE','email'=>'private@example.invalid',
    ],
    'renewal'=>[
        'id'=>'renewal_capture_opaque_001','created_at'=>'2026-11-27T12:00:00Z',
        'new_expires_at'=>'2027-02-25','username'=>'PRIVATE_USER','password'=>'PRIVATE_PASSWORD',
    ],
    'timestamp'=>1764244800,'token'=>'PRIVATE_TOKEN','accesses'=>[['username'=>'PRIVATE_ACCESS_USER']],
],JSON_UNESCAPED_SLASHES);
if(!is_string($captureBody))throw new RuntimeException('CAPTURE_FIXTURE_INVALID');
$captureSignature='sha256='.hash_hmac('sha256',$captureBody,$secret);
$captureHeaders=$jsonHeaders+['X-Hub-Signature-256'=>$captureSignature];
$dir=directory('capture-valid');$logs=[];$api=new FakeProbeApi(fixture());$service=probe($api,$dir,$secret,$logs,$capture);
$result=$service->handle('POST','/webhooks/top-gestor',$captureHeaders,$captureBody);
ok($result['status']===200&&($result['body']['code']??'')==='RENEWAL_CAPTURE_CONFIRMED','captura valida confirmada');
ok(($result['body']['accepted']??true)===false&&($result['body']['processed']??true)===false,'captura nao aceita nem processa renovacao');
ok(($result['body']['authenticated']??false)===true,'captura confirma HMAC valido');
ok($api->calls===1,'captura consulta REST uma vez');
$captureLog=$logs[0]??[];$encodedCapture=json_encode($logs);
ok(($captureLog['expiration_vs_baseline']??'')==='after','vencimento comparado somente como after');
ok((($captureLog['rest_updated_at']??[])['format']??'')==='iso8601','updated_at registrado somente por formato');
ok((($captureLog['capture']['temporal_fields']['timestamp']??[])['format']??'')==='unix_seconds','timestamp classificado sem valor');
ok((($captureLog['capture']['identifiers']['renewal.id']??[])['format']??'')==='prefixed_opaque','identificador de renovacao classificado');
$mainIndicators=$captureLog['main_access_indicators']??[];
ok(($mainIndicators['usuario']['present']??false)===true&&($mainIndicators['usuario']['filled']??false)===true,'usuario principal indicado somente por booleanos');
ok(($mainIndicators['password']['present']??false)===true&&($mainIndicators['password']['filled']??false)===true,'password principal indicado somente por booleanos');
ok(($mainIndicators['senha']['present']??true)===false&&($mainIndicators['senha']['filled']??true)===false,'senha principal ausente indicada somente por booleanos');
ok(($mainIndicators['data_de_vencimento']['present']??false)===true&&($mainIndicators['data_de_vencimento']['valid_format']??false)===true,'vencimento principal indicado como valido');
ok(($mainIndicators['campos_no_mesmo_objeto_principal']??false)===true,'campos confirmados no mesmo objeto principal');
$deliveryCorrelation=$captureLog['capture']['identifiers']['delivery_id']['correlation_hmac']??'';
ok(is_string($deliveryCorrelation)&&strlen($deliveryCorrelation)===64,'identificador correlacionado por HMAC');
ok($deliveryCorrelation!==hash('sha256','delivery_capture_opaque_001'),'correlacao nao usa hash simples');
ok($deliveryCorrelation!==hash_hmac('sha256','delivery_capture_opaque_001',$secret),'correlacao nao reutiliza segredo HMAC do webhook');
foreach(['PERSONAL_CAPTURE_FIXTURE','private@example.invalid','PRIVATE_USER','PRIVATE_PASSWORD','PRIVATE_TOKEN','PRIVATE_ACCESS_USER','USER_FIXTURE','PASSWORD_FIXTURE','2027-02-25',$captureBody,$captureSignature,'delivery_capture_opaque_001','renewal_capture_opaque_001','2026-11-27T12:00:00Z'] as $forbidden){
    ok(is_string($encodedCapture)&&!str_contains($encodedCapture,$forbidden),'dado sensivel ausente do log de captura');
}
ok(($captureLog['database_accessed']??true)===false,'captura nao acessa PostgreSQL');cleanup($dir);

// Optional structural fields absent.
$dir=directory('capture-minimal');$logs=[];$api=new FakeProbeApi(fixture());$service=probe($api,$dir,$secret,$logs,$capture);
$result=$service->handle('POST','/webhooks/top-gestor',$validHeaders,$event['body']);$minimalLog=$logs[0]??[];
ok($result['status']===200,'captura aceita campos opcionais ausentes');
ok((($minimalLog['capture']['identifiers']['renewal.id']??[])['present']??true)===false,'identificador opcional ausente registrado');
ok((($minimalLog['capture']['temporal_fields']['timestamp']??[])['present']??true)===false,'timestamp opcional ausente registrado');cleanup($dir);

// Main access indicators cover absent, empty, unexpected and alternate password fields without values.
$indicatorCases=[];
$absentFixture=fixture();
unset($absentFixture['data']['usuario'],$absentFixture['data']['password'],$absentFixture['data']['data_de_vencimento']);
$indicatorCases[]=['absent',$absentFixture,false,false,false,false,false,false,false,false,502];
$emptyFixture=fixture();
$emptyFixture['data']['usuario']='  ';$emptyFixture['data']['password']='';$emptyFixture['data']['senha']=' ';
$indicatorCases[]=['empty',$emptyFixture,true,false,true,false,true,false,true,false,200];
$unexpectedCaptureFixture=fixture();
$unexpectedCaptureFixture['data']['usuario']=['unexpected'];$unexpectedCaptureFixture['data']['password']=123;$unexpectedCaptureFixture['data']['senha']=true;
$indicatorCases[]=['unexpected',$unexpectedCaptureFixture,true,false,true,false,true,false,true,false,200];
$senhaCaptureFixture=fixture();
unset($senhaCaptureFixture['data']['password']);$senhaCaptureFixture['data']['senha']='SENHA_CAPTURE_FIXTURE';
$indicatorCases[]=['senha',$senhaCaptureFixture,true,true,false,false,true,true,true,true,200];
$invalidDateFixture=fixture();$invalidDateFixture['data']['data_de_vencimento']='2027-02-30';
$indicatorCases[]=['invalid-date',$invalidDateFixture,true,true,true,true,false,false,false,false,502];
foreach($indicatorCases as [$caseName,$caseFixture,$usuarioPresent,$usuarioFilled,$passwordPresent,$passwordFilled,$senhaPresent,$senhaFilled,$dateValid,$sameObject,$expectedStatus]){
    $caseEvent=signed($secret,(int) TopGestorWebhookProbe::ALLOWED_CUSTOMER_ID,'indicator-'.$caseName);
    $caseHeaders=$jsonHeaders+['X-Hub-Signature-256'=>$caseEvent['signature']];
    $dir=directory('indicator-'.$caseName);$logs=[];$api=new FakeProbeApi($caseFixture);$service=probe($api,$dir,$secret,$logs,$capture);
    $result=$service->handle('POST','/webhooks/top-gestor',$caseHeaders,$caseEvent['body']);$indicatorLog=$logs[0]??[];
    $indicators=$indicatorLog['main_access_indicators']??[];
    ok($result['status']===$expectedStatus&&$api->calls===1,'caso '.$caseName.' reutiliza uma unica REST');
    ok(($indicators['usuario']['present']??null)===$usuarioPresent&&($indicators['usuario']['filled']??null)===$usuarioFilled,'caso '.$caseName.' descreve usuario');
    ok(($indicators['password']['present']??null)===$passwordPresent&&($indicators['password']['filled']??null)===$passwordFilled,'caso '.$caseName.' descreve password');
    ok(($indicators['senha']['present']??null)===$senhaPresent&&($indicators['senha']['filled']??null)===$senhaFilled,'caso '.$caseName.' descreve senha');
    ok(($indicators['data_de_vencimento']['valid_format']??null)===$dateValid,'caso '.$caseName.' valida formato do vencimento');
    ok(($indicators['campos_no_mesmo_objeto_principal']??null)===$sameObject,'caso '.$caseName.' descreve mesmo objeto principal');
    $caseLog=json_encode($logs);
    foreach(['USER_FIXTURE','PASSWORD_FIXTURE','SENHA_CAPTURE_FIXTURE','2027-02-25','2027-02-30'] as $privateValue){
        ok(is_string($caseLog)&&!str_contains($caseLog,$privateValue),'caso '.$caseName.' nao registra valores privados');
    }
    cleanup($dir);
}

/** @param callable(): mixed $bodyReader @param callable(string): mixed $endpointFactory */
function pilotBootstrapDiagnosticCode(mixed $enabled, mixed $secret, callable $bodyReader, callable $endpointFactory): string
{
    try {
        topGestorPilotApplicationBootstrap($enabled, $secret, $bodyReader, $endpointFactory);
        return 'NO_ERROR';
    } catch (Throwable $exception) {
        return topGestorPilotApplicationDiagnosticCode($exception);
    }
}

$bootstrapDependencyCalls = 0;
$validBootstrapSecret = 'TEST_ONLY_PILOT_BOOTSTRAP_SECRET_32_BYTES';
$unusedBodyReader = static function () use (&$bootstrapDependencyCalls): string {
    $bootstrapDependencyCalls++;
    return '{}';
};
$unusedEndpointFactory = static function (string $secret) use (&$bootstrapDependencyCalls): stdClass {
    $bootstrapDependencyCalls++;
    return new stdClass();
};
ok(
    pilotBootstrapDiagnosticCode('0', $validBootstrapSecret, $unusedBodyReader, $unusedEndpointFactory)
        === 'PILOT_APPLICATION_DISABLED' && $bootstrapDependencyCalls === 0,
    'bootstrap diagnostica endpoint desativado sem iniciar dependencias',
);
ok(
    pilotBootstrapDiagnosticCode('1', false, $unusedBodyReader, $unusedEndpointFactory)
        === 'PILOT_APPLICATION_SECRET_MISSING' && $bootstrapDependencyCalls === 0,
    'bootstrap diagnostica segredo ausente sem iniciar dependencias',
);
ok(
    pilotBootstrapDiagnosticCode('1', 'short-secret', $unusedBodyReader, $unusedEndpointFactory)
        === 'PILOT_APPLICATION_SECRET_TOO_SHORT' && $bootstrapDependencyCalls === 0,
    'bootstrap diagnostica segredo curto sem iniciar dependencias',
);
ok(
    pilotBootstrapDiagnosticCode('1', $validBootstrapSecret."\n", $unusedBodyReader, $unusedEndpointFactory)
        === 'PILOT_APPLICATION_SECRET_INVALID_FORMAT' && $bootstrapDependencyCalls === 0,
    'bootstrap diagnostica whitespace no segredo sem iniciar dependencias',
);

$bodyUnavailableCalls = 0;
$bodyUnavailableCode = pilotBootstrapDiagnosticCode(
    '1',
    $validBootstrapSecret,
    static function () use (&$bodyUnavailableCalls): false {
        $bodyUnavailableCalls++;
        return false;
    },
    static function (string $secret) use (&$bodyUnavailableCalls): stdClass {
        $bodyUnavailableCalls += 100;
        return new stdClass();
    },
);
ok(
    $bodyUnavailableCode === 'PILOT_APPLICATION_BODY_UNAVAILABLE' && $bodyUnavailableCalls === 1,
    'bootstrap diagnostica corpo indisponivel sem construir endpoint',
);

$endpointInitCalls = 0;
$endpointInitCode = pilotBootstrapDiagnosticCode(
    '1',
    $validBootstrapSecret,
    static function () use (&$endpointInitCalls): string {
        $endpointInitCalls++;
        return '{}';
    },
    static function (string $secret) use (&$endpointInitCalls): never {
        $endpointInitCalls++;
        throw new RuntimeException('PRIVATE_ENDPOINT_INIT_MESSAGE');
    },
);
ok(
    $endpointInitCode === 'PILOT_APPLICATION_ENDPOINT_INIT_FAILED' && $endpointInitCalls === 2,
    'bootstrap sanitiza falha de construcao sem executar aplicacao',
);
ok(
    topGestorPilotApplicationDiagnosticCode(new RuntimeException('PRIVATE_INTERNAL_MESSAGE'))
        === 'PILOT_APPLICATION_ENDPOINT_INIT_FAILED',
    'diagnostico nao retorna mensagem interna desconhecida',
);

$successfulBootstrapCalls = 0;
$successfulBootstrap = topGestorPilotApplicationBootstrap(
    '1',
    $validBootstrapSecret,
    static function () use (&$successfulBootstrapCalls): string {
        $successfulBootstrapCalls++;
        return '{}';
    },
    static function (string $secret) use (&$successfulBootstrapCalls): stdClass {
        $successfulBootstrapCalls++;
        return new stdClass();
    },
);
ok(
    $successfulBootstrapCalls === 2 && $successfulBootstrap['body'] === '{}'
        && $successfulBootstrap['endpoint'] instanceof stdClass,
    'bootstrap valido apenas prepara endpoint e nao aciona caminho de escrita',
);
ok(
    topGestorPilotApplicationEnabledDiagnostic(false)
        === ['enabled_received'=>false,'enabled_recognized'=>false],
    'diagnostico informa variavel de ativacao ausente sem revelar valor',
);
ok(
    topGestorPilotApplicationEnabledDiagnostic('0')
        === ['enabled_received'=>true,'enabled_recognized'=>false],
    'diagnostico informa variavel recebida mas nao reconhecida sem revelar valor',
);
ok(
    topGestorPilotApplicationEnabledDiagnostic("1\n")
        === ['enabled_received'=>true,'enabled_recognized'=>false],
    'diagnostico rejeita ativacao com caractere adicional',
);
ok(
    topGestorPilotApplicationEnabledDiagnostic('1')
        === ['enabled_received'=>true,'enabled_recognized'=>true],
    'diagnostico reconhece ENABLED igual a string exata 1',
);

final class FakePilotSimulationProcessor implements TopGestorWebhookPersistenceProcessor
{
    public int $calls = 0;
    /** @var list<array<string,mixed>> */
    public array $contexts = [];
    /** @var list<string> */
    public array $modes = [];

    public function process(array $mainCustomer, array $eventContext, string $mode = 'simulate'): array
    {
        $this->calls++;
        $this->contexts[] = $eventContext;
        $this->modes[] = $mode;
        if ($mode !== TopGestorPostgresProcessor::MODE_SIMULATE) {
            throw new RuntimeException('WRITE_MODE_FORBIDDEN_IN_TEST');
        }
        return ['status'=>'simulado','matched_count'=>1,
            'results'=>[['sistema_id'=>753,'cliente_id'=>470,'status'=>'simulado']],
            'writes_executed'=>0];
    }
}

final class FakeMainWriteProcessor implements TopGestorWebhookPersistenceProcessor
{
    public int $calls = 0;

    public function process(array $mainCustomer, array $eventContext, string $mode = 'simulate'): array
    {
        $this->calls++;
        if ($mode !== 'write') {
            throw new RuntimeException('WRITE_MODE_REQUIRED_IN_TEST');
        }
        return ['status'=>'aplicado','matched_count'=>1,'writes_executed'=>1];
    }
}

final class FakeAdditionalSyncEnqueuer implements TopGestorAdditionalSyncEnqueuer
{
    public int $calls = 0;

    public function enqueue(array $customer, array $eventContext): array
    {
        $this->calls++;
        return ['accesses_considered'=>1,'jobs_queued'=>1];
    }
}

final class FakeAdditionalAccessSystemReader implements TopGestorAdditionalAccessSystemReader
{
    public int $calls = 0;
    /** @param array{usuario:string,senha:string}|null $credentials */
    public function __construct(private readonly ?array $credentials) {}
    public function credentialsFor(int $systemId, int $clientId): ?array
    {
        $this->calls++;
        ok($systemId === 756 && $clientId === 470, 'diagnostico consulta somente sistema e cliente fixos');
        return $this->credentials;
    }
}

final class FakeAdditionalAccessDiagnosticLimiter implements TopGestorAdditionalAccessDiagnosticLimiter
{
    public int $calls = 0;
    public function __construct(private bool $available = true) {}
    public function claim(): bool
    {
        $this->calls++;
        if (!$this->available) return false;
        $this->available = false;
        return true;
    }
}

$diagnosticSecret = 'TEST_ONLY_ADDITIONAL_DIAGNOSTIC_SECRET_32_BYTES';
$diagnosticHeaders = static function (string $secret, ?int $at = null): array {
    $timestamp = (string)($at ?? time());
    $message = 'POST'."\n".TopGestorAdditionalAccessDiagnostic::PATH."\n".$timestamp;
    return [
        'X-Topmaster-Diagnostic-Timestamp'=>$timestamp,
        'X-Topmaster-Diagnostic-Signature'=>'sha256='.hash_hmac('sha256', $message, $secret),
    ];
};
$diagnosticApi = new FakeProbeApi(['data'=>[
    'id'=>143502,
    'usuario'=>'MAIN_DIAGNOSTIC_USER',
    'password'=>'MAIN_DIAGNOSTIC_PASSWORD',
    'accesses'=>[
        ['usuario'=>'MAIN_DIAGNOSTIC_USER','senha'=>'MAIN_DIAGNOSTIC_PASSWORD'],
        ['username'=>'INVICTUS_DIAGNOSTIC_USER','password'=>'INVICTUS_DIAGNOSTIC_PASSWORD'],
        ['usuario'=>'INCOMPLETE_DIAGNOSTIC_USER'],
    ],
]]);
$diagnosticReader = new FakeAdditionalAccessSystemReader([
    'usuario'=>'INVICTUS_DIAGNOSTIC_USER',
    'senha'=>'INVICTUS_DIAGNOSTIC_PASSWORD',
]);
$diagnosticLimiter = new FakeAdditionalAccessDiagnosticLimiter();
$additionalDiagnostic = new TopGestorAdditionalAccessDiagnostic(
    $diagnosticSecret,
    $diagnosticApi,
    $diagnosticReader,
    $diagnosticLimiter,
);
$unauthorizedDiagnostic = $additionalDiagnostic->handle(
    'POST',
    TopGestorAdditionalAccessDiagnostic::PATH,
    $diagnosticHeaders('invalid-secret-that-is-not-the-configured-one'),
);
ok($unauthorizedDiagnostic['status']===401&&$diagnosticApi->calls===0&&$diagnosticReader->calls===0,
    'diagnostico adicional rejeita autenticacao antes de REST ou banco');
$staleDiagnostic = $additionalDiagnostic->handle(
    'POST',
    TopGestorAdditionalAccessDiagnostic::PATH,
    $diagnosticHeaders($diagnosticSecret, time()-301),
);
ok($staleDiagnostic['status']===401&&$diagnosticApi->calls===0&&$diagnosticReader->calls===0,
    'diagnostico adicional rejeita assinatura expirada antes de REST ou banco');
$additionalDiagnosticResult = $additionalDiagnostic->handle(
    'POST',
    TopGestorAdditionalAccessDiagnostic::PATH,
    $diagnosticHeaders($diagnosticSecret),
);
$additionalIndicators = $additionalDiagnosticResult['body'];
ok($additionalDiagnosticResult['status']===200, 'diagnostico adicional autenticado conclui uma unica leitura');
ok(array_keys($additionalIndicators)===[
    'accesses_location','accesses_count','accesses_with_required_fields',
    'primary_credentials_present','primary_present_in_accesses','invictus_756_present',
], 'diagnostico adicional retorna somente os seis indicadores sanitizados');
ok($additionalIndicators===[
    'accesses_location'=>'customer.accesses',
    'accesses_count'=>3,
    'accesses_with_required_fields'=>2,
    'primary_credentials_present'=>true,
    'primary_present_in_accesses'=>true,
    'invictus_756_present'=>true,
], 'diagnostico adicional usa aliases e comparacao exata do enfileirador');
ok($diagnosticApi->customerIds===['143502'], 'diagnostico REST aceita somente o cliente externo fixo');
$diagnosticSerialized = json_encode($additionalDiagnosticResult);
foreach (['MAIN_DIAGNOSTIC_USER','MAIN_DIAGNOSTIC_PASSWORD','INVICTUS_DIAGNOSTIC_USER','INVICTUS_DIAGNOSTIC_PASSWORD'] as $forbidden) {
    ok(is_string($diagnosticSerialized)&&!str_contains($diagnosticSerialized,$forbidden), 'diagnostico adicional nao devolve dados sensiveis');
}
$repeatedDiagnostic = $additionalDiagnostic->handle(
    'POST',
    TopGestorAdditionalAccessDiagnostic::PATH,
    $diagnosticHeaders($diagnosticSecret),
);
ok($repeatedDiagnostic['status']===409&&$diagnosticApi->calls===1,
    'diagnostico adicional limita o deploy a uma unica consulta REST');

$absentApi = new FakeProbeApi(['data'=>[
    'id'=>143502,'usuario'=>'MAIN_USER','password'=>'MAIN_PASSWORD',
]]);
$absentDiagnostic = new TopGestorAdditionalAccessDiagnostic(
    $diagnosticSecret,
    $absentApi,
    new FakeAdditionalAccessSystemReader(['usuario'=>'INV_USER','senha'=>'INV_PASSWORD']),
    new FakeAdditionalAccessDiagnosticLimiter(),
);
$absentResult = $absentDiagnostic->handle('POST', TopGestorAdditionalAccessDiagnostic::PATH,
    $diagnosticHeaders($diagnosticSecret));
ok($absentResult['body'] === [
    'accesses_location'=>'absent',
    'accesses_count'=>0,
    'accesses_with_required_fields'=>0,
    'primary_credentials_present'=>true,
    'primary_present_in_accesses'=>false,
    'invictus_756_present'=>false,
], 'diagnostico adicional trata ausencia de accesses sem inferir correspondencias');

$failedApi = new FakeProbeApi(new RuntimeException('PRIVATE_REST_RESPONSE_OR_TOKEN'));
$failedDiagnostic = new TopGestorAdditionalAccessDiagnostic(
    $diagnosticSecret,
    $failedApi,
    new FakeAdditionalAccessSystemReader(['usuario'=>'INV_USER','senha'=>'INV_PASSWORD']),
    new FakeAdditionalAccessDiagnosticLimiter(),
);
$failedResult = $failedDiagnostic->handle('POST', TopGestorAdditionalAccessDiagnostic::PATH,
    $diagnosticHeaders($diagnosticSecret));
ok($failedResult === ['status'=>503,'body'=>['error'=>'DIAGNOSTIC_UNAVAILABLE']],
    'diagnostico adicional sanitiza resposta REST inesperada');
ok(!str_contains((string)json_encode($failedResult),'PRIVATE_REST_RESPONSE_OR_TOKEN'),
    'diagnostico adicional nao devolve mensagem de excecao sensivel');

$scope = new TopGestorAdditionalSyncScope('143502:470');
ok($scope->allows(143502,470), 'escopo permite somente o vinculo externo e local configurado');
ok(!$scope->allows(143502,471)&&!$scope->allows(143528,470), 'escopo rejeita cliente local ou externo divergente');
ok($scope->localClientFor(143502)===470&&$scope->localClientFor(143528)===null,
    'escopo resolve cliente local sem aceitar evento externo nao autorizado');

// Temporary, sanitized observation for Top Gestor customers 143528 and 143502.
$observationLog = static function (array $logs): ?array {
    foreach ($logs as $log) {
        if (($log['result'] ?? null) === 'additional_accesses_structure_observed') return $log;
    }
    return null;
};

$nestedFixture = fixture(customerId: 143528);
$nestedFixture['data']['accesses'] = [
    ['username'=>'USER_FIXTURE', 'password'=>'PASSWORD_FIXTURE'],
    ['usuario'=>'ADDITIONAL_USER', 'senha'=>'ADDITIONAL_PASSWORD'],
    ['username'=>'INCOMPLETE_USER'],
    'INVALID_ACCESS',
];
$nestedEvent = signed($secret, 143528, 'delivery-observation-nested');
$nestedDirectory = directory('observation-nested');
$nestedLogs = [];
$nestedResult = probe(
    new FakeProbeApi($nestedFixture),
    $nestedDirectory,
    $secret,
    $nestedLogs,
    globalAutomationEnabled: true,
)->handle(
    'POST',
    '/webhooks/top-gestor',
    $jsonHeaders + ['X-Hub-Signature-256'=>$nestedEvent['signature']],
    $nestedEvent['body'],
);
$nestedObservation = $observationLog($nestedLogs);
ok($nestedResult['status']===200&&($nestedResult['body']['code']??'')==='PROBE_CONFIRMED', 'observacao preserva resposta HTTP normal');
ok(($nestedObservation['accesses_location']??null)==='customer.accesses', 'observacao reconhece customer.accesses antes da normalizacao');
ok(($nestedObservation['accesses_count']??null)===4, 'observacao conta todos os acessos sem registrar conteudo');
ok(($nestedObservation['accesses_with_required_fields']??null)===2, 'observacao conta acessos com os campos obrigatorios');
ok(($nestedObservation['primary_credentials_present']??null)===true, 'observacao identifica presenca das credenciais principais');
ok(($nestedObservation['primary_present_in_accesses']??null)===true, 'observacao identifica principal entre os acessos');
$encodedNestedLogs = json_encode($nestedLogs);
foreach (['USER_FIXTURE','PASSWORD_FIXTURE','ADDITIONAL_USER','ADDITIONAL_PASSWORD','INCOMPLETE_USER'] as $forbidden) {
    ok(is_string($encodedNestedLogs)&&!str_contains($encodedNestedLogs,$forbidden), 'observacao nao registra credenciais');
}
cleanup($nestedDirectory);

$rootFixture = fixture(customerId: 143502);
unset($rootFixture['data']['accesses']);
$rootFixture['accesses'] = [['username'=>'ROOT_USER', 'password'=>'ROOT_PASSWORD']];
$rootEvent = signed($secret, 143502, 'delivery-observation-root');
$rootDirectory = directory('observation-root');
$rootLogs = [];
$rootResult = probe(
    new FakeProbeApi($rootFixture),
    $rootDirectory,
    $secret,
    $rootLogs,
    globalAutomationEnabled: true,
)->handle(
    'POST',
    '/webhooks/top-gestor',
    $jsonHeaders + ['X-Hub-Signature-256'=>$rootEvent['signature']],
    $rootEvent['body'],
);
$rootObservation = $observationLog($rootLogs);
ok($rootResult['status']===200&&($rootResult['body']['code']??'')==='PROBE_CONFIRMED', 'normalizacao de root.accesses preserva processamento');
ok(($rootObservation['accesses_location']??null)==='root.accesses', 'observacao reconhece root.accesses antes da normalizacao');
ok(($rootObservation['accesses_count']??null)===1&&($rootObservation['accesses_with_required_fields']??null)===1, 'observacao contabiliza root.accesses');
ok(($rootObservation['primary_present_in_accesses']??null)===false, 'observacao distingue acesso adicional do principal');
$encodedRootLogs = json_encode($rootLogs);
ok(is_string($encodedRootLogs)&&!str_contains($encodedRootLogs,'ROOT_USER')&&!str_contains($encodedRootLogs,'ROOT_PASSWORD'), 'root.accesses permanece sanitizado');
cleanup($rootDirectory);

$invalidFixture = fixture(customerId: 143528);
$invalidFixture['data']['accesses'] = ['not'=>'a-list'];
$invalidEvent = signed($secret, 143528, 'delivery-observation-invalid');
$invalidDirectory = directory('observation-invalid');
$invalidLogs = [];
$invalidResult = probe(
    new FakeProbeApi($invalidFixture),
    $invalidDirectory,
    $secret,
    $invalidLogs,
    globalAutomationEnabled: true,
)->handle(
    'POST',
    '/webhooks/top-gestor',
    $jsonHeaders + ['X-Hub-Signature-256'=>$invalidEvent['signature']],
    $invalidEvent['body'],
);
$invalidObservation = $observationLog($invalidLogs);
ok($invalidResult['status']===200&&($invalidObservation['accesses_location']??null)==='invalid', 'estrutura invalida e observada sem interromper webhook');
ok(($invalidObservation['accesses_count']??null)===0&&($invalidObservation['accesses_with_required_fields']??null)===0, 'estrutura invalida nao produz contagens enganosas');
cleanup($invalidDirectory);

$otherCustomerFixture = fixture(customerId: 36);
$otherCustomerEvent = signed($secret, 36, 'delivery-observation-other-customer');
$otherCustomerDirectory = directory('observation-other-customer');
$otherCustomerLogs = [];
$otherCustomerResult = probe(
    new FakeProbeApi($otherCustomerFixture),
    $otherCustomerDirectory,
    $secret,
    $otherCustomerLogs,
    globalAutomationEnabled: true,
)->handle(
    'POST',
    '/webhooks/top-gestor',
    $jsonHeaders + ['X-Hub-Signature-256'=>$otherCustomerEvent['signature']],
    $otherCustomerEvent['body'],
);
ok($otherCustomerResult['status']===200&&$observationLog($otherCustomerLogs)===null, 'observacao nao registra informacoes de outros clientes');
cleanup($otherCustomerDirectory);

$failingObservationFixture = fixture(customerId: 143528);
$failingObservationEvent = signed($secret, 143528, 'delivery-observation-logger-failure');
$failingObservationDirectory = directory('observation-logger-failure');
$failingObservationLogs = [];
$mainWriteProcessor = new FakeMainWriteProcessor();
$failingObservationProbe = new TopGestorWebhookProbe(
    new FakeProbeApi($failingObservationFixture),
    new TopGestorProbeDeliveryGuard($failingObservationDirectory, $secret),
    $secret,
    '4409',
    'Sistema GP',
    '2027-01-25',
    static function (array $metadata) use (&$failingObservationLogs): void {
        if (($metadata['result'] ?? null) === 'additional_accesses_structure_observed') {
            throw new RuntimeException('OBSERVATION_LOGGER_FAILURE');
        }
        $failingObservationLogs[] = $metadata;
    },
    null,
    $mainWriteProcessor,
    'write',
    'TEST_ONLY_PERSISTENCE_EVENT_KEY_32_BYTES',
    true,
    null,
);
$failingObservationResult = $failingObservationProbe->handle(
    'POST',
    '/webhooks/top-gestor',
    $jsonHeaders + ['X-Hub-Signature-256'=>$failingObservationEvent['signature']],
    $failingObservationEvent['body'],
);
ok($failingObservationResult['status']===200&&($failingObservationResult['body']['code']??'')==='PROBE_CONFIRMED', 'falha da observacao nao altera resposta HTTP');
ok($mainWriteProcessor->calls===1, 'falha da observacao nao impede persistencia principal');
cleanup($failingObservationDirectory);

$connectionDiagnosticSecret = 'TEST_ONLY_CONNECTION_DIAGNOSTIC_SECRET_32_BYTES';
$connectionCheckCalls = 0;
$connectionDiagnostic = new TopGestorConnectionDiagnostic(
    $connectionDiagnosticSecret,
    static function () use (&$connectionCheckCalls): bool {
        $connectionCheckCalls++;
        return true;
    },
);
$deniedConnectionDiagnostic = $connectionDiagnostic->handle(
    'GET',
    TopGestorConnectionDiagnostic::PATH,
    [],
);
ok($deniedConnectionDiagnostic === ['status'=>401,'code'=>'AUTHENTICATION_FAILED'], 'diagnostico PostgreSQL rejeita acesso sem autenticacao');
ok($connectionCheckCalls === 0, 'acesso negado nao tenta conectar ao PostgreSQL');

$validConnectionDiagnostic = $connectionDiagnostic->handle(
    'GET',
    TopGestorConnectionDiagnostic::PATH,
    ['Authorization'=>'Bearer '.$connectionDiagnosticSecret],
);
ok($validConnectionDiagnostic === ['status'=>200,'code'=>'CONNECTION_OK'], 'diagnostico PostgreSQL aceita segredo independente valido');
ok($connectionCheckCalls === 1, 'autenticacao valida executa uma unica verificacao');

$failedConnectionDiagnostic = new TopGestorConnectionDiagnostic(
    $connectionDiagnosticSecret,
    static function (): bool { throw new PDOException('PRIVATE_DATABASE_MESSAGE', 0); },
);
$failedConnectionResult = $failedConnectionDiagnostic->handle(
    'GET',
    TopGestorConnectionDiagnostic::PATH,
    ['authorization'=>'Bearer '.$connectionDiagnosticSecret],
);
ok($failedConnectionResult === ['status'=>503,'code'=>'CONNECTION_FAILED'], 'falha PostgreSQL retorna somente codigo sanitizado');
ok(!str_contains(json_encode($failedConnectionResult) ?: '', 'PRIVATE_DATABASE_MESSAGE'), 'falha nao expoe mensagem do banco');

ok(preg_match('/\A\s*SELECT\b/i', TopGestorPostgresConnectionCheck::READ_ONLY_SQL) === 1, 'diagnostico PostgreSQL usa SELECT');
ok(preg_match('/\b(INSERT|UPDATE|DELETE|ALTER|CREATE|DROP|TRUNCATE|GRANT|REVOKE)\b/i', TopGestorPostgresConnectionCheck::READ_ONLY_SQL) === 0, 'diagnostico PostgreSQL nao possui instrucao de escrita ou DDL');

$pilotSimulationSecret = 'TEST_ONLY_PILOT_SIMULATION_SECRET_32_BYTES';
$pilotProcessor = new FakePilotSimulationProcessor();
$pilotApi = new FakeProbeApi(fixture());
$pilotService = new TopGestorControlledSimulationService(
    $pilotApi,
    $pilotProcessor,
    'TEST_ONLY_EVENT_KEY_SECRET_WITH_32_BYTES',
);
$pilotEndpointCalls = 0;
$pilotEndpoint = new TopGestorPilotSimulationEndpoint(
    $pilotSimulationSecret,
    static function (int $customerId) use ($pilotService, &$pilotEndpointCalls): array {
        $pilotEndpointCalls++;
        return $pilotService->simulate($customerId);
    },
);
$pilotBody = json_encode(['customer_id'=>143502], JSON_UNESCAPED_SLASHES);
if (!is_string($pilotBody)) throw new RuntimeException('PILOT_TEST_BODY_INVALID');

$pilotDenied = $pilotEndpoint->handle('POST',TopGestorPilotSimulationEndpoint::PATH,[],$pilotBody,'simulate');
ok($pilotDenied['status']===401&&($pilotDenied['body']['code']??'')==='AUTHENTICATION_FAILED','simulacao piloto rejeita acesso sem autenticacao');
ok($pilotEndpointCalls===0,'acesso negado nao consulta REST nem PostgreSQL');

$pilotHeaders = ['Authorization'=>'Bearer '.$pilotSimulationSecret];
$foreignPilotBody = json_encode(['customer_id'=>999999], JSON_UNESCAPED_SLASHES);
$pilotForeign = $pilotEndpoint->handle('POST',TopGestorPilotSimulationEndpoint::PATH,$pilotHeaders,(string)$foreignPilotBody,'simulate');
ok($pilotForeign['status']===403&&($pilotForeign['body']['code']??'')==='CUSTOMER_NOT_ALLOWED','simulacao piloto rejeita cliente diferente');
ok($pilotEndpointCalls===0,'cliente diferente nao consulta REST nem PostgreSQL');

$pilotWrongMode = $pilotEndpoint->handle('POST',TopGestorPilotSimulationEndpoint::PATH,$pilotHeaders,$pilotBody,'write');
ok($pilotWrongMode['status']===409&&($pilotWrongMode['body']['code']??'')==='SIMULATE_MODE_REQUIRED','simulacao piloto recusa modo write');
ok($pilotEndpointCalls===0,'modo write recusado antes de qualquer processamento');

$pilotModeOverrideBody = json_encode(['customer_id'=>143502,'mode'=>'write'], JSON_UNESCAPED_SLASHES);
$pilotModeOverride = $pilotEndpoint->handle('POST',TopGestorPilotSimulationEndpoint::PATH,$pilotHeaders,(string)$pilotModeOverrideBody,'simulate');
ok($pilotModeOverride['status']===403&&($pilotModeOverride['body']['code']??'')==='CUSTOMER_NOT_ALLOWED','simulacao piloto nao aceita modo por parametro HTTP');

$pilotSuccess = $pilotEndpoint->handle('POST',TopGestorPilotSimulationEndpoint::PATH,$pilotHeaders,$pilotBody,'simulate');
ok($pilotSuccess['status']===200&&($pilotSuccess['body']['status']??'')==='simulado','simulacao piloto confirma REST e processa cliente permitido');
ok(($pilotSuccess['body']['matched_count']??0)===1&&($pilotSuccess['body']['conflicts']??-1)===0,'simulacao piloto retorna contagens sanitizadas');
ok(($pilotSuccess['body']['writes_executed']??-1)===0&&$pilotProcessor->modes===['simulate'],'simulacao piloto forca simulate e nao altera sistemas');

$firstPilotKey=$pilotProcessor->contexts[0]['event_key']??null;
$pilotService->simulate(143502);
$secondPilotKey=$pilotProcessor->contexts[1]['event_key']??null;
ok(is_string($firstPilotKey)&&$firstPilotKey===$secondPilotKey,'reconfirmacao identica reutiliza chave deterministica para idempotencia e concorrencia');

$processorFailureEndpoint = new TopGestorPilotSimulationEndpoint(
    $pilotSimulationSecret,
    static fn (): array => ['result'=>['status'=>'falha','code'=>'PERSISTENCE_TRANSACTION_FAILED','writes_executed'=>0]],
);
$processorFailure = $processorFailureEndpoint->handle('POST',TopGestorPilotSimulationEndpoint::PATH,$pilotHeaders,$pilotBody,'simulate');
ok($processorFailure['status']===503&&($processorFailure['body']['code']??'')==='PERSISTENCE_TRANSACTION_FAILED','falha sanitizada do processador preserva codigo e retorna indisponibilidade');

$failingPilotEndpoint = new TopGestorPilotSimulationEndpoint(
    $pilotSimulationSecret,
    static function (): array { throw new RuntimeException('PRIVATE_REST_OR_DATABASE_MESSAGE'); },
);
$failedPilot = $failingPilotEndpoint->handle('POST',TopGestorPilotSimulationEndpoint::PATH,$pilotHeaders,$pilotBody,'simulate');
$serializedFailedPilot=json_encode($failedPilot);
ok($failedPilot['status']===503&&($failedPilot['body']['code']??'')==='PILOT_SIMULATION_FAILED','falha da simulacao piloto retorna codigo seguro');
ok(is_string($serializedFailedPilot)&&!str_contains($serializedFailedPilot,'PRIVATE_REST_OR_DATABASE_MESSAGE'),'falha da simulacao piloto nao expoe detalhes internos');

$pilotApplicationSecret = 'TEST_ONLY_PILOT_APPLICATION_SECRET_32_BYTES';
$pilotApplicationHeaders = ['Authorization'=>'Bearer '.$pilotApplicationSecret];
$pilotApplicationCalls = 0;
$pilotApplicationEndpoint = new TopGestorPilotApplicationEndpoint(
    $pilotApplicationSecret,
    static function () use (&$pilotApplicationCalls): array {
        $pilotApplicationCalls++;
        return ['status'=>'aplicado','writes_executed'=>1];
    },
);
$applicationDenied = $pilotApplicationEndpoint->handle(
    'POST', TopGestorPilotApplicationEndpoint::PATH, [], '{}', 'write',
);
ok($applicationDenied['status']===401&&$pilotApplicationCalls===0,'aplicacao piloto rejeita autenticacao invalida antes de qualquer dependencia');

$applicationSimulate = $pilotApplicationEndpoint->handle(
    'POST', TopGestorPilotApplicationEndpoint::PATH, $pilotApplicationHeaders, '{}', 'simulate',
);
ok($applicationSimulate['status']===409&&($applicationSimulate['body']['code']??'')==='WRITE_MODE_REQUIRED'&&$pilotApplicationCalls===0,'aplicacao piloto permanece bloqueada sem modo de aplicacao independente');

$applicationUnsafeWebhookMode = $pilotApplicationEndpoint->handle(
    'POST', TopGestorPilotApplicationEndpoint::PATH, $pilotApplicationHeaders, '{}', 'write', 'write',
);
ok($applicationUnsafeWebhookMode['status']===409&&($applicationUnsafeWebhookMode['body']['code']??'')==='PERSISTENCE_MODE_MUST_REMAIN_SIMULATE'&&$pilotApplicationCalls===0,'aplicacao piloto exige que o webhook operacional permaneça em simulate');

$applicationScope = $pilotApplicationEndpoint->handle(
    'POST', TopGestorPilotApplicationEndpoint::PATH, $pilotApplicationHeaders,
    '{"customer_id":143502,"system_id":753}', 'write',
);
ok($applicationScope['status']===403&&($applicationScope['body']['code']??'')==='SCOPE_NOT_ALLOWED'&&$pilotApplicationCalls===0,'aplicacao piloto rejeita qualquer tentativa HTTP de selecionar ou ampliar escopo');

$applicationSuccess = $pilotApplicationEndpoint->handle(
    'POST', TopGestorPilotApplicationEndpoint::PATH, $pilotApplicationHeaders, '{}', 'write',
);
ok($applicationSuccess['status']===200&&($applicationSuccess['body']['status']??'')==='aplicado'&&($applicationSuccess['body']['writes_executed']??0)===1,'aplicacao piloto aceita somente corpo vazio e uma unica escrita controlada');
ok(($applicationSuccess['body']['customer_id']??0)===143502&&($applicationSuccess['body']['client_id']??0)===470&&($applicationSuccess['body']['system_id']??0)===753,'resposta da aplicacao preserva escopo fixado em codigo');

$applicationConflictEndpoint = new TopGestorPilotApplicationEndpoint(
    $pilotApplicationSecret,
    static fn (): array => ['status'=>'conflito','code'=>'RECOVERY_BASELINE_CONFLICT','writes_executed'=>0],
);
$applicationConflict = $applicationConflictEndpoint->handle(
    'POST', TopGestorPilotApplicationEndpoint::PATH, $pilotApplicationHeaders, '{}', 'write',
);
ok($applicationConflict['status']===409&&($applicationConflict['body']['writes_executed']??-1)===0,'aplicacao piloto preserva conflito de baseline sem escrita');

$applicationDuplicateEndpoint = new TopGestorPilotApplicationEndpoint(
    $pilotApplicationSecret,
    static fn (): array => ['status'=>'falha','code'=>'RECOVERY_CONFLICT','writes_executed'=>0],
);
$applicationDuplicate = $applicationDuplicateEndpoint->handle(
    'POST', TopGestorPilotApplicationEndpoint::PATH, $pilotApplicationHeaders, '{}', 'write',
);
ok($applicationDuplicate['status']===409&&($applicationDuplicate['body']['code']??'')==='RECOVERY_CONFLICT','aplicacao repetida e recusada pela idempotencia persistente');

$applicationFailureEndpoint = new TopGestorPilotApplicationEndpoint(
    $pilotApplicationSecret,
    static function (): array { throw new RuntimeException('PRIVATE_REST_OR_DATABASE_MESSAGE'); },
);
$applicationFailure = $applicationFailureEndpoint->handle(
    'POST', TopGestorPilotApplicationEndpoint::PATH, $pilotApplicationHeaders, '{}', 'write',
);
$serializedApplicationFailure = json_encode($applicationFailure);
ok($applicationFailure['status']===503&&($applicationFailure['body']['code']??'')==='PILOT_APPLICATION_FAILED','falha da aplicacao piloto retorna codigo sanitizado');
ok(is_string($serializedApplicationFailure)&&!str_contains($serializedApplicationFailure,'PRIVATE_REST_OR_DATABASE_MESSAGE'),'falha da aplicacao piloto nao expoe detalhes internos');

$confirmedPilotCustomer = ['data'=>[
    'id'=>143502,'usuario'=>'PILOT_USER_FIXTURE','password'=>'PILOT_PASSWORD_FIXTURE',
    'data_de_vencimento'=>'2026-12-28',
]];
$recoveryCalls = 0;
$recoveryEventKey = null;
$applicationService = new TopGestorControlledPilotApplicationService(
    new FakeProbeApi($confirmedPilotCustomer),
    static function (string $eventKey, array $customer) use (&$recoveryCalls, &$recoveryEventKey): array {
        $recoveryCalls++;
        $recoveryEventKey = $eventKey;
        ok(($customer['id']??0)===143502&&($customer['data_de_vencimento']??'')==='2026-12-28','servico entrega ao recovery somente confirmacao REST do piloto');
        return ['status'=>'aplicado','writes_executed'=>1];
    },
    'TEST_ONLY_EVENT_KEY_SECRET_WITH_32_BYTES',
);
$applicationServiceResult = $applicationService->apply();
ok(($applicationServiceResult['status']??'')==='aplicado'&&$recoveryCalls===1,'servico reconfirma REST antes de recuperar simulacao persistida');
ok($recoveryEventKey===TopGestorControlledSimulationService::eventKey(143502,'2026-12-28','TEST_ONLY_EVENT_KEY_SECRET_WITH_32_BYTES'),'aplicacao reutiliza a mesma chave deterministica da simulacao');

$wrongExpirationCustomer = $confirmedPilotCustomer;
$wrongExpirationCustomer['data']['data_de_vencimento'] = '2027-01-28';
$wrongExpirationRecoveryCalls = 0;
$wrongExpirationService = new TopGestorControlledPilotApplicationService(
    new FakeProbeApi($wrongExpirationCustomer),
    static function () use (&$wrongExpirationRecoveryCalls): array {
        $wrongExpirationRecoveryCalls++;
        return ['status'=>'aplicado','writes_executed'=>1];
    },
    'TEST_ONLY_EVENT_KEY_SECRET_WITH_32_BYTES',
);
try {
    $wrongExpirationService->apply();
    ok(false,'vencimento REST divergente deveria ser recusado');
} catch (RuntimeException) {
    ok($wrongExpirationRecoveryCalls===0,'vencimento REST divergente e recusado antes da transacao');
}

// Capture mode still rejects invalid authentication and unauthorized input before REST.
$dir=directory('capture-signature');$logs=[];$api=new FakeProbeApi(fixture());$service=probe($api,$dir,$secret,$logs,$capture);
$result=$service->handle('POST','/webhooks/top-gestor',$jsonHeaders+['X-Hub-Signature-256'=>'sha256='.str_repeat('0',64)],$captureBody);
ok($result['status']===401&&$api->calls===0,'captura rejeita HMAC invalido sem REST');
ok(!array_key_exists('main_access_indicators',$logs[0]??[]),'HMAC invalido nao gera indicadores REST');cleanup($dir);

$foreignCapture=signed($secret,999999,'foreign-capture');
$dir=directory('capture-foreign');$logs=[];$api=new FakeProbeApi(fixture());$service=probe($api,$dir,$secret,$logs,$capture);
$result=$service->handle('POST','/webhooks/top-gestor',$jsonHeaders+['X-Hub-Signature-256'=>$foreignCapture['signature']],$foreignCapture['body']);
ok($result['status']===403&&$api->calls===0,'captura rejeita cliente diferente sem REST');
ok(!array_key_exists('main_access_indicators',$logs[0]??[]),'cliente diferente nao gera indicadores REST');
ok(!array_key_exists('capture',$logs[0]??[]),'cliente diferente nao gera estrutura de captura');cleanup($dir);

$otherCapture=signed($secret,(int) TopGestorWebhookProbe::ALLOWED_CUSTOMER_ID,'test-delivery','webhook.test');
$dir=directory('capture-other');$logs=[];$api=new FakeProbeApi(fixture());$service=probe($api,$dir,$secret,$logs,$capture);
$result=$service->handle('POST','/webhooks/top-gestor',$jsonHeaders+['X-Hub-Signature-256'=>$otherCapture['signature']],$otherCapture['body']);
ok($result['status']===202&&($result['body']['code']??'')==='EVENT_IGNORED','webhook.test preserva HTTP 202');
ok($api->calls===0&&!array_key_exists('capture',$logs[0]??[]),'evento diferente nao captura nem consulta REST');cleanup($dir);

// REST failure remains safe and retryable.
$dir=directory('capture-rest-failure');$logs=[];$api=new FakeProbeApi(new RuntimeException('TOPGESTOR_API_TRANSPORT_FAILED'));$service=probe($api,$dir,$secret,$logs,$capture);
$result=$service->handle('POST','/webhooks/top-gestor',$captureHeaders,$captureBody);
ok($result['status']===502&&($result['body']['code']??'')==='RENEWAL_CAPTURE_REST_FAILED','falha REST retorna erro seguro');
ok($api->calls===1&&($result['body']['accepted']??true)===false,'falha REST nao aceita renovacao');
$failedLog=json_encode($logs);ok(is_string($failedLog)&&!str_contains($failedLog,$captureBody)&&!str_contains($failedLog,$captureSignature),'falha REST nao registra corpo ou assinatura');cleanup($dir);

// Valid event.
$dir = directory('valid'); $logs=[]; $api=new FakeProbeApi(fixture()); $service=probe($api,$dir,$secret,$logs);
$result=$service->handle('POST','/webhooks/top-gestor',$validHeaders,$event['body']);
ok($result['status']===200,'evento valido aceito');
ok($api->calls===1,'API consultada uma vez');
ok(($result['body']['code']??'')==='PROBE_CONFIRMED','GP principal confirmado');
ok(($result['body']['main_expiration']??'')==='2027-02-25','vencimento lido sem persistencia');
ok(($result['body']['database_accessed']??true)===false,'nenhum banco acessado');
$log=json_encode($logs);
ok(is_string($log)&&!str_contains($log,'PERSONAL_FIXTURE'),'nome pessoal ausente dos logs');
ok(is_string($log)&&!str_contains($log,'USER_FIXTURE'),'usuario ausente dos logs');
ok(is_string($log)&&!str_contains($log,'PASSWORD_FIXTURE'),'senha ausente dos logs');
cleanup($dir);

// Invalid signature.
$dir=directory('signature');$logs=[];$api=new FakeProbeApi(fixture());$service=probe($api,$dir,$secret,$logs);
$result=$service->handle('POST','/webhooks/top-gestor',$jsonHeaders+['X-Hub-Signature-256'=>'sha256='.str_repeat('0',64)],$event['body']);
ok($result['status']===401,'assinatura invalida rejeitada'); ok($api->calls===0,'assinatura invalida nao consulta API'); cleanup($dir);

// Duplicate.
$dir=directory('duplicate');$logs=[];$api=new FakeProbeApi(fixture());$service=probe($api,$dir,$secret,$logs);
$first=$service->handle('POST','/webhooks/top-gestor',$validHeaders,$event['body']);
$second=$service->handle('POST','/webhooks/top-gestor',$validHeaders,$event['body']);
ok($first['status']===200&&$second['status']===200,'duplicidade responde com sucesso seguro');
ok(($second['body']['code']??'')==='DUPLICATE_IGNORED','duplicidade identificada');
ok($api->calls===1,'duplicidade nao repete REST'); cleanup($dir);

// Foreign customer.
$dir=directory('foreign');$logs=[];$api=new FakeProbeApi(fixture());$service=probe($api,$dir,$secret,$logs);$foreign=signed($secret,999999,'foreign');
$result=$service->handle('POST','/webhooks/top-gestor',$jsonHeaders+['X-Hub-Signature-256'=>$foreign['signature']],$foreign['body']);
ok($result['status']===403,'cliente diferente rejeitado');ok($api->calls===0,'cliente diferente nao consulta API');cleanup($dir);

// Global reconciliation accepts a dynamic customer but remains opt-in.
$dir=directory('global');$logs=[];$api=new FakeProbeApi(fixture('9999','Sistema OUTRO',999999));$globalProcessor=new FakePilotSimulationProcessor();$service=probe($api,$dir,$secret,$logs,null,true,$globalProcessor,'simulate','TEST_ONLY_EVENT_HMAC_KEY_WITH_32_BYTES');$global=signed($secret,999999,'global');
$result=$service->handle('POST','/webhooks/top-gestor',$jsonHeaders+['X-Hub-Signature-256'=>$global['signature']],$global['body']);
ok($result['status']===200,'automacao global habilitada aceita cliente positivo autenticado');
ok($api->customerIds===['999999'],'automacao global reconcilia pela REST o cliente do evento');
ok($globalProcessor->calls===1&&($globalProcessor->contexts[0]['reconcile_current_rest']??false)===true&&is_callable($globalProcessor->contexts[0]['rest_confirmation']??null),'webhook global aciona processador com reconciliacao REST atual');
ok(($result['body']['code']??'')==='PROBE_CONFIRMED','automacao global nao restringe produto ou cliente piloto');cleanup($dir);

// Additional synchronization enqueue is independently opt-in and never gates the main write.
$dir=directory('additional-disabled');$logs=[];$api=new FakeProbeApi(fixture('4409','Sistema GP',999999));
$mainWrite=new FakeMainWriteProcessor();$disabledEnqueuer=new FakeAdditionalSyncEnqueuer();
$configuredDisabledEnqueuer=TopGestorAdditionalSyncFeature::isEnqueueEnabled(false)?$disabledEnqueuer:null;
$service=probe($api,$dir,$secret,$logs,null,true,$mainWrite,'write','TEST_ONLY_EVENT_HMAC_KEY_WITH_32_BYTES',$configuredDisabledEnqueuer);
$additionalDisabled=signed($secret,999999,'additional-disabled');
$result=$service->handle('POST','/webhooks/top-gestor',$jsonHeaders+['X-Hub-Signature-256'=>$additionalDisabled['signature']],$additionalDisabled['body']);
ok($result['status']===200&&$mainWrite->calls===1,'webhook principal funciona com fila adicional desligada');
ok($disabledEnqueuer->calls===0,'flag ausente nao enfileira trabalho adicional');cleanup($dir);

$dir=directory('additional-enabled');$logs=[];$api=new FakeProbeApi(fixture('4409','Sistema GP',999999));
$mainWrite=new FakeMainWriteProcessor();$enabledEnqueuer=new FakeAdditionalSyncEnqueuer();
$configuredEnabledEnqueuer=TopGestorAdditionalSyncFeature::isEnqueueEnabled('1')?$enabledEnqueuer:null;
$service=probe($api,$dir,$secret,$logs,null,true,$mainWrite,'write','TEST_ONLY_EVENT_HMAC_KEY_WITH_32_BYTES',$configuredEnabledEnqueuer);
$additionalEnabled=signed($secret,999999,'additional-enabled');
$headers=$jsonHeaders+['X-Hub-Signature-256'=>$additionalEnabled['signature']];
$first=$service->handle('POST','/webhooks/top-gestor',$headers,$additionalEnabled['body']);
$duplicate=$service->handle('POST','/webhooks/top-gestor',$headers,$additionalEnabled['body']);
ok($first['status']===200&&$enabledEnqueuer->calls===1,'flag igual a 1 permite enfileiramento adicional');
ok($duplicate['status']===200&&($duplicate['body']['code']??'')==='DUPLICATE_IGNORED'&&$enabledEnqueuer->calls===1,'flag adicional preserva idempotencia da entrega');cleanup($dir);

// Explicitly validated panel renewal event.
$dir=directory('panel-succeeded');$logs=[];$api=new FakeProbeApi(fixture());$service=probe($api,$dir,$secret,$logs);$panel=signed($secret,(int) TopGestorWebhookProbe::ALLOWED_CUSTOMER_ID,'panel-succeeded','renewal.panel_succeeded');
$result=$service->handle('POST','/webhooks/top-gestor',$jsonHeaders+['X-Hub-Signature-256'=>$panel['signature']],$panel['body']);
ok($result['status']===200&&($result['body']['code']??'')==='PROBE_CONFIRMED','renewal.panel_succeeded autenticado aciona reconciliacao REST');ok($api->calls===1,'renewal.panel_succeeded consulta REST uma vez');cleanup($dir);

$dir=directory('panel-without-customer');$logs=[];$api=new FakeProbeApi(fixture());$service=probe($api,$dir,$secret,$logs);
$panelWithoutCustomerBody=json_encode(['event'=>'renewal.panel_succeeded','delivery_id'=>'panel-without-customer'],JSON_UNESCAPED_SLASHES);
if(!is_string($panelWithoutCustomerBody))throw new RuntimeException('FIXTURE_INVALID');
$panelWithoutCustomerSignature='sha256='.hash_hmac('sha256',$panelWithoutCustomerBody,$secret);
$result=$service->handle('POST','/webhooks/top-gestor',$jsonHeaders+['X-Hub-Signature-256'=>$panelWithoutCustomerSignature],$panelWithoutCustomerBody);
ok($result['status']===403&&($result['body']['code']??'')==='CUSTOMER_REJECTED','renewal.panel_succeeded sem customer_id e rejeitado');ok($api->calls===0,'evento sem customer_id nao consulta REST');cleanup($dir);

// Unknown renewal event remains ignored; there is no wildcard renewal.* rule.
$dir=directory('event');$logs=[];$api=new FakeProbeApi(fixture());$service=probe($api,$dir,$secret,$logs);$other=signed($secret,(int) TopGestorWebhookProbe::ALLOWED_CUSTOMER_ID,'other','renewal.started');
$result=$service->handle('POST','/webhooks/top-gestor',$jsonHeaders+['X-Hub-Signature-256'=>$other['signature']],$other['body']);
ok($result['status']===202&&($result['body']['code']??'')==='EVENT_IGNORED','evento renewal desconhecido permanece ignorado');ok($api->calls===0,'evento desconhecido nao consulta API');cleanup($dir);

// Main product mismatch.
$dir=directory('product');$logs=[];$api=new FakeProbeApi(fixture('9999','Sistema OUTRO'));$service=probe($api,$dir,$secret,$logs);$product=signed($secret,(int) TopGestorWebhookProbe::ALLOWED_CUSTOMER_ID,'product');
$result=$service->handle('POST','/webhooks/top-gestor',$jsonHeaders+['X-Hub-Signature-256'=>$product['signature']],$product['body']);
ok($result['status']===502,'produto principal nao GP rejeitado');ok($api->calls===1,'produto validado pela REST');cleanup($dir);

final class FakeTopGestorExactSystemQuery implements TopGestorExactSystemQuery
{
    public int $calls = 0;
    /** @var list<array<string,mixed>> */
    public array $received = [];
    /** @param list<array<string,mixed>> $systems */
    public function __construct(private readonly array $systems) {}
    public function findByExactCredentials(string $usuario, string $senha): array
    {
        $this->calls++;
        $this->received[] = ['usuario'=>$usuario,'senha'=>$senha];
        return array_values(array_filter($this->systems, static fn (array $system): bool =>
            ($system['usuario'] ?? null) === $usuario && ($system['senha'] ?? null) === $senha
        ));
    }
}

final class FakeTopGestorRenewalEventControl implements TopGestorRenewalEventControl
{
    /** @var array<string,array<string,mixed>> */
    public array $plans = [];
    /** @var array<string,bool> */
    private array $reserved = [];
    public int $reserveCalls = 0;
    public int $recordCalls = 0;
    public function __construct(private readonly int $latestSequence = 0) {}
    public function reserveConfirmedEvent(array $event): array
    {
        $this->reserveCalls++;
        $key = (string)($event['event_key'] ?? '');
        if (isset($this->reserved[$key])) return ['state'=>'duplicate'];
        if ((int)($event['source_sequence'] ?? 0) <= $this->latestSequence) return ['state'=>'stale'];
        $this->reserved[$key] = true;
        return ['state'=>'reserved'];
    }
    public function recordSimulation(string $eventKey, array $plan): void
    {
        $this->recordCalls++;
        $this->plans[$eventKey] = $plan;
    }
    public function loadConfirmedPlan(string $eventKey): ?array
    {
        return $this->plans[$eventKey] ?? null;
    }
}

/** @return array<string,mixed> */
function processorMain(string $expiration = '2026-12-28'): array
{
    return ['usuario'=>'7753499','password'=>'PASSWORD_PROCESSOR_FIXTURE','data_de_vencimento'=>$expiration];
}

/** @return array<string,mixed> */
function processorContext(int $sequence = 10, string $suffix = '1'): array
{
    return ['event_key'=>hash('sha256','processor-event-'.$suffix),'source_sequence'=>$sequence,'occurred_at'=>'2026-11-28T12:00:00-03:00'];
}

/** @return array<string,mixed> */
function processorSystem(int $systemId, int $customerId, string $usuario = '7753499', string $senha = 'PASSWORD_PROCESSOR_FIXTURE', string $expiration = '2026-11-30'): array
{
    return ['sistema_id'=>$systemId,'cliente_id'=>$customerId,'usuario'=>$usuario,'senha'=>$senha,
        'vencimento'=>$expiration,'baseline_token'=>'baseline-'.$systemId,'change_source'=>'manual',
        'changed_at'=>'2026-11-27T12:00:00-03:00','last_topgestor_sequence'=>9];
}

// Processor simulation: exact credentials, global matches and no system writes.
$query=new FakeTopGestorExactSystemQuery([processorSystem(753,470)]);$events=new FakeTopGestorRenewalEventControl();
$processor=new TopGestorPostgresProcessor($query,$events);$context=processorContext(10,'single');
$simulation=$processor->process(processorMain(),$context);
ok(($simulation['status']??'')==='simulado'&&($simulation['matched_count']??0)===1,'processador simula correspondencia unica');
ok((($simulation['results'][0]??[])['sistema_id']??0)===753&&(($simulation['results'][0]??[])['status']??'')==='simulado','plano identifica somente sistema correspondente');
ok($query->received===[['usuario'=>'7753499','senha'=>'PASSWORD_PROCESSOR_FIXTURE']],'consulta recebe credenciais exatas sem normalizacao');
ok(($simulation['writes_executed']??-1)===0&&$events->recordCalls===1,'simulate nao executa gravacao de sistema');
$prepared=$processor->prepareControlledApplication((string)$context['event_key']);
ok(($prepared['ready_for_controlled_application']??false)===true&&($prepared['writes_executed']??-1)===0,'evento confirmado pode ser preparado futuramente sem nova renovacao');

$query=new FakeTopGestorExactSystemQuery([processorSystem(753,470),processorSystem(900,812),processorSystem(754,470,'7753499','OTHER_PASSWORD')]);
$events=new FakeTopGestorRenewalEventControl();$simulation=(new TopGestorPostgresProcessor($query,$events))->process(processorMain(),processorContext(11,'multiple'));
ok(($simulation['matched_count']??0)===2,'credenciais iguais localizam sistemas de clientes diferentes');
$matchedIds=array_column($simulation['results']??[],'sistema_id');sort($matchedIds);
ok($matchedIds===[753,900]&&!in_array(754,$matchedIds,true),'senha diferente e demais sistemas do mesmo cliente sao preservados');

$query=new FakeTopGestorExactSystemQuery([processorSystem(753,470,'7753499','OTHER_PASSWORD')]);$events=new FakeTopGestorRenewalEventControl();
$simulation=(new TopGestorPostgresProcessor($query,$events))->process(processorMain(),processorContext(12,'none'));
ok(($simulation['status']??'')==='sem_correspondencia'&&($simulation['matched_count']??-1)===0,'ausencia de correspondencia e sanitizada');

$query=new FakeTopGestorExactSystemQuery([processorSystem(753,470)]);$events=new FakeTopGestorRenewalEventControl();
$invalid=(new TopGestorPostgresProcessor($query,$events))->process(processorMain('2026-02-30'),processorContext(13,'invalid-date'));
ok(($invalid['status']??'')==='falha'&&($invalid['code']??'')==='MAIN_EXPIRATION_INVALID','data REST invalida e rejeitada');
ok($query->calls===0&&$events->reserveCalls===0,'entrada invalida nao consulta sistemas nem reserva evento');

$query=new FakeTopGestorExactSystemQuery([processorSystem(753,470)]);$events=new FakeTopGestorRenewalEventControl();$processor=new TopGestorPostgresProcessor($query,$events);
$duplicateContext=processorContext(14,'duplicate');$firstSimulation=$processor->process(processorMain(),$duplicateContext);$duplicate=$processor->process(processorMain(),$duplicateContext);
ok(($firstSimulation['status']??'')==='simulado'&&($duplicate['status']??'')==='conflito'&&($duplicate['code']??'')==='EVENT_DUPLICATE','evento duplicado e bloqueado persistentemente');
ok($query->calls===1,'evento duplicado nao repete consulta de sistemas');

$query=new FakeTopGestorExactSystemQuery([processorSystem(753,470)]);$events=new FakeTopGestorRenewalEventControl(20);
$stale=(new TopGestorPostgresProcessor($query,$events))->process(processorMain(),processorContext(19,'stale'));
ok(($stale['status']??'')==='conflito'&&($stale['code']??'')==='EVENT_STALE','evento atrasado perde precedencia');
ok($query->calls===0,'evento atrasado nao consulta sistemas');

$changed=processorSystem(753,470);$changed['changed_at']='2026-11-29T12:00:00-03:00';$changed['change_source']='automatic';
$query=new FakeTopGestorExactSystemQuery([$changed]);$events=new FakeTopGestorRenewalEventControl();
$simulation=(new TopGestorPostgresProcessor($query,$events))->process(processorMain(),processorContext(21,'later-change'));
$changedResult=$simulation['results'][0]??[];
ok(($changedResult['status']??'')==='conflito'&&($changedResult['code']??'')==='LATER_LOCAL_CHANGE_PRECEDES','alteracao posterior manual ou automatica prevalece pelo baseline');
ok(($simulation['writes_executed']??-1)===0,'conflito em simulate permanece sem gravacao');

$same=processorSystem(753,470,'7753499','PASSWORD_PROCESSOR_FIXTURE','2026-12-28');
$newer=processorSystem(900,812,'7753499','PASSWORD_PROCESSOR_FIXTURE','2027-01-15');
$query=new FakeTopGestorExactSystemQuery([$same,$newer]);$events=new FakeTopGestorRenewalEventControl();
$simulation=(new TopGestorPostgresProcessor($query,$events))->process(processorMain(),processorContext(22,'date-statuses'));
ok(($simulation['results'][0]['status']??'')==='sem_alteracao','vencimento identico e classificado sem alteracao');
ok(($simulation['results'][1]['status']??'')==='preservado_mais_recente','vencimento posterior conhecido e preservado apos verificacao de precedencia');
$serializedSimulation=json_encode([$simulation,$events->plans]);
foreach(['7753499','PASSWORD_PROCESSOR_FIXTURE'] as $privateValue) ok(is_string($serializedSimulation)&&!str_contains($serializedSimulation,$privateValue),'resultado do processador nao expoe credenciais');

fwrite(STDOUT,"TOP_GESTOR_WEBHOOK_PROBE_TEST_PASS\n");
