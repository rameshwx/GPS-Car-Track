<?php
declare(strict_types=1);

namespace App;

final class OsrmMatcher implements MatcherInterface
{
    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config)
    {
        $this->config = $config;
    }

    /**
     * @param list<array{lat: float, lon: float, time: \DateTimeImmutable}> $points
     * @return array{
     *   coords: list<array{0: float, 1: float}>,
     *   matched_points: int,
     *   warnings: list<string>
     * }
     */
    public function match(array $points): array
    {
        $rawCoords = $this->pointsToCoords($points);

        if (count($points) < 2) {
            return [
                'coords' => $rawCoords,
                'matched_points' => 0,
                'warnings' => [],
            ];
        }

        $baseUrl = (string) ($this->config['OSRM_BASE_URL'] ?? '');
        if ($baseUrl === '') {
            return [
                'coords' => $rawCoords,
                'matched_points' => 0,
                'warnings' => ['OSRM base URL is not configured. Falling back to raw filtered coordinates.'],
            ];
        }

        $chunkSize = (int) ($this->config['OSRM_MATCH_CHUNK_SIZE'] ?? 90);
        $overlap = (int) ($this->config['OSRM_MATCH_OVERLAP'] ?? 10);
        $chunkSize = max(2, $chunkSize);
        $overlap = max(0, min($chunkSize - 1, $overlap));

        $chunks = $this->chunkPoints($points, $chunkSize, $overlap);
        $warnings = [];
        $mergedCoords = [];
        $matchedIndexes = [];

        foreach ($chunks as $chunkIndex => $chunkMeta) {
            $chunkPoints = $chunkMeta['points'];
            $chunkStart = $chunkMeta['start'];
            $chunkResult = $this->matchChunk($baseUrl, $chunkPoints, $chunkIndex);

            if ($chunkResult['ok']) {
                foreach ($chunkResult['matched_local_indexes'] as $localIndex) {
                    $matchedIndexes[$chunkStart + $localIndex] = true;
                }
            } else {
                $warnings[] = $chunkResult['warning'];
            }

            $mergedCoords = $this->mergeWithOverlapAndRoadBridge(
                $baseUrl,
                $mergedCoords,
                $chunkResult['coords'],
                $chunkIndex,
                $warnings
            );
        }

        if (count($warnings) > 10) {
            $extraCount = count($warnings) - 10;
            $warnings = array_slice($warnings, 0, 10);
            $warnings[] = sprintf('%d additional OSRM chunk warnings were omitted.', $extraCount);
        }

        $matchedCount = count($matchedIndexes);
        if ($matchedCount === 0) {
            $routeFallbackCoords = $this->routeFallback($baseUrl, $points);
            if ($routeFallbackCoords !== null && count($routeFallbackCoords) >= 2) {
                $warnings[] = 'OSRM match confidence was too low; route geometry fallback was used.';

                return [
                    'coords' => $routeFallbackCoords,
                    'matched_points' => 0,
                    'warnings' => $warnings,
                ];
            }
        }

        if (count($mergedCoords) < 2) {
            return [
                'coords' => $rawCoords,
                'matched_points' => $matchedCount,
                'warnings' => array_merge(
                    $warnings,
                    ['Matched geometry was empty. Falling back to raw filtered coordinates.']
                ),
            ];
        }

        return [
            'coords' => $mergedCoords,
            'matched_points' => $matchedCount,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param list<array{lat: float, lon: float, time: \DateTimeImmutable}> $points
     * @return list<array{start: int, points: list<array{lat: float, lon: float, time: \DateTimeImmutable}>}>
     */
    private function chunkPoints(array $points, int $chunkSize, int $overlap): array
    {
        $chunks = [];
        $count = count($points);
        $start = 0;

        while ($start < $count) {
            $end = min($start + $chunkSize, $count);
            $chunks[] = [
                'start' => $start,
                'points' => array_slice($points, $start, $end - $start),
            ];

            if ($end >= $count) {
                break;
            }

            $start = $end - $overlap;
        }

        return $chunks;
    }

    /**
     * @param list<array{lat: float, lon: float, time: \DateTimeImmutable}> $chunkPoints
     * @return array{
     *   ok: bool,
     *   coords: list<array{0: float, 1: float}>,
     *   matched_local_indexes: list<int>,
     *   warning: string
     * }
     */
    private function matchChunk(string $baseUrl, array $chunkPoints, int $chunkIndex): array
    {
        $rawCoords = $this->pointsToCoords($chunkPoints);
        $coordsString = implode(';', array_map(
            static fn (array $point): string => $point['lon'] . ',' . $point['lat'],
            $chunkPoints
        ));

        $query = http_build_query([
            'overview' => 'full',
            'geometries' => 'geojson',
            'annotations' => 'distance,duration',
            'gaps' => 'ignore',
            'tidy' => 'true',
            'timestamps' => $this->buildMonotonicTimestampString($chunkPoints),
            'radiuses' => implode(
                ';',
                array_fill(0, count($chunkPoints), (string) ((float) ($this->config['OSRM_MATCH_RADIUS_M'] ?? 80.0)))
            ),
        ]);

        $url = rtrim($baseUrl, '/') . '/match/v1/driving/' . $coordsString . '?' . $query;

        $timeout = (int) ($this->config['OSRM_REQUEST_TIMEOUT_S'] ?? 15);
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $timeout,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\n",
            ],
        ]);

        $responseBody = @file_get_contents($url, false, $context);
        if ($responseBody === false) {
            $routeFallback = $this->routeFallback($baseUrl, $chunkPoints);
            if ($routeFallback !== null && count($routeFallback) >= 2) {
                return [
                    'ok' => false,
                    'coords' => $routeFallback,
                    'matched_local_indexes' => [],
                    'warning' => sprintf(
                        'Chunk %d could not reach OSRM match; road-route fallback was used.',
                        $chunkIndex + 1
                    ),
                ];
            }

            return [
                'ok' => false,
                'coords' => $rawCoords,
                'matched_local_indexes' => [],
                'warning' => sprintf(
                    'Chunk %d could not reach OSRM. Raw coordinates were used for this chunk.',
                    $chunkIndex + 1
                ),
            ];
        }

        /** @var mixed $decoded */
        $decoded = json_decode($responseBody, true);
        if (!is_array($decoded)) {
            $routeFallback = $this->routeFallback($baseUrl, $chunkPoints);
            if ($routeFallback !== null && count($routeFallback) >= 2) {
                return [
                    'ok' => false,
                    'coords' => $routeFallback,
                    'matched_local_indexes' => [],
                    'warning' => sprintf(
                        'Chunk %d returned invalid match JSON; road-route fallback was used.',
                        $chunkIndex + 1
                    ),
                ];
            }

            return [
                'ok' => false,
                'coords' => $rawCoords,
                'matched_local_indexes' => [],
                'warning' => sprintf(
                    'Chunk %d returned invalid OSRM JSON. Raw coordinates were used for this chunk.',
                    $chunkIndex + 1
                ),
            ];
        }

        $code = $decoded['code'] ?? null;
        if ($code !== 'Ok') {
            $message = is_string($decoded['message'] ?? null) ? $decoded['message'] : 'Unknown OSRM error';
            $routeFallback = $this->routeFallback($baseUrl, $chunkPoints);
            if ($routeFallback !== null && count($routeFallback) >= 2) {
                return [
                    'ok' => false,
                    'coords' => $routeFallback,
                    'matched_local_indexes' => [],
                    'warning' => sprintf(
                        'Chunk %d OSRM match failed (%s); road-route fallback was used.',
                        $chunkIndex + 1,
                        $message
                    ),
                ];
            }

            return [
                'ok' => false,
                'coords' => $rawCoords,
                'matched_local_indexes' => [],
                'warning' => sprintf(
                    'Chunk %d OSRM match failed (%s). Raw coordinates were used for this chunk.',
                    $chunkIndex + 1,
                    $message
                ),
            ];
        }

        $coords = [];
        $ignoredWarnings = [];
        $matchings = $decoded['matchings'] ?? [];
        if (is_array($matchings)) {
            foreach ($matchings as $matching) {
                if (!is_array($matching)) {
                    continue;
                }

                $geometry = $matching['geometry']['coordinates'] ?? null;
                if (!is_array($geometry)) {
                    continue;
                }

                $validCoords = [];
                foreach ($geometry as $coord) {
                    if (!is_array($coord) || count($coord) < 2) {
                        continue;
                    }
                    $lon = (float) $coord[0];
                    $lat = (float) $coord[1];
                    $validCoords[] = [$lon, $lat];
                }

                $coords = $this->mergeWithOverlapAndRoadBridge(
                    $baseUrl,
                    $coords,
                    $validCoords,
                    $chunkIndex,
                    $ignoredWarnings
                );
            }
        }

        if (count($coords) < 2) {
            $routeFallback = $this->routeFallback($baseUrl, $chunkPoints);
            if ($routeFallback !== null && count($routeFallback) >= 2) {
                return [
                    'ok' => false,
                    'coords' => $routeFallback,
                    'matched_local_indexes' => [],
                    'warning' => sprintf(
                        'Chunk %d had no usable matched geometry; road-route fallback was used.',
                        $chunkIndex + 1
                    ),
                ];
            }

            return [
                'ok' => false,
                'coords' => $rawCoords,
                'matched_local_indexes' => [],
                'warning' => sprintf(
                    'Chunk %d had no usable matched geometry. Raw coordinates were used for this chunk.',
                    $chunkIndex + 1
                ),
            ];
        }

        $matchedLocalIndexes = [];
        $tracepoints = $decoded['tracepoints'] ?? [];
        if (is_array($tracepoints)) {
            foreach ($tracepoints as $index => $tracepoint) {
                if ($tracepoint !== null) {
                    $matchedLocalIndexes[] = (int) $index;
                }
            }
        }

        return [
            'ok' => true,
            'coords' => $coords,
            'matched_local_indexes' => $matchedLocalIndexes,
            'warning' => '',
        ];
    }

    /**
     * @param list<array{0: float, 1: float}> $existing
     * @param list<array{0: float, 1: float}> $incoming
     * @param list<string> $warnings
     * @return list<array{0: float, 1: float}>
     */
    private function mergeWithOverlapAndRoadBridge(
        string $baseUrl,
        array $existing,
        array $incoming,
        int $chunkIndex,
        array &$warnings
    ): array {
        if ($incoming === []) {
            return $existing;
        }

        if ($existing === []) {
            return $incoming;
        }

        $lastExisting = $existing[count($existing) - 1];
        [$nearestIndex, $nearestDistance] = $this->findNearestIncomingIndex($incoming, $lastExisting);

        $overlapJoinToleranceMeters = (float) ($this->config['CHUNK_OVERLAP_JOIN_TOLERANCE_M'] ?? 40.0);
        if ($nearestIndex !== null && $nearestDistance <= $overlapJoinToleranceMeters) {
            $incoming = array_slice($incoming, $nearestIndex + 1);
            if ($incoming === []) {
                return $existing;
            }
        }

        $gapDistance = Geo::haversineMetersForCoords($lastExisting, $incoming[0]);
        $roadBridgeGapMeters = (float) ($this->config['ROAD_BRIDGE_GAP_MIN_M'] ?? 120.0);
        if ($gapDistance > $roadBridgeGapMeters) {
            $bridgeCoords = $this->routeBetweenCoords($baseUrl, $lastExisting, $incoming[0]);
            if ($bridgeCoords !== null && count($bridgeCoords) >= 2) {
                $existing = $this->mergeCoords($existing, array_slice($bridgeCoords, 1));
            } else {
                $warnings[] = sprintf(
                    'Chunk %d had a %.0fm geometry gap that could not be road-bridged.',
                    $chunkIndex + 1,
                    $gapDistance
                );
            }
        }

        return $this->mergeCoords($existing, $incoming);
    }

    /**
     * @param list<array{0: float, 1: float}> $coords
     * @param array{0: float, 1: float} $target
     * @return array{0: ?int, 1: float}
     */
    private function findNearestIncomingIndex(array $coords, array $target): array
    {
        if ($coords === []) {
            return [null, INF];
        }

        $nearestIndex = null;
        $nearestDistance = INF;

        foreach ($coords as $index => $coord) {
            $distance = Geo::haversineMetersForCoords($target, $coord);
            if ($distance < $nearestDistance) {
                $nearestDistance = $distance;
                $nearestIndex = (int) $index;
            }
        }

        return [$nearestIndex, $nearestDistance];
    }

    /**
     * @param array{0: float, 1: float} $from
     * @param array{0: float, 1: float} $to
     * @return list<array{0: float, 1: float}>|null
     */
    private function routeBetweenCoords(string $baseUrl, array $from, array $to): ?array
    {
        $coordsString = $from[0] . ',' . $from[1] . ';' . $to[0] . ',' . $to[1];
        return $this->requestRouteGeometry($baseUrl, $coordsString);
    }

    /**
     * @param list<array{0: float, 1: float}> $existing
     * @param list<array{0: float, 1: float}> $incoming
     * @return list<array{0: float, 1: float}>
     */
    private function mergeCoords(array $existing, array $incoming): array
    {
        if ($incoming === []) {
            return $existing;
        }

        $dedupeToleranceMeters = (float) ($this->config['MERGE_DEDUP_TOLERANCE_M'] ?? 5.0);

        foreach ($incoming as $coord) {
            if ($existing === []) {
                $existing[] = $coord;
                continue;
            }

            $last = $existing[count($existing) - 1];
            $distance = Geo::haversineMetersForCoords($last, $coord);
            if ($distance <= $dedupeToleranceMeters) {
                continue;
            }

            $existing[] = $coord;
        }

        return $existing;
    }

    /**
     * @param list<array{lat: float, lon: float, time: \DateTimeImmutable}> $points
     * @return list<array{0: float, 1: float}>
     */
    private function pointsToCoords(array $points): array
    {
        return array_values(array_map(
            static fn (array $point): array => [(float) $point['lon'], (float) $point['lat']],
            $points
        ));
    }

    /**
     * @param list<array{lat: float, lon: float, time: \DateTimeImmutable}> $points
     * @return list<array{0: float, 1: float}>|null
     */
    private function routeFallback(string $baseUrl, array $points): ?array
    {
        $waypoints = $this->buildRouteWaypoints($points);
        if (count($waypoints) < 2) {
            return null;
        }

        $coordsString = implode(';', array_map(
            static fn (array $point): string => $point['lon'] . ',' . $point['lat'],
            $waypoints
        ));

        return $this->requestRouteGeometry($baseUrl, $coordsString);
    }

    /**
     * @param list<array{lat: float, lon: float, time: \DateTimeImmutable}> $points
     */
    private function buildMonotonicTimestampString(array $points): string
    {
        $timestamps = [];
        $last = null;

        foreach ($points as $point) {
            $current = (int) $point['time']->getTimestamp();
            if ($last !== null && $current <= $last) {
                $current = $last + 1;
            }

            $timestamps[] = (string) $current;
            $last = $current;
        }

        return implode(';', $timestamps);
    }

    /**
     * @return list<array{0: float, 1: float}>|null
     */
    private function requestRouteGeometry(string $baseUrl, string $coordsString): ?array
    {
        $query = http_build_query([
            'overview' => 'full',
            'geometries' => 'geojson',
            'steps' => 'false',
        ]);

        $url = rtrim($baseUrl, '/') . '/route/v1/driving/' . $coordsString . '?' . $query;
        $timeout = (int) ($this->config['OSRM_REQUEST_TIMEOUT_S'] ?? 15);
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $timeout,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\n",
            ],
        ]);

        $responseBody = @file_get_contents($url, false, $context);
        if ($responseBody === false) {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($responseBody, true);
        if (!is_array($decoded) || ($decoded['code'] ?? null) !== 'Ok') {
            return null;
        }

        $coordinates = $decoded['routes'][0]['geometry']['coordinates'] ?? null;
        if (!is_array($coordinates)) {
            return null;
        }

        $routeCoords = [];
        foreach ($coordinates as $coord) {
            if (!is_array($coord) || count($coord) < 2) {
                continue;
            }
            $routeCoords[] = [(float) $coord[0], (float) $coord[1]];
        }

        if (count($routeCoords) < 2) {
            return null;
        }

        return $routeCoords;
    }

    /**
     * @param list<array{lat: float, lon: float, time: \DateTimeImmutable}> $points
     * @return list<array{lat: float, lon: float, time: \DateTimeImmutable}>
     */
    private function buildRouteWaypoints(array $points): array
    {
        $count = count($points);
        if ($count < 2) {
            return $points;
        }

        $first = $points[0];
        $last = $points[$count - 1];
        $directDistanceMeters = Geo::haversineMeters($first['lat'], $first['lon'], $last['lat'], $last['lon']);
        if ($directDistanceMeters < 40.0) {
            return [];
        }

        $latitudes = array_column($points, 'lat');
        $longitudes = array_column($points, 'lon');
        $bboxDiagonalMeters = Geo::haversineMeters(
            (float) min($latitudes),
            (float) min($longitudes),
            (float) max($latitudes),
            (float) max($longitudes)
        );

        // For a very local cloud, first+last avoids drawing dense noisy loops.
        if ($bboxDiagonalMeters <= 350.0) {
            return [$first, $last];
        }

        $waypoints = [$first];
        $lastWaypoint = $first;

        for ($i = 1; $i < $count - 1; $i++) {
            $point = $points[$i];
            $distanceFromLast = Geo::haversineMeters(
                $lastWaypoint['lat'],
                $lastWaypoint['lon'],
                $point['lat'],
                $point['lon']
            );
            $secondsFromLast = $point['time']->getTimestamp() - $lastWaypoint['time']->getTimestamp();

            $shouldKeep = $distanceFromLast >= 600.0
                || ($distanceFromLast >= 300.0 && $secondsFromLast >= 300)
                || $secondsFromLast >= 900;

            if ($shouldKeep) {
                $waypoints[] = $point;
                $lastWaypoint = $point;
            }
        }

        $lastDistance = Geo::haversineMeters(
            $lastWaypoint['lat'],
            $lastWaypoint['lon'],
            $last['lat'],
            $last['lon']
        );
        if ($lastDistance >= 80.0) {
            $waypoints[] = $last;
        }

        if (count($waypoints) < 2) {
            return [$first, $last];
        }

        // Keep request size low even for long no-match traces.
        $maxWaypoints = 20;
        if (count($waypoints) > $maxWaypoints) {
            $thinned = [$waypoints[0]];
            $middleCount = $maxWaypoints - 2;
            $totalMiddle = count($waypoints) - 2;
            $step = $totalMiddle / max(1, $middleCount);

            for ($i = 1; $i <= $middleCount; $i++) {
                $index = (int) round($i * $step);
                $index = max(1, min(count($waypoints) - 2, $index));
                $thinned[] = $waypoints[$index];
            }

            $thinned[] = $waypoints[count($waypoints) - 1];
            $waypoints = $thinned;
        }

        return $waypoints;
    }
}
