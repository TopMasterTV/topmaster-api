<?php

declare(strict_types=1);

/**
 * Internal-only CLI for controlled REST reconfirmation and recovery.
 * It is deliberately not referenced by public/index.php.
 */

require_once __DIR__ . '/TopGestorPostgresProcessor.php';
require_once __DIR__ . '/Probe.php';

function topGestorRecoveryOption(array $arguments, string $name): ?string
{
    $prefix = '--' . $name . '=';
    foreach ($arguments as $argument) {
        if (str_starts_with($argument, $prefix)) {
            return substr($argument, strlen($prefix));
        }
    }
    return null;
}

function topGestorRecoveryHasFlag(array $arguments, string $flag): bool
{
    return in_array('--' . $flag, $arguments, true);
}

function topGestorRecoveryMain(array $arguments): int
{
    try {
        $prepare = topGestorRecoveryHasFlag($arguments, 'prepare-rest-confirmation');
        $recover = topGestorRecoveryHasFlag($arguments, 'recover-confirmed');
        if ($prepare === $recover) throw new RuntimeException('ACTION_REQUIRED');

        $customerId = filter_var(topGestorRecoveryOption($arguments, 'customer'), FILTER_VALIDATE_INT);
        if ($customerId !== 143502) throw new RuntimeException('CUSTOMER_NOT_ALLOWED');

        $databaseUrl = getenv('TOPGESTOR_DATABASE_URL') ?: '';
        $apiToken = getenv('TOPGESTOR_API_TOKEN') ?: '';
        $credentialKey = getenv('TOPGESTOR_CREDENTIAL_HMAC_KEY') ?: '';
        $eventKeySecret = getenv('TOPGESTOR_EVENT_HMAC_KEY') ?: '';
        if ($databaseUrl === '' || $apiToken === '' || $credentialKey === '' || $eventKeySecret === '') {
            throw new RuntimeException('CONFIGURATION_INCOMPLETE');
        }

        $customerResponse = (new TopGestorProbeCurlApiClient($apiToken))->fetchCustomer((string)$customerId);
        $customer = isset($customerResponse['data']) && is_array($customerResponse['data'])
            ? $customerResponse['data']
            : $customerResponse;
        $restId = filter_var($customer['id'] ?? $customer['customer_id'] ?? null, FILTER_VALIDATE_INT);
        if ($restId !== $customerId) throw new RuntimeException('REST_CUSTOMER_MISMATCH');

        $pilot = [
            'sistema_id' => filter_var(getenv('TOPGESTOR_PILOT_SYSTEM_ID') ?: null, FILTER_VALIDATE_INT),
            'cliente_id' => filter_var(getenv('TOPGESTOR_PILOT_CLIENT_ID') ?: null, FILTER_VALIDATE_INT),
            'observed_expiration' => getenv('TOPGESTOR_PILOT_OBSERVED_EXPIRATION') ?: null,
            'confirmed_expiration' => getenv('TOPGESTOR_PILOT_CONFIRMED_EXPIRATION') ?: null,
        ];
        $processor = new TopGestorPdoWebhookProcessor(
            TopGestorRestrictedPdoFactory::connect($databaseUrl),
            $credentialKey,
            $pilot
        );

        if ($prepare) {
            $expiration = $customer['data_de_vencimento'] ?? null;
            if (!is_string($expiration) || $expiration === '') throw new RuntimeException('REST_EXPIRATION_MISSING');
            $eventKey = hash_hmac(
                'sha256',
                'rest-reconfirmation' . chr(0) . $customerId . chr(0) . $expiration,
                $eventKeySecret
            );
            $result = $processor->process($customer, [
                'event_key' => $eventKey,
                'customer_id' => $customerId,
                'ordering_trusted' => false,
                'source' => 'controlled_rest_reconfirmation',
            ], 'simulate');
        } else {
            if (!topGestorRecoveryHasFlag($arguments, 'apply-pilot')) {
                throw new RuntimeException('APPLY_PILOT_FLAG_REQUIRED');
            }
            if ((getenv('TOPGESTOR_PERSISTENCE_MODE') ?: 'simulate') !== 'write') {
                throw new RuntimeException('WRITE_MODE_REQUIRED');
            }
            if ($pilot['sistema_id'] !== 753 || $pilot['cliente_id'] !== 470
                || $pilot['observed_expiration'] !== '2026-11-30'
                || $pilot['confirmed_expiration'] !== '2026-12-28') {
                throw new RuntimeException('PILOT_SCOPE_REQUIRED');
            }
            $eventKey = topGestorRecoveryOption($arguments, 'event-key');
            if (!is_string($eventKey) || preg_match('/\A[a-f0-9]{64}\z/', $eventKey) !== 1) {
                throw new RuntimeException('EVENT_KEY_INVALID');
            }
            $result = $processor->recoverConfirmedSimulation($eventKey, $customer);
        }

        fwrite(STDOUT, json_encode([
            'ok' => true,
            'action' => $prepare ? 'prepared' : 'recovered',
            'event_key' => $eventKey,
            'result' => $result,
        ], JSON_UNESCAPED_SLASHES) . PHP_EOL);
        return 0;
    } catch (Throwable) {
        fwrite(STDERR, json_encode(['ok' => false, 'error' => 'CONTROLLED_RECOVERY_FAILED']) . PHP_EOL);
        return 1;
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(topGestorRecoveryMain(array_slice($argv, 1)));
}
