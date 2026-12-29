<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Service;

use OCA\MaintenanceTracker\Exception\ValidationException;

/**
 * Pure domain logic for gas stations: coordinate validation, haversine radius
 * matching, best-effort EXIF GPS extraction, and single-station MPG outlier
 * analysis.
 */
final class GasStationPolicy {
	public const DEFAULT_RADIUS_METERS = 100.0;
	public const MAX_RADIUS_METERS = 50000.0;
	public const OUTLIER_MIN_SEGMENTS = 3;
	public const OUTLIER_THRESHOLD_PERCENT = 10.0;
	private const EARTH_RADIUS_METERS = 6371000.0;

	/** @return array{latitude: ?float, longitude: ?float} */
	public static function validateCoordinates(mixed $latitude, mixed $longitude): array {
		$hasLat = $latitude !== null && $latitude !== '';
		$hasLon = $longitude !== null && $longitude !== '';
		if (!$hasLat && !$hasLon) {
			return ['latitude' => null, 'longitude' => null];
		}
		if (!$hasLat || !$hasLon) {
			throw new ValidationException('Both latitude and longitude are required when setting coordinates');
		}
		if (!is_numeric($latitude) || !is_numeric($longitude)) {
			throw new ValidationException('latitude and longitude must be numbers');
		}
		$lat = (float)$latitude;
		$lon = (float)$longitude;
		if (!is_finite($lat) || !is_finite($lon) || $lat < -90.0 || $lat > 90.0 || $lon < -180.0 || $lon > 180.0) {
			throw new ValidationException('latitude must be between -90 and 90 and longitude between -180 and 180');
		}
		return ['latitude' => round($lat, 7), 'longitude' => round($lon, 7)];
	}

	public static function haversineMeters(float $lat1, float $lon1, float $lat2, float $lon2): float {
		$dLat = deg2rad($lat2 - $lat1);
		$dLon = deg2rad($lon2 - $lon1);
		$a = sin($dLat / 2.0) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * (sin($dLon / 2.0) ** 2);
		$c = 2.0 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
		return self::EARTH_RADIUS_METERS * $c;
	}

	/**
	 * Find the closest station with coordinates within $radiusMeters.
	 *
	 * @param list<array{uuid: string, name: string, latitude: ?float, longitude: ?float}> $stations
	 * @return array{station: array<string, mixed>, distanceMeters: float}|null
	 */
	public static function findNearest(array $stations, float $latitude, float $longitude, float $radiusMeters = self::DEFAULT_RADIUS_METERS): ?array {
		$best = null;
		$bestDistance = null;
		foreach ($stations as $station) {
			$sLat = $station['latitude'] ?? null;
			$sLon = $station['longitude'] ?? null;
			if (!is_numeric($sLat) || !is_numeric($sLon)) {
				continue;
			}
			$dist = self::haversineMeters($latitude, $longitude, (float)$sLat, (float)$sLon);
			if ($dist <= $radiusMeters && ($bestDistance === null || $dist < $bestDistance)) {
				$best = $station;
				$bestDistance = $dist;
			}
		}
		if ($best === null || $bestDistance === null) {
			return null;
		}
		return ['station' => $best, 'distanceMeters' => round($bestDistance, 1)];
	}

	/**
	 * Parse standard EXIF GPS tags into decimal latitude/longitude.
	 *
	 * @param array<string, mixed> $exif
	 * @return array{latitude: float, longitude: float}|null
	 */
	public static function extractExifGpsFromArray(array $exif): ?array {
		$gps = isset($exif['GPS']) && is_array($exif['GPS']) ? $exif['GPS'] : $exif;
		if (
			!isset($gps['GPSLatitude'], $gps['GPSLongitude'])
			|| !is_array($gps['GPSLatitude'])
			|| !is_array($gps['GPSLongitude'])
		) {
			return null;
		}
		$lat = self::dmsToDecimal($gps['GPSLatitude'], (string)($gps['GPSLatitudeRef'] ?? 'N'));
		$lon = self::dmsToDecimal($gps['GPSLongitude'], (string)($gps['GPSLongitudeRef'] ?? 'E'));
		if ($lat === null || $lon === null || $lat < -90.0 || $lat > 90.0 || $lon < -180.0 || $lon > 180.0) {
			return null;
		}
		return ['latitude' => round($lat, 7), 'longitude' => round($lon, 7)];
	}

	/**
	 * Best-effort EXIF GPS extraction from raw image bytes.
	 *
	 * @return array{latitude: float, longitude: float}|null
	 */
	public static function extractExifGpsFromBytes(string $bytes): ?array {
		if ($bytes === '' || !function_exists('exif_read_data')) {
			return null;
		}
		$stream = 'data://image/jpeg;base64,' . base64_encode($bytes);
		$exif = @exif_read_data($stream, 'GPS', false);
		if (!is_array($exif)) {
			return null;
		}
		return self::extractExifGpsFromArray($exif);
	}

