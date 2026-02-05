<?php
declare(strict_types=1);

$envString = static function (string $key, string $default): string {
    $value = getenv($key);
    if ($value === false || $value === '') {
        return $default;
    }

    return $value;
};

$envInt = static function (string $key, int $default): int {
    $value = getenv($key);
    if ($value === false || $value === '') {
        return $default;
    }

    if (!is_numeric($value)) {
        return $default;
    }

    return (int) $value;
};

$envFloat = static function (string $key, float $default): float {
    $value = getenv($key);
    if ($value === false || $value === '') {
        return $default;
    }

    if (!is_numeric($value)) {
        return $default;
    }

    return (float) $value;
};

return [
    'APP_TIMEZONE' => $envString('APP_TIMEZONE', 'Asia/Colombo'),
    'OSRM_BASE_URL' => rtrim($envString('OSRM_BASE_URL', 'http://osrm:5000'), '/'),
    'OSRM_MATCH_CHUNK_SIZE' => max(2, $envInt('OSRM_MATCH_CHUNK_SIZE', 90)),
    'OSRM_MATCH_OVERLAP' => max(0, $envInt('OSRM_MATCH_OVERLAP', 10)),
    'OSRM_MATCH_RADIUS_M' => max(5.0, $envFloat('OSRM_MATCH_RADIUS_M', 80.0)),
    'CHUNK_OVERLAP_JOIN_TOLERANCE_M' => max(1.0, $envFloat('CHUNK_OVERLAP_JOIN_TOLERANCE_M', 40.0)),
    'ROAD_BRIDGE_GAP_MIN_M' => max(10.0, $envFloat('ROAD_BRIDGE_GAP_MIN_M', 120.0)),
    'STOP_RADIUS_M' => max(1.0, $envFloat('STOP_RADIUS_M', 100.0)),
    'STOP_MIN_DURATION_S' => max(1, $envInt('STOP_MIN_DURATION_S', 300)),
    'PINGPONG_RETURN_RADIUS_M' => max(1.0, $envFloat('PINGPONG_RETURN_RADIUS_M', 35.0)),
    'PINGPONG_JUMP_MIN_M' => max(1.0, $envFloat('PINGPONG_JUMP_MIN_M', 80.0)),
    'PINGPONG_CYCLE_MAX_S' => max(1, $envInt('PINGPONG_CYCLE_MAX_S', 180)),
    'MAX_CAR_SPEED_KMH' => max(1.0, $envFloat('MAX_CAR_SPEED_KMH', 150.0)),
    'MERGE_DEDUP_TOLERANCE_M' => max(0.1, $envFloat('MERGE_DEDUP_TOLERANCE_M', 5.0)),
    'UPLOAD_MAX_MB' => max(1, $envInt('UPLOAD_MAX_MB', 20)),
    'OSRM_REQUEST_TIMEOUT_S' => max(1, $envInt('OSRM_REQUEST_TIMEOUT_S', 15)),
];
