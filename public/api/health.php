<?php
declare(strict_types=1);

require_once __DIR__ . '/../../src/bootstrap.php';

$osrmBaseUrl = rtrim((string) ($appConfig['OSRM_BASE_URL'] ?? ''), '/');
$osrmHealth = [
    'ok' => false,
    'base_url' => $osrmBaseUrl,
    'message' => 'OSRM check not run.',
];

if ($osrmBaseUrl !== '') {
    $healthUrl = $osrmBaseUrl . '/nearest/v1/driving/79.8612,6.9271';
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => (int) ($appConfig['OSRM_REQUEST_TIMEOUT_S'] ?? 5),
            'ignore_errors' => true,
            'header' => "Accept: application/json\r\n",
        ],
    ]);

    $responseBody = @file_get_contents($healthUrl, false, $context);

    if ($responseBody === false) {
        $osrmHealth['message'] = 'Could not connect to OSRM endpoint.';
    } else {
        $decoded = json_decode($responseBody, true);
        if (is_array($decoded) && ($decoded['code'] ?? null) === 'Ok') {
            $osrmHealth['ok'] = true;
            $osrmHealth['message'] = 'OSRM is reachable.';
        } else {
            $message = is_array($decoded) && is_string($decoded['message'] ?? null)
                ? $decoded['message']
                : 'Unexpected response from OSRM.';
            $osrmHealth['message'] = $message;
        }
    }
} else {
    $osrmHealth['message'] = 'OSRM base URL is missing.';
}

$payload = [
    'ok' => $osrmHealth['ok'],
    'app' => [
        'ok' => true,
        'timezone' => $appConfig['APP_TIMEZONE'] ?? null,
    ],
    'osrm' => $osrmHealth,
    'generated_at' => (new DateTimeImmutable('now'))->format(DATE_ATOM),
];

json_response($payload, $osrmHealth['ok'] ? 200 : 503);