	/**
	 * Analyze single-station full-to-full segments and flag stations with 3+
	 * qualifying segments whose MPG differs by >= 10% from the average MPG of
	 * other stations' qualifying segments.
	 *
	 * @param list<array<string, mixed>> $segments output of FuelEconomy::segments()
	 * @param array<string, string> $stationNames stationUuid => name
	 * @return array{stations: list<array<string, mixed>>, outliers: list<array<string, mixed>>}
	 */
	public static function analyzeOutliers(array $segments, array $stationNames, string $economyUnit = 'mpg'): array {
		$byStation = [];
		foreach ($segments as $segment) {
			if (empty($segment['valid'])) {
				continue;
			}
			$stationUuid = $segment['stationUuid'] ?? null;
			if (!is_string($stationUuid) || $stationUuid === '') {
				continue;
			}
			$byStation[$stationUuid][] = $segment;
		}

		$totals = [];
		$allDist = 0;
		$allVol = 0;
		foreach ($byStation as $uuid => $list) {
			$dist = 0;
			$vol = 0;
			foreach ($list as $seg) {
				$dist += (int)$seg['distanceMm'];
				$vol += (int)$seg['volumeUl'];
			}
			$mpg = FuelEconomy::economy($dist, $vol, 'mpg');
			$displayEcon = FuelEconomy::economy($dist, $vol, $economyUnit);
			$totals[$uuid] = [
				'stationUuid' => $uuid,
				'stationName' => $stationNames[$uuid] ?? $uuid,
				'qualifyingSegments' => count($list),
				'distanceMm' => $dist,
				'volumeUl' => $vol,
				'mpg' => $mpg,
				'economy' => $displayEcon,
			];
			$allDist += $dist;
			$allVol += $vol;
		}

		$stationStats = [];
		$outliers = [];
		foreach ($totals as $uuid => $entry) {
			$stationStats[] = [
				'stationUuid' => $entry['stationUuid'],
				'stationName' => $entry['stationName'],
				'qualifyingSegments' => $entry['qualifyingSegments'],
				'mpg' => $entry['mpg'],
				'economy' => $entry['economy'],
			];

			if ($entry['qualifyingSegments'] < self::OUTLIER_MIN_SEGMENTS || $entry['mpg'] === null) {
				continue;
			}
			$otherDist = $allDist - $entry['distanceMm'];
			$otherVol = $allVol - $entry['volumeUl'];
			$otherMpg = FuelEconomy::economy($otherDist, $otherVol, 'mpg');
			if ($otherMpg === null || $otherMpg <= 0.0) {
				continue;
			}
			$otherDisplay = FuelEconomy::economy($otherDist, $otherVol, $economyUnit);
			$diffPercent = (($entry['mpg'] - $otherMpg) / $otherMpg) * 100.0;
			if (abs($diffPercent) >= self::OUTLIER_THRESHOLD_PERCENT) {
				$outliers[] = [
					'stationUuid' => $entry['stationUuid'],
					'stationName' => $entry['stationName'],
					'qualifyingSegments' => $entry['qualifyingSegments'],
					'stationMpg' => $entry['mpg'],
					'otherMpg' => $otherMpg,
					'stationEconomy' => $entry['economy'],
					'otherEconomy' => $otherDisplay,
					'economyUnit' => $economyUnit,
					'percentDiff' => round(abs($diffPercent), 1),
					'direction' => $diffPercent > 0.0 ? 'better' : 'worse',
				];
			}
		}

		usort($stationStats, static fn (array $a, array $b): int => $b['qualifyingSegments'] <=> $a['qualifyingSegments'] ?: strcmp($a['stationName'], $b['stationName']));
		usort($outliers, static fn (array $a, array $b): int => $b['percentDiff'] <=> $a['percentDiff']);

		return ['stations' => $stationStats, 'outliers' => $outliers];
	}

	/** @param array<int|string, mixed> $dms */
	private static function dmsToDecimal(array $dms, string $ref): ?float {
		if (count($dms) < 3) {
			return null;
		}
		$deg = self::rational($dms[0] ?? null);
		$min = self::rational($dms[1] ?? null);
		$sec = self::rational($dms[2] ?? null);
		if ($deg === null || $min === null || $sec === null) {
			return null;
		}
		$decimal = $deg + ($min / 60.0) + ($sec / 3600.0);
		$refUpper = strtoupper(trim($ref, " \n\r\t\v\0"));
		if ($refUpper === 'S' || $refUpper === 'W') {
			$decimal = -$decimal;
		}
		return $decimal;
	}

	private static function rational(mixed $value): ?float {
		if (is_int($value) || is_float($value)) {
			return is_finite((float)$value) ? (float)$value : null;
		}
		if (!is_string($value)) {
			return null;
		}
		$value = trim($value, " \n\r\t\v\0");
		if (str_contains($value, '/')) {
			$parts = explode('/', $value, 2);
			if (!is_numeric($parts[0]) || !is_numeric($parts[1]) || (float)$parts[1] == 0.0) {
				return null;
			}
			return (float)$parts[0] / (float)$parts[1];
		}
		return is_numeric($value) ? (float)$value : null;
	}
}
