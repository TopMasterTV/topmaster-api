<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/TopGestorPostgresProcessor.php';
require_once dirname(__DIR__) . '/src/TopGestorAdditionalSyncScope.php';
require_once dirname(__DIR__) . '/src/TopGestorAdditionalSyncQueue.php';
require_once dirname(__DIR__) . '/src/TopGestorAdditionalAccessDiagnostic.php';
require_once dirname(__DIR__) . '/src/TopGestorConnectionDiagnostic.php';
require_once dirname(__DIR__) . '/src/Probe.php';
require_once dirname(__DIR__) . '/src/TopGestorPilotSimulation.php';
require_once dirname(__DIR__) . '/src/TopGestorPilotApplication.php';

/**
 * @param callable(): mixed $bodyReader
 * @param callable(string): mixed $endpointFactory
 * @return array{endpoint:mixed,body:string}
 */
function topGestorPilotApplicationBootstrap(
    mixed $enabled,
    mixed $secret,
    callable $bodyReader,
    callable $endpointFactory,
): array {
    if ($enabled !== '1') {
        throw new RuntimeException('PILOT_APPLICATION_DISABLED');
    }
    if (!is_string($secret)) {
        throw new RuntimeException('PILOT_APPLICATION_SECRET_MISSING');
    }
    if (strlen($secret) < 32) {
        throw new RuntimeException('PILOT_APPLICATION_SECRET_TOO_SHORT');
    }
    if (preg_match('/\s/', $secret) !== 0) {
        throw new RuntimeException('PILOT_APPLICATION_SECRET_INVALID_FORMAT');
    }

    $rawBody = $bodyReader();
    if (!is_string($rawBody)) {
        throw new RuntimeException('PILOT_APPLICATION_BODY_UNAVAILABLE');
    }

    try {
        $endpoint = $endpointFactory($secret);
    } catch (Throwable) {
        throw new RuntimeException('PILOT_APPLICATION_ENDPOINT_INIT_FAILED');
    }

    return ['endpoint'=>$endpoint, 'body'=>$rawBody];
}

function topGestorPilotApplicationDiagnosticCode(Throwable $exception): string
{
    $allowed = [
        'PILOT_APPLICATION_DISABLED',
        'PILOT_APPLICATION_SECRET_MISSING',
        'PILOT_APPLICATION_SECRET_TOO_SHORT',
        'PILOT_APPLICATION_SECRET_INVALID_FORMAT',
        'PILOT_APPLICATION_BODY_UNAVAILABLE',
        'PILOT_APPLICATION_ENDPOINT_INIT_FAILED',
    ];
    $message = $exception->getMessage();
    return in_array($message, $allowed, true) ? $message : 'PILOT_APPLICATION_ENDPOINT_INIT_FAILED';
}

/** @return array{enabled_received:bool,enabled_recognized:bool} */
function topGestorPilotApplicationEnabledDiagnostic(mixed $enabled): array
{
    $received = is_string($enabled);
    return [
        'enabled_received'=>$received,
        'enabled_recognized'=>$received && hash_equals('1', $enabled),
    ];
}

if (defined('TOPGESTOR_INDEX_BOOTSTRAP_TEST_ONLY') && TOPGESTOR_INDEX_BOOTSTRAP_TEST_ONLY === true) {
    return;
}

header('Content-Type: application/json; charset=utf-8');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

if ($method === 'GET' && $path === '/health') {
    http_response_code(200);
    echo json_encode(['ok'=>true,'service'=>'top-gestor-webhook-probe','database_accessed'=>false], JSON_UNESCAPED_SLASHES);
    exit;
}

$headers = function_exists('getallheaders') ? getallheaders() : [];
if (!is_array($headers)) $headers = [];
foreach ($_SERVER as $name => $value) {
    if (str_starts_with($name, 'HTTP_') && is_string($value)) {
        $headerName = str_replace('_', '-', substr($name, 5));
        $headers[$headerName] = $value;
    }
}
$safeHeaders = [];
foreach ($headers as $name=>$value) {
    if (is_string($name) && is_string($value)) $safeHeaders[$name] = $value;
}

