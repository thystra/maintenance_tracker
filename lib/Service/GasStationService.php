<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Service;

use OCA\MaintenanceTracker\Exception\NotFoundException;
use OCA\MaintenanceTracker\Exception\RevisionConflictException;
use OCA\MaintenanceTracker\Exception\ValidationException;
use OCA\MaintenanceTracker\Model\WorkspaceContext;
use OCP\AppFramework\Utility\ITimeFactory;

final class GasStationService {
	private const CREATE_FIELDS = ['uuid', 'name', 'address', 'phone', 'latitude', 'longitude', 'notes'];
	private const UPDATE_FIELDS = ['name', 'address', 'phone', 'latitude', 'longitude', 'notes'];

	public function __construct(
		private GasStationRepository $repository,
		private UuidGenerator $uuids,
		private AuditService $audit,
		private ChangeJournal $journal,
		private ITimeFactory $timeFactory,
	) {
	}

	/** @return list<array<string, mixed>> */
	public function list(WorkspaceContext $context, ?string $query = null): array {
		$wsId = $context->workspace()->getId();
		$rows = $this->repository->listActive($wsId, $query);
		$summaries = $this->repository->fillSummaries($wsId);
		return array_map(fn (array $row): array => $this->toApi($row, $summaries[(int)$row['id']] ?? null), $rows);
	}

