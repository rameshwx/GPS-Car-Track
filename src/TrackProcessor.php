<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;

final class TrackProcessor
{
    /** @var array<string, mixed> */
    private array $config;

    private MatcherInterface $matcher;
    private DateTimeZone $timezone;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config, MatcherInterface $matcher)
    {
        $this->config = $config;
        $this->matcher = $matcher;
        $this->timezone = new DateTimeZone((string) $config['APP_TIMEZONE']);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{tracks: list<array<string, mixed>>, warnings: list<string>}
     */
    public function processRows(array $rows): array
    {
        $groups = [];
        $warnings = [];
        $skippedMissingExecutive = 0;
        $skippedInvalidCoordinate = 0;
        $skippedInvalidTime = 0;

        foreach ($rows as $index => $row) {
            $UserID = trim((string) $this->getRowValue($row, 'UserID'));
            if ($UserID === '') {
                $skippedMissingExecutive++;
                continue;
            }

            $lat = $this->toNullableFloat($this->getRowValue($row, 'Latitude'));
            $lon = $this->toNullableFloat($this->getRowValue($row, 'Longitude'));
            if ($lat === null || $lon === null) {
                $skippedInvalidCoordinate++;
                continue;
            }

            if ($lat < -90.0 || $lat > 90.0 || $lon < -180.0 || $lon > 180.0) {
                $skippedInvalidCoordinate++;
                continue;
            }

            $timestamp = $this->parseTime($this->getRowValue($row, 'UpdatedOn'));
            if ($timestamp === null) {
                $skippedInvalidTime++;
                continue;
            }

            $date = $timestamp->setTimezone($this->timezone)->format('Y-m-d');
            $groupKey = $UserID . '|' . $date;

            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'executive_code' => $UserID,
                    'date' => $date,
                    'points' => [],
                ];
            }

            $groups[$groupKey]['points'][] = [
                'lat' => $lat,
                'lon' => $lon,
                'time' => $timestamp,
                'source_row' => $index + 2,
            ];
        }

        if ($groups === []) {
            throw new ValidationException('No valid GPS rows were found in the uploaded file.');
        }

        usort($groups, static function (array $a, array $b): int {
            $byCode = strcmp((string) $a['executive_code'], (string) $b['executive_code']);
            if ($byCode !== 0) {
                return $byCode;
            }

            return strcmp((string) $a['date'], (string) $b['date']);
        });

        $tracks = [];

        foreach ($groups as $group) {
            /** @var list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}> $groupPoints */
            $groupPoints = $group['points'];
            $groupPoints = $this->sortPoints($groupPoints);

            $rawPointsCount = count($groupPoints);
            if ($rawPointsCount === 0) {
                continue;
            }

            $preCleaned = $this->preCleanPoints($groupPoints);
            if ($preCleaned === []) {
                continue;
            }

            $rawCoords = $this->pointsToCoords($preCleaned);

            $pingPong = $this->applyPingPongFilter($preCleaned);
            $afterPingPong = $pingPong['points'];

            $compressedStops = $this->compressStopJitter($afterPingPong);
            $afterStopCompression = $compressedStops['points'];

            $scatterCompression = $this->compressScatterLoops($afterStopCompression);
            $afterScatterCompression = $scatterCompression['points'];

            $speedSanity = $this->removeSpeedOutliers($afterScatterCompression);
            $filteredPoints = $speedSanity['points'];
            $lowConfidenceFilterApplied = false;
            $aggressiveScatterClusters = 0;
            $aggressiveSpeedOutliersRemoved = 0;

            if ($filteredPoints === []) {
                $filteredPoints = $preCleaned;
            }

            $matchResult = $this->matcher->match($filteredPoints);
            $matchingRatio = count($filteredPoints) > 0
                ? ((int) $matchResult['matched_points']) / count($filteredPoints)
                : 0.0;

            if ($matchingRatio < 0.15 && count($filteredPoints) >= 8) {
                $aggressiveScatter = $this->compressScatterLoopsAggressive($filteredPoints);
                $aggressivePoints = $aggressiveScatter['points'];
                $aggressiveScatterClustersCandidate = $aggressiveScatter['clusters'];

                if (count($aggressivePoints) >= 2 && count($aggressivePoints) < count($filteredPoints)) {
                    $aggressiveSpeedSanity = $this->removeSpeedOutliers($aggressivePoints);
                    $aggressivePoints = $aggressiveSpeedSanity['points'];
                    $aggressiveSpeedOutliersRemovedCandidate = $aggressiveSpeedSanity['removed'];

                    $aggressiveMatchResult = $this->matcher->match($aggressivePoints);

                    $baseFilteredDistance = Geo::distanceKmFromCoords($this->pointsToCoords($filteredPoints));
                    $aggressiveFilteredDistance = Geo::distanceKmFromCoords($this->pointsToCoords($aggressivePoints));
                    $aggressiveHasBetterMatch = $aggressiveMatchResult['matched_points'] > $matchResult['matched_points'];
                    $aggressiveHasCleanerFallback = $aggressiveMatchResult['matched_points'] === $matchResult['matched_points']
                        && (
                            count($aggressivePoints) <= (int) floor(count($filteredPoints) * 0.8)
                            || $aggressiveFilteredDistance <= ($baseFilteredDistance * 0.8)
                        );

                    if ($aggressiveHasBetterMatch || $aggressiveHasCleanerFallback) {
                        $filteredPoints = $aggressivePoints;
                        $matchResult = $aggressiveMatchResult;
                        $lowConfidenceFilterApplied = true;
                        $aggressiveScatterClusters = $aggressiveScatterClustersCandidate;
                        $aggressiveSpeedOutliersRemoved = $aggressiveSpeedOutliersRemovedCandidate;
                    }
                }
            }

            $finalCoords = $matchResult['coords'];
            if (count($finalCoords) < 2 && count($filteredPoints) >= 2) {
                $finalCoords = $this->pointsToCoords($filteredPoints);
            }

            $trackWarnings = $matchResult['warnings'];
            if ($lowConfidenceFilterApplied) {
                array_unshift(
                    $trackWarnings,
                    'Applied aggressive stationary-noise filtering because OSRM match confidence was low.'
                );
            }

            $startPoint = $preCleaned[0];
            $endPoint = $preCleaned[count($preCleaned) - 1];

            $trackIdSafeCode = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) $group['executive_code']);
            if (!is_string($trackIdSafeCode) || $trackIdSafeCode === '') {
                $trackIdSafeCode = 'track';
            }

            $tracks[] = [
                'track_id' => $trackIdSafeCode . '_' . $group['date'],
                'executive_code' => $group['executive_code'],
                'date' => $group['date'],
                'timezone' => $this->timezone->getName(),
                'stats' => [
                    'raw_points' => $rawPointsCount,
                    'filtered_points' => count($filteredPoints),
                    'matched_points' => (int) $matchResult['matched_points'],
                    'distance_km' => round(Geo::distanceKmFromCoords($finalCoords), 2),
                    'pingpong_removed' => $pingPong['removed'],
                    'stop_clusters_compressed' => $compressedStops['clusters'],
                    'scatter_clusters_compressed' => $scatterCompression['clusters'],
                    'scatter_clusters_compressed_aggressive' => $aggressiveScatterClusters,
                    'low_confidence_filter_applied' => $lowConfidenceFilterApplied,
                    'aggressive_speed_outliers_removed' => $aggressiveSpeedOutliersRemoved,
                    'speed_outliers_removed' => $speedSanity['removed'],
                ],
                'route_geojson' => [
                    'type' => 'LineString',
                    'coordinates' => $finalCoords,
                ],
                'raw_geojson' => [
                    'type' => 'LineString',
                    'coordinates' => $rawCoords,
                ],
                'start' => [
                    'lat' => $startPoint['lat'],
                    'lon' => $startPoint['lon'],
                    'time' => $startPoint['time']->setTimezone($this->timezone)->format(DATE_ATOM),
                ],
                'end' => [
                    'lat' => $endPoint['lat'],
                    'lon' => $endPoint['lon'],
                    'time' => $endPoint['time']->setTimezone($this->timezone)->format(DATE_ATOM),
                ],
                'warnings' => array_values($trackWarnings),
            ];
        }

        if ($tracks === []) {
            throw new ValidationException('No usable tracks could be built from this file.');
        }

        if ($skippedMissingExecutive > 0 || $skippedInvalidCoordinate > 0 || $skippedInvalidTime > 0) {
            $warnings[] = sprintf(
                'Skipped rows - missing UserID: %d, invalid coordinates: %d, invalid timestamp: %d.',
                $skippedMissingExecutive,
                $skippedInvalidCoordinate,
                $skippedInvalidTime
            );
        }

        return [
            'tracks' => $tracks,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}> $points
     * @return list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}>
     */
    private function sortPoints(array $points): array
    {
        usort($points, static function (array $a, array $b): int {
            return $a['time'] <=> $b['time'];
        });

        return $points;
    }

    /**
     * @param list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}> $points
     * @return list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}>
     */
    public function preCleanPoints(array $points): array
    {
        if ($points === []) {
            return [];
        }

        $dedupedByTimestamp = [];
        foreach ($points as $point) {
            $key = $point['time']->format('U.u');
            $dedupedByTimestamp[$key] = $point;
        }

        $result = array_values($dedupedByTimestamp);
        $cleaned = [];

        foreach ($result as $point) {
            if ($cleaned === []) {
                $cleaned[] = $point;
                continue;
            }

            $last = $cleaned[count($cleaned) - 1];
            $isSameCoord = abs($last['lat'] - $point['lat']) < 1e-12
                && abs($last['lon'] - $point['lon']) < 1e-12;

            if ($isSameCoord) {
                continue;
            }

            $cleaned[] = $point;
        }

        return $cleaned;
    }

    /**
     * @param list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}> $points
     * @return array{
     *   points: list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}>,
     *   removed: int
     * }
     */
    public function applyPingPongFilter(array $points): array
    {
        if (count($points) < 3) {
            return ['points' => $points, 'removed' => 0];
        }

        $returnRadius = (float) ($this->config['PINGPONG_RETURN_RADIUS_M'] ?? 35.0);
        $jumpMin = (float) ($this->config['PINGPONG_JUMP_MIN_M'] ?? 80.0);
        $maxCycleSeconds = (int) ($this->config['PINGPONG_CYCLE_MAX_S'] ?? 180);

        $removed = 0;
        $current = $points;

        do {
            $removedThisPass = 0;
            $next = [$current[0]];

            for ($i = 1, $count = count($current); $i < $count - 1; $i++) {
                $pointA = $next[count($next) - 1];
                $pointB = $current[$i];
                $pointC = $current[$i + 1];

                $duration = $pointC['time']->getTimestamp() - $pointA['time']->getTimestamp();
                $distanceAB = Geo::haversineMeters($pointA['lat'], $pointA['lon'], $pointB['lat'], $pointB['lon']);
                $distanceBC = Geo::haversineMeters($pointB['lat'], $pointB['lon'], $pointC['lat'], $pointC['lon']);
                $distanceAC = Geo::haversineMeters($pointA['lat'], $pointA['lon'], $pointC['lat'], $pointC['lon']);

                $isPingPong = $duration > 0
                    && $duration <= $maxCycleSeconds
                    && $distanceAC <= $returnRadius
                    && $distanceAB >= $jumpMin
                    && $distanceBC >= $jumpMin;

                if ($isPingPong) {
                    $removedThisPass++;
                    $removed++;
                    continue;
                }

                $next[] = $pointB;
            }

            $next[] = $current[count($current) - 1];
            $current = $next;
        } while ($removedThisPass > 0 && count($current) >= 3);

        return [
            'points' => $current,
            'removed' => $removed,
        ];
    }

    /**
     * @param list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}> $points
     * @return array{
     *   points: list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}>,
     *   clusters: int
     * }
     */
    public function compressStopJitter(array $points): array
    {
        if (count($points) < 2) {
            return ['points' => $points, 'clusters' => 0];
        }

        $radiusMeters = (float) ($this->config['STOP_RADIUS_M'] ?? 100.0);
        $minDurationSeconds = (int) ($this->config['STOP_MIN_DURATION_S'] ?? 300);

        $result = [];
        $clusters = 0;
        $count = count($points);
        $i = 0;

        while ($i < $count) {
            $cluster = [$points[$i]];
            $j = $i + 1;

            while ($j < $count) {
                $clusterLatitudes = array_column($cluster, 'lat');
                $clusterLongitudes = array_column($cluster, 'lon');
                $centerLat = Geo::median(array_map('floatval', $clusterLatitudes));
                $centerLon = Geo::median(array_map('floatval', $clusterLongitudes));

                $candidate = $points[$j];
                $distanceToCenter = Geo::haversineMeters(
                    $centerLat,
                    $centerLon,
                    $candidate['lat'],
                    $candidate['lon']
                );

                if ($distanceToCenter > $radiusMeters) {
                    break;
                }

                $cluster[] = $candidate;
                $j++;
            }

            if (count($cluster) > 1) {
                $duration = $cluster[count($cluster) - 1]['time']->getTimestamp() - $cluster[0]['time']->getTimestamp();
                if ($duration >= $minDurationSeconds) {
                    $clusterLatitudes = array_column($cluster, 'lat');
                    $clusterLongitudes = array_column($cluster, 'lon');
                    $clusterRows = array_column($cluster, 'source_row');

                    $medianLat = Geo::median(array_map('floatval', $clusterLatitudes));
                    $medianLon = Geo::median(array_map('floatval', $clusterLongitudes));
                    $midpoint = $cluster[intdiv(count($cluster), 2)];

                    $result[] = [
                        'lat' => $medianLat,
                        'lon' => $medianLon,
                        'time' => $midpoint['time'],
                        'source_row' => (int) Geo::median(array_map('floatval', $clusterRows)),
                    ];

                    $clusters++;
                    $i = $j;
                    continue;
                }
            }

            $result[] = $points[$i];
            $i++;
        }

        return [
            'points' => $result,
            'clusters' => $clusters,
        ];
    }

    /**
     * Compresses long local scatter loops that usually happen when the user stays in one place
     * but GPS drifts around nearby coordinates.
     *
     * @param list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}> $points
     * @return array{
     *   points: list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}>,
     *   clusters: int
     * }
     */
    public function compressScatterLoops(array $points): array
    {
        if (count($points) < 8) {
            return ['points' => $points, 'clusters' => 0];
        }

        $stopRadius = (float) ($this->config['STOP_RADIUS_M'] ?? 100.0);
        $stopMinDuration = (int) ($this->config['STOP_MIN_DURATION_S'] ?? 300);

        $clusterRadiusMeters = max(150.0, $stopRadius * 2.0);
        $maxNetDisplacementMeters = max(80.0, $stopRadius * 1.2);
        $minDurationSeconds = max(1200, $stopMinDuration * 4);
        $minPointsInCluster = 10;
        $minLoopRatio = 4.0;

        return $this->compressScatterLoopsInternal(
            $points,
            $clusterRadiusMeters,
            $maxNetDisplacementMeters,
            $minDurationSeconds,
            $minPointsInCluster,
            $minLoopRatio
        );
    }

    /**
     * Stronger scatter-loop compression used only when initial OSRM confidence is low.
     *
     * @param list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}> $points
     * @return array{
     *   points: list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}>,
     *   clusters: int
     * }
     */
    public function compressScatterLoopsAggressive(array $points): array
    {
        if (count($points) < 8) {
            return ['points' => $points, 'clusters' => 0];
        }

        $stopRadius = (float) ($this->config['STOP_RADIUS_M'] ?? 100.0);
        $stopMinDuration = (int) ($this->config['STOP_MIN_DURATION_S'] ?? 300);

        $clusterRadiusMeters = max(200.0, $stopRadius * 2.5);
        $maxNetDisplacementMeters = max(120.0, $stopRadius * 1.8);
        $minDurationSeconds = max(600, $stopMinDuration * 2);
        $minPointsInCluster = 8;
        $minLoopRatio = 3.0;

        return $this->compressScatterLoopsInternal(
            $points,
            $clusterRadiusMeters,
            $maxNetDisplacementMeters,
            $minDurationSeconds,
            $minPointsInCluster,
            $minLoopRatio
        );
    }

    /**
     * @param list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}> $points
     * @return array{
     *   points: list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}>,
     *   clusters: int
     * }
     */
    private function compressScatterLoopsInternal(
        array $points,
        float $clusterRadiusMeters,
        float $maxNetDisplacementMeters,
        int $minDurationSeconds,
        int $minPointsInCluster,
        float $minLoopRatio
    ): array {
        $result = [];
        $clusters = 0;
        $i = 0;
        $count = count($points);

        while ($i < $count) {
            $cluster = [$points[$i]];
            $clusterLatitudes = [(float) $points[$i]['lat']];
            $clusterLongitudes = [(float) $points[$i]['lon']];
            $clusterPathMeters = 0.0;
            $j = $i + 1;

            while ($j < $count) {
                $centerLat = Geo::median($clusterLatitudes);
                $centerLon = Geo::median($clusterLongitudes);
                $candidate = $points[$j];

                $distanceToCenter = Geo::haversineMeters(
                    $centerLat,
                    $centerLon,
                    $candidate['lat'],
                    $candidate['lon']
                );

                if ($distanceToCenter > $clusterRadiusMeters) {
                    break;
                }

                $previousPoint = $points[$j - 1];
                $clusterPathMeters += Geo::haversineMeters(
                    $previousPoint['lat'],
                    $previousPoint['lon'],
                    $candidate['lat'],
                    $candidate['lon']
                );

                $cluster[] = $candidate;
                $clusterLatitudes[] = (float) $candidate['lat'];
                $clusterLongitudes[] = (float) $candidate['lon'];
                $j++;
            }

            if (count($cluster) >= $minPointsInCluster) {
                $clusterStart = $cluster[0];
                $clusterEnd = $cluster[count($cluster) - 1];
                $durationSeconds = $clusterEnd['time']->getTimestamp() - $clusterStart['time']->getTimestamp();
                $netDisplacementMeters = Geo::haversineMeters(
                    $clusterStart['lat'],
                    $clusterStart['lon'],
                    $clusterEnd['lat'],
                    $clusterEnd['lon']
                );
                $loopRatio = $clusterPathMeters / max(1.0, $netDisplacementMeters);

                $isScatterLoop = $durationSeconds >= $minDurationSeconds
                    && $netDisplacementMeters <= $maxNetDisplacementMeters
                    && $clusterPathMeters >= ($clusterRadiusMeters * 2.0)
                    && $loopRatio >= $minLoopRatio;

                if ($isScatterLoop) {
                    $clusterRows = array_column($cluster, 'source_row');
                    $result[] = [
                        'lat' => Geo::median($clusterLatitudes),
                        'lon' => Geo::median($clusterLongitudes),
                        'time' => $cluster[intdiv(count($cluster), 2)]['time'],
                        'source_row' => (int) Geo::median(array_map('floatval', $clusterRows)),
                    ];

                    $clusters++;
                    $i = $j;
                    continue;
                }
            }

            $result[] = $points[$i];
            $i++;
        }

        return [
            'points' => $result,
            'clusters' => $clusters,
        ];
    }

    /**
     * @param list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}> $points
     * @return array{
     *   points: list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}>,
     *   removed: int
     * }
     */
    public function removeSpeedOutliers(array $points): array
    {
        if (count($points) < 3) {
            return ['points' => $points, 'removed' => 0];
        }

        $maxSpeedKmh = (float) ($this->config['MAX_CAR_SPEED_KMH'] ?? 150.0);

        $result = [$points[0]];
        $removed = 0;

        for ($i = 1, $count = count($points); $i < $count - 1; $i++) {
            $prev = $result[count($result) - 1];
            $current = $points[$i];
            $next = $points[$i + 1];

            $dtPrevCurrent = $current['time']->getTimestamp() - $prev['time']->getTimestamp();
            $dtCurrentNext = $next['time']->getTimestamp() - $current['time']->getTimestamp();
            $dtPrevNext = $next['time']->getTimestamp() - $prev['time']->getTimestamp();

            if ($dtPrevCurrent <= 0 || $dtCurrentNext <= 0 || $dtPrevNext <= 0) {
                $removed++;
                continue;
            }

            $distancePrevCurrentKm = Geo::haversineMeters($prev['lat'], $prev['lon'], $current['lat'], $current['lon']) / 1000.0;
            $distanceCurrentNextKm = Geo::haversineMeters($current['lat'], $current['lon'], $next['lat'], $next['lon']) / 1000.0;
            $distancePrevNextKm = Geo::haversineMeters($prev['lat'], $prev['lon'], $next['lat'], $next['lon']) / 1000.0;

            $speedPrevCurrent = $distancePrevCurrentKm / ($dtPrevCurrent / 3600.0);
            $speedCurrentNext = $distanceCurrentNextKm / ($dtCurrentNext / 3600.0);
            $speedSkippingCurrent = $distancePrevNextKm / ($dtPrevNext / 3600.0);

            $isOutlier = $speedPrevCurrent > $maxSpeedKmh
                && $speedCurrentNext > $maxSpeedKmh
                && $speedSkippingCurrent <= $maxSpeedKmh;

            if ($isOutlier) {
                $removed++;
                continue;
            }

            $result[] = $current;
        }

        $result[] = $points[count($points) - 1];

        return [
            'points' => $result,
            'removed' => $removed,
        ];
    }

    /**
     * @param list<array{lat: float, lon: float, time: DateTimeImmutable, source_row: int}> $points
     * @return list<array{0: float, 1: float}>
     */
    private function pointsToCoords(array $points): array
    {
        return array_values(array_map(
            static fn (array $point): array => [(float) $point['lon'], (float) $point['lat']],
            $points
        ));
    }

    private function toNullableFloat(mixed $value): ?float
    {
        if ($value === null) {
            return null;
        }

        if (is_float($value) || is_int($value)) {
            return (float) $value;
        }

        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || !is_numeric($trimmed)) {
            return null;
        }

        return (float) $trimmed;
    }

    private function parseTime(mixed $value): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value)))) {
            $serial = (float) $value;
            $days = (int) floor($serial);
            $fractionalDay = $serial - $days;
            $seconds = (int) round($fractionalDay * 86400.0);

            $base = new DateTimeImmutable('1899-12-30 00:00:00', $this->timezone);
            return $base
                ->modify('+' . $days . ' days')
                ->modify('+' . $seconds . ' seconds');
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }

            try {
                return new DateTimeImmutable($trimmed, $this->timezone);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function getRowValue(array $row, string $targetColumn): mixed
    {
        if (array_key_exists($targetColumn, $row)) {
            return $row[$targetColumn];
        }

        foreach ($row as $column => $value) {
            if (strcasecmp($column, $targetColumn) === 0) {
                return $value;
            }
        }

        return null;
    }
}
