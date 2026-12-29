<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Tests\Unit\Service;

use OCA\MaintenanceTracker\Exception\ValidationException;
use OCA\MaintenanceTracker\Service\FuelEconomy;
use OCA\MaintenanceTracker\Service\GasStationPolicy;
use PHPUnit\Framework\TestCase;

final class GasStationPolicyTest extends TestCase {
	public function testHaversineAndNearestWithin100m(): void {
		// Two points ~55 meters apart in Middleburg, FL
		$dist = GasStationPolicy::haversineMeters(30.068900, -81.860300, 30.069400, -81.860300);
		$this->assertGreaterThan(50.0, $dist);
		$this->assertLessThan(60.0, $dist);

		$stations = [
			['uuid' => 's-far', 'name' => 'Far Station', 'latitude' => 30.072000, 'longitude' => -81.860300],
			['uuid' => 's-near', 'name' => 'Race Trac #2684', 'latitude' => 30.069400, 'longitude' => -81.860300],
			['uuid' => 's-none', 'name' => 'No GPS', 'latitude' => null, 'longitude' => null],
		];

		$match = GasStationPolicy::findNearest($stations, 30.068900, -81.860300, 100.0);
		$this->assertNotNull($match);
		$this->assertSame('s-near', $match['station']['uuid']);
		$this->assertLessThan(100.0, $match['distanceMeters']);

		$miss = GasStationPolicy::findNearest($stations, 30.100000, -81.860300, 100.0);
		$this->assertNull($miss);
	}

	public function testSingleStationSegmentAttributionAndMixedExclusion(): void {
		$mi = FuelEconomy::DISTANCE_UNITS['mi'];
		$gal = intdiv(FuelEconomy::VOLUME_UNITS['gal'], 1000);
		$fills = [
			// Opening fill at Station A
			['uuid' => 'f1', 'filledAt' => 1000, 'odometerMm' => 1000 * $mi, 'volumeUl' => 10 * $gal, 'full' => true, 'missed' => false, 'regime' => null, 'costMinor' => null, 'currency' => null, 'stationUuid' => 'station-a'],
			// Closing fill at Station A -> pure Station A stretch
			['uuid' => 'f2', 'filledAt' => 2000, 'odometerMm' => 1300 * $mi, 'volumeUl' => 10 * $gal, 'full' => true, 'missed' => false, 'regime' => null, 'costMinor' => null, 'currency' => null, 'stationUuid' => 'station-a'],
			// Closing fill at Station B -> mixed (anchor was A, close is B) -> null
			['uuid' => 'f3', 'filledAt' => 3000, 'odometerMm' => 1550 * $mi, 'volumeUl' => 10 * $gal, 'full' => true, 'missed' => false, 'regime' => null, 'costMinor' => null, 'currency' => null, 'stationUuid' => 'station-b'],
			// Closing fill at Station B -> pure Station B stretch
			['uuid' => 'f4', 'filledAt' => 4000, 'odometerMm' => 1800 * $mi, 'volumeUl' => 10 * $gal, 'full' => true, 'missed' => false, 'regime' => null, 'costMinor' => null, 'currency' => null, 'stationUuid' => 'station-b'],
		];

		$result = FuelEconomy::segments($fills);
		$this->assertCount(3, $result['segments']);
		$this->assertSame('station-a', $result['segments'][0]['stationUuid']);
		$this->assertNull($result['segments'][1]['stationUuid']);
		$this->assertSame('station-b', $result['segments'][2]['stationUuid']);
	}

	public function testOutlierThresholdsRequire3SegmentsAnd10PercentDiff(): void {
		$mi = FuelEconomy::DISTANCE_UNITS['mi'];
		$gal = intdiv(FuelEconomy::VOLUME_UNITS['gal'], 1000);
		$makeSeg = static fn (string $stationUuid, int $miles, int $gallons): array => [
			'valid' => true,
			'stationUuid' => $stationUuid,
			'distanceMm' => $miles * $mi,
			'volumeUl' => $gallons * $gal,
		];

		// Only 2 segments at Station A (30 mpg vs 25 mpg = +20%) -> NOT flagged (< 3 fills)
		$twoSegments = [
			$makeSeg('a', 300, 10),
			$makeSeg('a', 300, 10),
			$makeSeg('b', 250, 10),
			$makeSeg('b', 250, 10),
			$makeSeg('b', 250, 10),
		];
		$res2 = GasStationPolicy::analyzeOutliers($twoSegments, ['a' => 'Race Trac #2684', 'b' => 'Other Gas']);
		// Station B has 3 segments at 25 vs A's 30 (-16.7% worse), A has only 2 so A is not flagged
		$this->assertCount(1, $res2['outliers']);
		$this->assertSame('b', $res2['outliers'][0]['stationUuid']);
		$this->assertSame('worse', $res2['outliers'][0]['direction']);

		// 3 segments at Station A (28 mpg) vs Station B (25 mpg) -> +12% better -> flagged!
		$threeSegments = [
			$makeSeg('a', 280, 10),
			$makeSeg('a', 280, 10),
			$makeSeg('a', 280, 10),
			$makeSeg('b', 250, 10),
			$makeSeg('b', 250, 10),
			$makeSeg('b', 250, 10),
		];
		$res3 = GasStationPolicy::analyzeOutliers($threeSegments, ['a' => 'Race Trac #2684', 'b' => 'Other Gas']);
		$byId = [];
		foreach ($res3['outliers'] as $o) {
			$byId[$o['stationUuid']] = $o;
		}
		$this->assertArrayHasKey('a', $byId);
		$this->assertSame('better', $byId['a']['direction']);
		$this->assertSame(12.0, $byId['a']['percentDiff']);

		// Within 10% (26 mpg vs 25 mpg = +4%) -> NOT flagged
		$close = [
			$makeSeg('a', 260, 10),
			$makeSeg('a', 260, 10),
			$makeSeg('a', 260, 10),
			$makeSeg('b', 250, 10),
			$makeSeg('b', 250, 10),
			$makeSeg('b', 250, 10),
		];
		$resClose = GasStationPolicy::analyzeOutliers($close, ['a' => 'Station A', 'b' => 'Station B']);
		$this->assertSame([], $resClose['outliers']);
	}

	public function testExtractExifGpsFromArray(): void {
		$coords = GasStationPolicy::extractExifGpsFromArray([
			'GPSLatitude' => ['30/1', '4/1', '804/100'],
			'GPSLatitudeRef' => 'N',
			'GPSLongitude' => ['81/1', '51/1', '3708/100'],
			'GPSLongitudeRef' => 'W',
		]);
		$this->assertNotNull($coords);
		$this->assertEqualsWithDelta(30.0689, $coords['latitude'], 0.0001);
		$this->assertEqualsWithDelta(-81.8603, $coords['longitude'], 0.0001);

		$this->assertNull(GasStationPolicy::extractExifGpsFromArray([]));
	}

	public function testValidateCoordinatesRejectsHalfPair(): void {
		$this->expectException(ValidationException::class);
		GasStationPolicy::validateCoordinates(30.0, null);
	}
}
