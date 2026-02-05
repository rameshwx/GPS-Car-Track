<?php
declare(strict_types=1);

require_once __DIR__ . '/../../src/bootstrap.php';

use App\OsrmMatcher;
use App\TrackProcessor;
use App\ValidationException;
use App\XlsxParser;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    json_response([
        'ok' => false,
        'error' => [
            'code' => 'method_not_allowed',
            'message' => 'Use POST with multipart/form-data and a file field named "file".',
        ],
    ], 405);
}

if (!isset($_FILES['file'])) {
    json_response([
        'ok' => false,
        'error' => [
            'code' => 'missing_file',
            'message' => 'Please upload an .xlsx file using the "file" field.',
        ],
    ], 400);
}

$file = $_FILES['file'];
if (!is_array($file)) {
    json_response([
        'ok' => false,
        'error' => [
            'code' => 'invalid_upload',
            'message' => 'Upload payload is invalid.',
        ],
    ], 400);
}

switch ($file['error']) {
    case UPLOAD_ERR_OK:
        break;
    case UPLOAD_ERR_INI_SIZE:
    case UPLOAD_ERR_FORM_SIZE:
        json_response([
            'ok' => false,
            'error' => [
                'code' => 'file_too_large',
                'message' => 'Uploaded file exceeds size limits.',
            ],
        ], 413);
    case UPLOAD_ERR_NO_FILE:
        json_response([
            'ok' => false,
            'error' => [
                'code' => 'missing_file',
                'message' => 'No file was uploaded.',
            ],
        ], 400);
    default:
        json_response([
            'ok' => false,
            'error' => [
                'code' => 'upload_failed',
                'message' => 'File upload failed with code ' . $file['error'] . '.',
            ],
        ], 400);
}

$maxBytes = ((int) $appConfig['UPLOAD_MAX_MB']) * 1024 * 1024;
$fileSize = isset($file['size']) ? (int) $file['size'] : 0;
if ($fileSize <= 0 || $fileSize > $maxBytes) {
    json_response([
        'ok' => false,
        'error' => [
            'code' => 'file_too_large',
            'message' => sprintf(
                'File must be a non-empty .xlsx and less than %d MB.',
                (int) $appConfig['UPLOAD_MAX_MB']
            ),
        ],
    ], 413);
}

$originalName = is_string($file['name'] ?? null) ? $file['name'] : 'upload.xlsx';
$extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
if ($extension !== 'xlsx') {
    json_response([
        'ok' => false,
        'error' => [
            'code' => 'invalid_file_type',
            'message' => 'Only .xlsx files are supported.',
        ],
    ], 422);
}

$tmpPath = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
    json_response([
        'ok' => false,
        'error' => [
            'code' => 'invalid_upload',
            'message' => 'Uploaded file could not be validated.',
        ],
    ], 400);
}

try {
    $xlsxParser = new XlsxParser();
    $parsed = $xlsxParser->parse($tmpPath);
    ensure_required_headers($parsed['headers']);

    $matcher = new OsrmMatcher($appConfig);
    $processor = new TrackProcessor($appConfig, $matcher);
    $processed = $processor->processRows($parsed['rows']);

    json_response([
        'ok' => true,
        'tracks' => $processed['tracks'],
        'warnings' => $processed['warnings'],
    ]);
} catch (ValidationException $exception) {
    json_response([
        'ok' => false,
        'error' => [
            'code' => 'validation_error',
            'message' => $exception->getMessage(),
        ],
    ], 422);
} catch (Throwable $exception) {
    json_response([
        'ok' => false,
        'error' => [
            'code' => 'server_error',
            'message' => 'Unexpected server error while processing the file.',
        ],
    ], 500);
}
