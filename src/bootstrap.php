<?php
declare(strict_types=1);

use App\Geo;
use App\MatcherInterface;
use App\OsrmMatcher;
use App\TrackProcessor;
use App\ValidationException;
use App\XlsxParser;

require_once __DIR__ . '/ValidationException.php';
require_once __DIR__ . '/Geo.php';
require_once __DIR__ . '/MatcherInterface.php';
require_once __DIR__ . '/OsrmMatcher.php';
require_once __DIR__ . '/TrackProcessor.php';
require_once __DIR__ . '/XlsxParser.php';

/** @var array<string, mixed> $appConfig */
$appConfig = require __DIR__ . '/../config/config.php';

if (isset($appConfig['APP_TIMEZONE']) && is_string($appConfig['APP_TIMEZONE'])) {
    date_default_timezone_set($appConfig['APP_TIMEZONE']);
}

ini_set('display_errors', '0');

/**
 * @param array<string, mixed> $payload
 */
function json_response(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * @param list<string> $headers
 */
function ensure_required_headers(array $headers): void
{
    $required = [
        'UserID',
        'Longitude',
        'Latitude',
        'UpdatedOn',
    ];

    $normalized = array_fill_keys(array_map('strtolower', $headers), true);

    foreach ($required as $requiredHeader) {
        if (!isset($normalized[strtolower($requiredHeader)])) {
            throw new ValidationException('Missing required column: ' . $requiredHeader);
        }
    }
}