if ($method === 'GET' && $path === TopGestorConnectionDiagnostic::PATH) {
    try {
        if (getenv('TOPGESTOR_CONNECTION_DIAGNOSTIC_ENABLED') !== '1') {
            throw new RuntimeException('DIAGNOSTIC_DISABLED');
        }
        $diagnosticSecret = getenv('TOPGESTOR_CONNECTION_DIAGNOSTIC_SECRET');
        $databaseUrl = getenv('TOPGESTOR_DATABASE_URL');
        if (!is_string($diagnosticSecret) || !is_string($databaseUrl) || trim($databaseUrl) === '') {
            throw new RuntimeException('DIAGNOSTIC_CONFIGURATION_INVALID');
        }
        $diagnostic = new TopGestorConnectionDiagnostic(
            $diagnosticSecret,
            static fn (): bool => TopGestorPostgresConnectionCheck::run(trim($databaseUrl)),
        );
        $diagnosticResult = $diagnostic->handle($method, $path, $safeHeaders);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        http_response_code($diagnosticResult['status']);
        echo $diagnosticResult['code'];
    } catch (Throwable) {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        http_response_code(503);
        echo 'DIAGNOSTIC_UNAVAILABLE';
    }
    exit;
}
if ($method === 'POST' && $path === TopGestorAdditionalAccessDiagnostic::PATH) {
    header('Cache-Control: no-store');
    try {
        if (getenv('TOPGESTOR_ADDITIONAL_ACCESS_DIAGNOSTIC_ENABLED') !== '1') {
            throw new RuntimeException('DIAGNOSTIC_DISABLED');
        }
        $secret = getenv('TOPGESTOR_ADDITIONAL_ACCESS_DIAGNOSTIC_SECRET');
        $databaseUrl = getenv('TOPGESTOR_DATABASE_URL');
        $apiToken = getenv('TOPGESTOR_API_TOKEN');
        if (!is_string($secret) || !is_string($databaseUrl) || trim($databaseUrl) === ''
            || !is_string($apiToken) || trim($apiToken) === '') {
            throw new RuntimeException('DIAGNOSTIC_CONFIGURATION_INVALID');
        }
        $claimDirectory = getenv('TOPGESTOR_DELIVERY_DIR') ?: sys_get_temp_dir().'/topgestor-webhook-probe-deliveries';
        $diagnostic = new TopGestorAdditionalAccessDiagnostic(
            $secret,
            new TopGestorProbeCurlApiClient(trim($apiToken)),
            new TopGestorPdoAdditionalAccessSystemReader(
                TopGestorRestrictedPdoFactory::connect(trim($databaseUrl)),
            ),
            new TopGestorFileAdditionalAccessDiagnosticLimiter(
                rtrim($claimDirectory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'mateus-additional-access-diagnostic.claim',
            ),
        );
        $diagnosticResult = $diagnostic->handle($method, $path, $safeHeaders);
        http_response_code($diagnosticResult['status']);
        echo json_encode($diagnosticResult['body'], JSON_UNESCAPED_SLASHES);
    } catch (Throwable) {
        http_response_code(503);
        echo json_encode(['error'=>'DIAGNOSTIC_UNAVAILABLE'], JSON_UNESCAPED_SLASHES);
    }
    exit;
}
if ($method === 'POST' && $path === TopGestorPilotSimulationEndpoint::PATH) {
    try {
        if (getenv('TOPGESTOR_PILOT_SIMULATION_ENABLED') !== '1') {
            throw new RuntimeException('PILOT_SIMULATION_DISABLED');
        }
        $simulationSecret = getenv('TOPGESTOR_PILOT_SIMULATION_SECRET');
        $persistenceMode = getenv('TOPGESTOR_PERSISTENCE_MODE') ?: TopGestorPostgresProcessor::MODE_SIMULATE;
        if (!is_string($simulationSecret)) throw new RuntimeException('PILOT_SIMULATION_CONFIGURATION_INVALID');
        $rawSimulationBody = file_get_contents('php://input');
        if (!is_string($rawSimulationBody)) throw new RuntimeException('REQUEST_BODY_UNAVAILABLE');
        $simulationEndpoint = new TopGestorPilotSimulationEndpoint(
            $simulationSecret,
            static function (int $customerId): array {
                $databaseUrl = getenv('TOPGESTOR_DATABASE_URL');
                $apiToken = getenv('TOPGESTOR_API_TOKEN');
                $credentialKey = getenv('TOPGESTOR_CREDENTIAL_HMAC_KEY');
                $eventKey = getenv('TOPGESTOR_EVENT_HMAC_KEY');
                if (!is_string($databaseUrl) || trim($databaseUrl) === ''
                    || !is_string($apiToken) || trim($apiToken) === ''
                    || !is_string($credentialKey) || !is_string($eventKey)) {
                    throw new RuntimeException('PILOT_SIMULATION_CONFIGURATION_INVALID');
                }
                $processor = new TopGestorPdoWebhookProcessor(
                    TopGestorRestrictedPdoFactory::connect(trim($databaseUrl)),
                    $credentialKey,
                );
                return (new TopGestorControlledSimulationService(
                    new TopGestorProbeCurlApiClient(trim($apiToken)),
                    $processor,
                    $eventKey,
                ))->simulate($customerId);
            },
        );
        $simulationResponse = $simulationEndpoint->handle(
            $method, $path, $safeHeaders, $rawSimulationBody, $persistenceMode,
        );
        header('Cache-Control: no-store');
        http_response_code($simulationResponse['status']);
        echo json_encode($simulationResponse['body'], JSON_UNESCAPED_SLASHES);
    } catch (Throwable) {
        header('Cache-Control: no-store');
        http_response_code(503);
        echo json_encode(['status'=>'falha','code'=>'PILOT_SIMULATION_UNAVAILABLE',
            'matched_count'=>0,'conflicts'=>0,'writes_executed'=>0], JSON_UNESCAPED_SLASHES);
    }
    exit;
}
if ($method === 'POST' && $path === TopGestorPilotApplicationEndpoint::PATH) {
    $applicationEnabled = getenv('TOPGESTOR_PILOT_APPLICATION_ENABLED');
    $applicationEnabledDiagnostic = topGestorPilotApplicationEnabledDiagnostic($applicationEnabled);
    try {
        $applicationMode = getenv('TOPGESTOR_PILOT_APPLICATION_MODE') ?: 'disabled';
        $persistenceMode = getenv('TOPGESTOR_PERSISTENCE_MODE') ?: TopGestorPostgresProcessor::MODE_SIMULATE;
        $bootstrap = topGestorPilotApplicationBootstrap(
            $applicationEnabled,
            getenv('TOPGESTOR_PILOT_APPLICATION_SECRET'),
            static fn (): string|false => file_get_contents('php://input'),
            static fn (string $secret): TopGestorPilotApplicationEndpoint => new TopGestorPilotApplicationEndpoint(
                $secret,
                static function (): array {
                    $databaseUrl = getenv('TOPGESTOR_DATABASE_URL');
                    $apiToken = getenv('TOPGESTOR_API_TOKEN');
                    $credentialKey = getenv('TOPGESTOR_CREDENTIAL_HMAC_KEY');
                    $eventKey = getenv('TOPGESTOR_EVENT_HMAC_KEY');
                    if (!is_string($databaseUrl) || trim($databaseUrl) === ''
                        || !is_string($apiToken) || trim($apiToken) === ''
                        || !is_string($credentialKey) || !is_string($eventKey)) {
                        throw new RuntimeException('PILOT_APPLICATION_CONFIGURATION_INVALID');
                    }
                    $processor = new TopGestorPdoWebhookProcessor(
                        TopGestorRestrictedPdoFactory::connect(trim($databaseUrl)),
                        $credentialKey,
                        [
                            'sistema_id'=>TopGestorControlledPilotApplicationService::SYSTEM_ID,
                            'cliente_id'=>TopGestorControlledPilotApplicationService::CLIENT_ID,
                            'observed_expiration'=>TopGestorControlledPilotApplicationService::OBSERVED_EXPIRATION,
                            'confirmed_expiration'=>TopGestorControlledPilotApplicationService::CONFIRMED_EXPIRATION,
                        ],
                    );
                    return (new TopGestorControlledPilotApplicationService(
                        new TopGestorProbeCurlApiClient(trim($apiToken)),
                        static fn (string $deliveryHmac, array $customer): array =>
                            $processor->recoverConfirmedSimulation($deliveryHmac, $customer),
                        $eventKey,
                    ))->apply();
                },
            ),
        );
        $applicationEndpoint = $bootstrap['endpoint'];
        $rawApplicationBody = $bootstrap['body'];
        $applicationResponse = $applicationEndpoint->handle(
            $method, $path, $safeHeaders, $rawApplicationBody, $applicationMode, $persistenceMode,
        );
        header('Cache-Control: no-store');
        http_response_code($applicationResponse['status']);
        echo json_encode($applicationResponse['body'], JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        header('Cache-Control: no-store');
        http_response_code(503);
        echo json_encode(['status'=>'falha','code'=>topGestorPilotApplicationDiagnosticCode($exception),
            'customer_id'=>143502,'client_id'=>470,'system_id'=>753,'writes_executed'=>0,
            'enabled_received'=>$applicationEnabledDiagnostic['enabled_received'],
            'enabled_recognized'=>$applicationEnabledDiagnostic['enabled_recognized']], JSON_UNESCAPED_SLASHES);
    }
    exit;
}
if ($method !== 'POST' || $path !== '/webhooks/top-gestor') {
    http_response_code(404); echo json_encode(['accepted'=>false,'code'=>'NOT_FOUND']); exit;
}

function requiredProbeEnvironment(string $name): string
{
    $value = getenv($name);
    if (!is_string($value) || trim($value) === '') throw new RuntimeException('PROBE_CONFIGURATION_INVALID');
    return trim($value);
}

try {
    $rawBody = file_get_contents('php://input');
    if (!is_string($rawBody)) throw new RuntimeException('REQUEST_BODY_UNAVAILABLE');

    if (TopGestorWebhookDiagnostic::isEnabled(getenv('TOPGESTOR_DIAGNOSTIC_MODE'))) {
        $result = (new TopGestorWebhookDiagnostic())->observe($method, $path, $safeHeaders, $rawBody);
        http_response_code($result['status']);
        echo json_encode($result['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    $globalAutomationEnabled = getenv('TOPGESTOR_GLOBAL_AUTOMATION_ENABLED') === '1';
    $additionalSyncEnqueueEnabled = TopGestorAdditionalSyncFeature::isEnqueueEnabled(
        getenv('TOPGESTOR_ADDITIONAL_SYNC_ENQUEUE_ENABLED'),
    );
    if (!$globalAutomationEnabled) {
        $allowedCustomer = requiredProbeEnvironment('TOPGESTOR_ALLOWED_CUSTOMER_ID');
        if (!hash_equals(TopGestorWebhookProbe::ALLOWED_CUSTOMER_ID, $allowedCustomer)) throw new RuntimeException('PROBE_CONFIGURATION_INVALID');
    }
    $secret = requiredProbeEnvironment('TOPGESTOR_WEBHOOK_SECRET');
    $apiClient = new TopGestorProbeCurlApiClient(requiredProbeEnvironment('TOPGESTOR_API_TOKEN'));
    $guard = new TopGestorProbeDeliveryGuard(
        getenv('TOPGESTOR_DELIVERY_DIR') ?: sys_get_temp_dir() . '/topgestor-webhook-probe-deliveries', $secret
    );
    $baseline = getenv('TOPGESTOR_BASELINE_EXPIRATION');
    $captureMode = TopGestorRenewalCapture::isEnabled(getenv('TOPGESTOR_RENEWAL_CAPTURE_MODE'));
    $renewalCapture = $captureMode
        ? new TopGestorRenewalCapture(requiredProbeEnvironment('TOPGESTOR_CAPTURE_CORRELATION_KEY'))
        : null;
    $persistenceProcessor = null;
    $additionalSyncEnqueuer = null;
    $persistenceEventKey = null;
    $persistenceMode = getenv('TOPGESTOR_PERSISTENCE_MODE') ?: 'simulate';
    $persistenceUrl = getenv('TOPGESTOR_DATABASE_URL');
    if ($globalAutomationEnabled && (!is_string($persistenceUrl) || trim($persistenceUrl) === '')) {
        throw new RuntimeException('PROBE_CONFIGURATION_INVALID');
    }
    if (is_string($persistenceUrl) && trim($persistenceUrl) !== '') {
        $persistenceEventKey = requiredProbeEnvironment('TOPGESTOR_EVENT_HMAC_KEY');
        $persistencePdo = TopGestorRestrictedPdoFactory::connect(trim($persistenceUrl));
        $credentialHmacKey = requiredProbeEnvironment('TOPGESTOR_CREDENTIAL_HMAC_KEY');
        $pilot = [
            'sistema_id'=>getenv('TOPGESTOR_PILOT_SYSTEM_ID') ?: null,
            'cliente_id'=>getenv('TOPGESTOR_PILOT_CLIENT_ID') ?: null,
            'observed_expiration'=>getenv('TOPGESTOR_PILOT_OBSERVED_EXPIRATION') ?: null,
            'confirmed_expiration'=>getenv('TOPGESTOR_PILOT_CONFIRMED_EXPIRATION') ?: null,
        ];
        $persistenceProcessor = new TopGestorPdoWebhookProcessor(
            $persistencePdo,
            $credentialHmacKey,
            $pilot,
            $globalAutomationEnabled,
        );
        if ($globalAutomationEnabled && $additionalSyncEnqueueEnabled) {
            $additionalSyncScope = requiredProbeEnvironment('TOPGESTOR_ADDITIONAL_SYNC_SCOPE');
            $additionalSyncEnqueuer = new TopGestorPdoAdditionalSyncEnqueuer(
                $persistencePdo,
                $credentialHmacKey,
                new TopGestorAdditionalSyncScope($additionalSyncScope),
            );
        }
    }
    $probe = new TopGestorWebhookProbe(
        $apiClient, $guard, $secret, requiredProbeEnvironment('TOPGESTOR_EXPECTED_GP_PRODUCT_ID'),
        getenv('TOPGESTOR_EXPECTED_GP_PRODUCT_NAME') ?: 'Sistema GP',
        is_string($baseline) && trim($baseline) !== '' ? trim($baseline) : null,
        null,
        $renewalCapture,
        $persistenceProcessor,
        $persistenceMode,
        $persistenceEventKey,
        $globalAutomationEnabled,
        $additionalSyncEnqueuer,
    );
    $result = $probe->handle($method, $path, $safeHeaders, $rawBody);
    http_response_code($result['status']);
    echo json_encode($result['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable) {
    error_log(json_encode(['component'=>'top_gestor_webhook_probe','result'=>'safe_bootstrap_failure','database_accessed'=>false]));
    http_response_code(503);
    echo json_encode(['accepted'=>false,'code'=>'PROBE_UNAVAILABLE','database_accessed'=>false]);
}