	/** @return array<string, mixed> */
	public function show(WorkspaceContext $context, string $uuid): array {
		$wsId = $context->workspace()->getId();
		$row = $this->findRow($wsId, $uuid);
		$summaries = $this->repository->fillSummaries($wsId);
		return $this->toApi($row, $summaries[(int)$row['id']] ?? null);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public function create(WorkspaceContext $context, array $input): array {
		CatalogInput::known($input, self::CREATE_FIELDS, 'gas station');
		if (!array_key_exists('name', $input)) {
			throw new ValidationException('name is required');
		}
		$wsId = $context->workspace()->getId();
		$uuid = array_key_exists('uuid', $input) ? CatalogInput::uuid($input['uuid'], 'uuid') : $this->uuids->generate();
		$existing = $this->repository->findByUuid($wsId, $uuid, true);
		if ($existing !== null) {
			return $this->toApi($existing, null);
		}
		$name = CatalogInput::text($input['name'], 'name', 255);
		$address = CatalogInput::optionalText($input['address'] ?? null, 'address', 500, true);
		$phone = CatalogInput::optionalText($input['phone'] ?? null, 'phone', 64);
		$coords = GasStationPolicy::validateCoordinates($input['latitude'] ?? null, $input['longitude'] ?? null);
		$notes = CatalogInput::optionalText($input['notes'] ?? null, 'notes', 4000, true);
		$now = $this->timeFactory->getTime();
		$this->repository->insert([
			'workspace_id' => $wsId,
			'uuid' => $uuid,
			'name' => $name,
			'address' => $address,
			'phone' => $phone,
			'latitude' => $coords['latitude'],
			'longitude' => $coords['longitude'],
			'notes' => $notes,
			'revision' => 1,
			'created_at' => $now,
			'updated_at' => $now,
		]);
		$this->journal->record($wsId, 'gas_station', $uuid, 'upsert', 1, $now);
		$this->audit->record($context, 'gas_station.created', $uuid);
		return $this->toApi($this->findRow($wsId, $uuid), ['fillCount' => 0, 'lastFilledAt' => null]);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public function update(WorkspaceContext $context, string $uuid, int $expectedRevision, array $input): array {
		if ($expectedRevision < 1) {
			throw new ValidationException('expectedRevision must be positive');
		}
		CatalogInput::known($input, self::UPDATE_FIELDS, 'gas station update');
		$wsId = $context->workspace()->getId();
		$row = $this->findRow($wsId, $uuid);
		if ((int)$row['revision'] !== $expectedRevision) {
			throw new RevisionConflictException('The gas station has changed since it was last read');
		}
		$changes = [];
		if (array_key_exists('name', $input)) {
			$changes['name'] = CatalogInput::text($input['name'], 'name', 255);
		}
		if (array_key_exists('address', $input)) {
			$changes['address'] = CatalogInput::optionalText($input['address'], 'address', 500, true);
		}
		if (array_key_exists('phone', $input)) {
			$changes['phone'] = CatalogInput::optionalText($input['phone'], 'phone', 64);
		}
		if (array_key_exists('notes', $input)) {
			$changes['notes'] = CatalogInput::optionalText($input['notes'], 'notes', 4000, true);
		}
		if (array_key_exists('latitude', $input) || array_key_exists('longitude', $input)) {
			$lat = array_key_exists('latitude', $input) ? $input['latitude'] : $row['latitude'];
			$lon = array_key_exists('longitude', $input) ? $input['longitude'] : $row['longitude'];
			$coords = GasStationPolicy::validateCoordinates($lat, $lon);
			$changes['latitude'] = $coords['latitude'];
			$changes['longitude'] = $coords['longitude'];
		}
		$now = $this->timeFactory->getTime();
		$changes['revision'] = $expectedRevision + 1;
		$changes['updated_at'] = $now;
		if (!$this->repository->update($wsId, (int)$row['id'], $expectedRevision, $changes)) {
			throw new RevisionConflictException('The gas station has changed since it was last read');
		}
		$this->journal->record($wsId, 'gas_station', (string)$row['uuid'], 'upsert', $expectedRevision + 1, $now);
		$this->audit->record($context, 'gas_station.updated', (string)$row['uuid']);
		return $this->show($context, (string)$row['uuid']);
	}

	/** @return array<string, mixed> */
	public function archive(WorkspaceContext $context, string $uuid, int $expectedRevision): array {
		if ($expectedRevision < 1) {
			throw new ValidationException('expectedRevision must be positive');
		}
		$wsId = $context->workspace()->getId();
		$row = $this->findRow($wsId, $uuid);
		if ((int)$row['revision'] !== $expectedRevision) {
			throw new RevisionConflictException('The gas station has changed since it was last read');
		}
		$now = $this->timeFactory->getTime();
		if (!$this->repository->update($wsId, (int)$row['id'], $expectedRevision, [
			'deleted_at' => $now,
			'revision' => $expectedRevision + 1,
			'updated_at' => $now,
		])) {
			throw new RevisionConflictException('The gas station has changed since it was last read');
		}
		$this->journal->record($wsId, 'gas_station', (string)$row['uuid'], 'delete', $expectedRevision + 1, $now);
		$this->audit->record($context, 'gas_station.archived', (string)$row['uuid']);
		return $this->toApi($this->findRow($wsId, (string)$row['uuid'], true), null);
	}

	/** @return array{station: ?array<string, mixed>, distanceMeters: ?float} */
	public function nearest(WorkspaceContext $context, float $latitude, float $longitude, float $radiusMeters = GasStationPolicy::DEFAULT_RADIUS_METERS): array {
		GasStationPolicy::validateCoordinates($latitude, $longitude);
		if (!is_finite($radiusMeters) || $radiusMeters <= 0.0 || $radiusMeters > GasStationPolicy::MAX_RADIUS_METERS) {
			throw new ValidationException('radiusMeters must be between 1 and 50000');
		}
		$all = $this->list($context);
		$match = GasStationPolicy::findNearest($all, $latitude, $longitude, $radiusMeters);
		if ($match === null) {
			return ['station' => null, 'distanceMeters' => null];
		}
		return ['station' => $match['station'], 'distanceMeters' => $match['distanceMeters']];
	}

	/**
	 * Resolve a station by UUID or find/create a placeholder by name for fuel logging.
	 *
	 * @return array{id: int, uuid: string, name: string}|null
	 */
	public function resolveForFuel(WorkspaceContext $context, ?string $stationUuid, ?string $stationName, ?float $latitude = null, ?float $longitude = null): ?array {
		$wsId = $context->workspace()->getId();
		if ($stationUuid !== null && trim($stationUuid) !== '') {
			$row = $this->findRow($wsId, $stationUuid);
			return ['id' => (int)$row['id'], 'uuid' => (string)$row['uuid'], 'name' => (string)$row['name']];
		}
		if ($stationName === null || trim($stationName) === '') {
			return null;
		}
		$clean = CatalogInput::text($stationName, 'station', 255);
		$existing = $this->repository->findByNameIgnoreCase($wsId, $clean);
		if ($existing !== null) {
			return ['id' => (int)$existing['id'], 'uuid' => (string)$existing['uuid'], 'name' => (string)$existing['name']];
		}
		$coords = GasStationPolicy::validateCoordinates($latitude, $longitude);
		$now = $this->timeFactory->getTime();
		$uuid = $this->uuids->generate();
		$id = $this->repository->insert([
			'workspace_id' => $wsId,
			'uuid' => $uuid,
			'name' => $clean,
			'latitude' => $coords['latitude'],
			'longitude' => $coords['longitude'],
			'revision' => 1,
			'created_at' => $now,
			'updated_at' => $now,
		]);
		$this->journal->record($wsId, 'gas_station', $uuid, 'upsert', 1, $now);
		$this->audit->record($context, 'gas_station.created', $uuid);
		return ['id' => $id, 'uuid' => $uuid, 'name' => $clean];
	}

	/** @return array<string, mixed> */
	private function findRow(int $workspaceId, string $uuid, bool $includeDeleted = false): array {
		$row = $this->repository->findByUuid($workspaceId, CatalogInput::uuid($uuid, 'stationUuid'), $includeDeleted);
		if ($row === null) {
			throw new NotFoundException('Gas station not found');
		}
		return $row;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array{fillCount: int, lastFilledAt: ?int}|null $summary
	 * @return array<string, mixed>
	 */
	private function toApi(array $row, ?array $summary): array {
		return [
			'uuid' => (string)$row['uuid'],
			'name' => (string)$row['name'],
			'address' => $row['address'] !== null ? (string)$row['address'] : null,
			'phone' => $row['phone'] !== null ? (string)$row['phone'] : null,
			'latitude' => $row['latitude'] !== null ? (float)$row['latitude'] : null,
			'longitude' => $row['longitude'] !== null ? (float)$row['longitude'] : null,
			'notes' => $row['notes'] !== null ? (string)$row['notes'] : null,
			'revision' => (int)$row['revision'],
			'createdAt' => gmdate('Y-m-d\TH:i:s\Z', (int)$row['created_at']),
			'updatedAt' => gmdate('Y-m-d\TH:i:s\Z', (int)$row['updated_at']),
			'deletedAt' => $row['deleted_at'] !== null ? gmdate('Y-m-d\TH:i:s\Z', (int)$row['deleted_at']) : null,
			'fillCount' => $summary['fillCount'] ?? 0,
			'lastFilledAt' => ($summary['lastFilledAt'] ?? null) !== null ? gmdate('Y-m-d\TH:i:s\Z', (int)$summary['lastFilledAt']) : null,
		];
	}
}
