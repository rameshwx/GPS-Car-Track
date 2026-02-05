<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/ValidationException.php';
require_once __DIR__ . '/../src/Geo.php';
require_once __DIR__ . '/../src/MatcherInterface.php';
require_once __DIR__ . '/../src/TrackProcessor.php';

use App\MatcherInterface;
use App\TrackProcessor;

final class DummyMatcher implements MatcherInterface
{
    public function match(array $points): array
    {
        $coords = array_map(static fn (array $point): array => [$point['lon'], $point['lat']], $points);

        return [
            'coords' => $coords,
            'matched_points' => count($points),
            'warnings' => [],
        ];
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

function testPingPongRemoval(TrackProcessor $processor): void
{
    $base = new DateTimeImmutable('2026-02-03T00:00:00+05:30');
    $points = [
        ['lat' => 6.0, 'lon' => 79.0, 'time' => $base, 'source_row' => 1],
        ['lat' => 6.0, 'lon' => 79.0010, 'time' => $base->modify('+60 seconds'), 'source_row' => 2],
        ['lat' => 6.0, 'lon' => 79.0, 'time' => $base->modify('+120 seconds'), 'source_row' => 3],
        ['lat' => 6.0, 'lon' => 79.0010, 'time' => $base->modify('+180 seconds'), 'source_row' => 4],
        ['lat' => 6.0, 'lon' => 79.0, 'time' => $base->modify('+240 seconds'), 'source_row' => 5],
    ];

    $result = $processor->applyPingPongFilter($points);
    assertTrue($result['removed'] === 2, 'Ping-pong filter should remove 2 spikes.');
    assertTrue(count($result['points']) === 3, 'Ping-pong filter should leave 3 points.');
}

function testStopCompression(TrackProcessor $processor): void
{
    $base = new DateTimeImmutable('2026-02-03T08:00:00+05:30');
    $points = [
        ['lat' => 6.9000, 'lon' => 79.8600, 'time' => $base, 'source_row' => 1],
        ['lat' => 6.9002, 'lon' => 79.8601, 'time' => $base->modify('+60 seconds'), 'source_row' => 2],
        ['lat' => 6.8999, 'lon' => 79.8602, 'time' => $base->modify('+120 seconds'), 'source_row' => 3],
        ['lat' => 6.9001, 'lon' => 79.8598, 'time' => $base->modify('+180 seconds'), 'source_row' => 4],
        ['lat' => 6.9000, 'lon' => 79.8601, 'time' => $base->modify('+240 seconds'), 'source_row' => 5],
        ['lat' => 6.9002, 'lon' => 79.8600, 'time' => $base->modify('+300 seconds'), 'source_row' => 6],
        ['lat' => 6.8999, 'lon' => 79.8600, 'time' => $base->modify('+360 seconds'), 'source_row' => 7],
        ['lat' => 6.9050, 'lon' => 79.8650, 'time' => $base->modify('+420 seconds'), 'source_row' => 8],
    ];

    $result = $processor->compressStopJitter($points);
    assertTrue($result['clusters'] === 1, 'Stop compression should detect one stop cluster.');
    assertTrue(count($result['points']) === 2, 'Stop compression should condense cluster into one point.');
}

function testSpeedOutlier(TrackProcessor $processor): void
{
    $base = new DateTimeImmutable('2026-02-03T09:00:00+05:30');
    $points = [
        ['lat' => 6.9000, 'lon' => 79.8600, 'time' => $base, 'source_row' => 1],
        ['lat' => 6.9000, 'lon' => 80.8600, 'time' => $base->modify('+60 seconds'), 'source_row' => 2],
        ['lat' => 6.9002, 'lon' => 79.8601, 'time' => $base->modify('+120 seconds'), 'source_row' => 3],
    ];

    $result = $processor->removeSpeedOutliers($points);
    assertTrue($result['removed'] === 1, 'Speed filter should remove one outlier.');
    assertTrue(count($result['points']) === 2, 'Speed filter should keep two plausible points.');
}

function testScatterLoopCompression(TrackProcessor $processor): void
{
    $base = new DateTimeImmutable('2026-02-03T10:00:00+05:30');

    $points = [
        // Short movement into the stop area.
        ['lat' => 6.9000, 'lon' => 79.8600, 'time' => $base, 'source_row' => 1],
        ['lat' => 6.9010, 'lon' => 79.8610, 'time' => $base->modify('+60 seconds'), 'source_row' => 2],
    ];

    // 25 minutes of GPS wobble around the same place.
    for ($i = 0; $i < 25; $i++) {
        $lat = 6.9015 + (($i % 5) * 0.0002) - (($i % 3) * 0.0001);
        $lon = 79.8615 + (($i % 4) * 0.0002) - (($i % 2) * 0.0001);
        $points[] = [
            'lat' => $lat,
            'lon' => $lon,
            'time' => $base->modify('+' . ((($i + 2) * 60)) . ' seconds'),
            'source_row' => $i + 3,
        ];
    }

    $result = $processor->compressScatterLoops($points);
    assertTrue($result['clusters'] >= 1, 'Scatter loop compression should detect at least one jitter cluster.');
    assertTrue(count($result['points']) < count($points), 'Scatter loop compression should reduce point count.');
}

function testGroupingAndProcessing(TrackProcessor $processor): void
{
    $rows = [
        [
            'UserID' => 'APM0001',
            'Longitude' => '79.8600',
            'Latitude' => '6.9000',
            'UpdatedOn' => '46056.0100',
        ],
        [
            'UserID' => 'APM0001',
            'Longitude' => '79.8610',
            'Latitude' => '6.9010',
            'UpdatedOn' => '46056.0200',
        ],
        [
            'UserID' => 'APM0001',
            'Longitude' => '79.8620',
            'Latitude' => '6.9020',
            'UpdatedOn' => '46057.0100',
        ],
        [
            'UserID' => 'APM0001',
            'Longitude' => '79.8630',
            'Latitude' => '6.9030',
            'UpdatedOn' => '46057.0200',
        ],
        [
            'UserID' => 'APM0002',
            'Longitude' => '79.8640',
            'Latitude' => '6.9040',
            'UpdatedOn' => '46056.0150',
        ],
        [
            'UserID' => 'APM0002',
            'Longitude' => '79.8650',
            'Latitude' => '6.9050',
            'UpdatedOn' => '46056.0250',
        ],
    ];

    $result = $processor->processRows($rows);
    assertTrue(count($result['tracks']) === 3, 'Rows should be grouped into 3 tracks (user + day).');
}

$config = [
    'APP_TIMEZONE' => 'Asia/Colombo',
    'STOP_RADIUS_M' => 100,
    'STOP_MIN_DURATION_S' => 300,
    'PINGPONG_RETURN_RADIUS_M' => 35,
    'PINGPONG_JUMP_MIN_M' => 80,
    'PINGPONG_CYCLE_MAX_S' => 180,
    'MAX_CAR_SPEED_KMH' => 150,
    'OSRM_MATCH_CHUNK_SIZE' => 90,
    'OSRM_MATCH_OVERLAP' => 10,
    'MERGE_DEDUP_TOLERANCE_M' => 5,
];

$processor = new TrackProcessor($config, new DummyMatcher());

testPingPongRemoval($processor);
testStopCompression($processor);
testSpeedOutlier($processor);
testScatterLoopCompression($processor);
testGroupingAndProcessing($processor);

echo "All algorithm tests passed.\n";
