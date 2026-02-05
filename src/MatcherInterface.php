<?php
declare(strict_types=1);

namespace App;

interface MatcherInterface
{
    /**
     * @param list<array{lat: float, lon: float, time: \DateTimeImmutable}> $points
     * @return array{
     *   coords: list<array{0: float, 1: float}>,
     *   matched_points: int,
     *   warnings: list<string>
     * }
     */
    public function match(array $points): array;
}
