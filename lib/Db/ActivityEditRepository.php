<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Isolated write repository for authorized, policy-checked, audited full edits
 * of an activity's meter snapshots and parts-used rows. Keeps ActivityMeterMapper
 * and ActivityPartRepository append/read-only for the standard creation path.
 */
final class ActivityEditRepository {
	public function __construct(private IDBConnection $db) {
	}

	/** @param list<ActivityMeter> $snapshots */
	public function replaceMeters(int $workspaceId, int $activityId, array $snapshots): void {
		$del = $this->db->getQueryBuilder();
		$del->delete('maint_activity_meters')
			->where($del->expr()->eq('workspace_id', $del->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($del->expr()->eq('activity_id', $del->createNamedParameter($activityId, IQueryBuilder::PARAM_INT)));
		$del->executeStatement();

		foreach ($snapshots as $r) {
			$q = $this->db->getQueryBuilder();
			$q->insert('maint_activity_meters')->values([
				'workspace_id' => $q->createNamedParameter($r->getWorkspaceId(), IQueryBuilder::PARAM_INT),
				'activity_id' => $q->createNamedParameter($r->getActivityId(), IQueryBuilder::PARAM_INT),
				'uuid' => $q->createNamedParameter($r->getUuid(), IQueryBuilder::PARAM_STR),
				'position' => $q->createNamedParameter($r->getPosition(), IQueryBuilder::PARAM_INT),
				'meter_id' => $q->createNamedParameter($r->getMeterId(), IQueryBuilder::PARAM_INT),
				'meter_uuid' => $q->createNamedParameter($r->getMeterUuid(), IQueryBuilder::PARAM_STR),
				'meter_name' => $q->createNamedParameter($r->getMeterName(), IQueryBuilder::PARAM_STR),
				'reading_id' => $q->createNamedParameter($r->getReadingId(), IQueryBuilder::PARAM_INT),
				'reading_uuid' => $q->createNamedParameter($r->getReadingUuid(), IQueryBuilder::PARAM_STR),
				'observed_at' => $q->createNamedParameter($r->getObservedAt(), IQueryBuilder::PARAM_INT),
				'canonical_value' => $q->createNamedParameter($r->getCanonicalValue(), IQueryBuilder::PARAM_INT),
				'original_value' => $q->createNamedParameter($r->getOriginalValue(), IQueryBuilder::PARAM_STR),
				'original_unit' => $q->createNamedParameter($r->getOriginalUnit(), IQueryBuilder::PARAM_STR),
			]);
			$q->executeStatement();
			$r->setId($q->getLastInsertId());
		}
	}

	/** @param list<array<string, mixed>> $rows */
	public function replaceParts(int $workspaceId, int $activityId, array $rows): void {
		$del = $this->db->getQueryBuilder();
		$del->delete('maint_activity_parts')
			->where($del->expr()->eq('workspace_id', $del->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($del->expr()->eq('activity_id', $del->createNamedParameter($activityId, IQueryBuilder::PARAM_INT)));
		$del->executeStatement();

		foreach ($rows as $row) {
			$q = $this->db->getQueryBuilder();
			$q->insert('maint_activity_parts')->values([
				'workspace_id' => $q->createNamedParameter($row['workspace_id'], IQueryBuilder::PARAM_INT),
				'activity_id' => $q->createNamedParameter($row['activity_id'], IQueryBuilder::PARAM_INT),
				'uuid' => $q->createNamedParameter($row['uuid'], IQueryBuilder::PARAM_STR),
				'position' => $q->createNamedParameter($row['position'], IQueryBuilder::PARAM_INT),
				'part_id' => $q->createNamedParameter($row['part_id'], IQueryBuilder::PARAM_INT),
				'part_uuid' => $q->createNamedParameter($row['part_uuid'], IQueryBuilder::PARAM_STR),
				'manufacturer' => $q->createNamedParameter($row['manufacturer'], IQueryBuilder::PARAM_STR),
				'part_number' => $q->createNamedParameter($row['part_number'], IQueryBuilder::PARAM_STR),
				'description' => $q->createNamedParameter($row['description'], IQueryBuilder::PARAM_STR),
				'quantity_milli' => $q->createNamedParameter($row['quantity_milli'], IQueryBuilder::PARAM_INT),
				'quantity_unit' => $q->createNamedParameter($row['quantity_unit'], IQueryBuilder::PARAM_STR),
				'vendor_id' => $q->createNamedParameter($row['vendor_id'], $row['vendor_id'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
				'vendor_uuid' => $q->createNamedParameter($row['vendor_uuid'], $row['vendor_uuid'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
				'vendor_name' => $q->createNamedParameter($row['vendor_name'], $row['vendor_name'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
				'notes' => $q->createNamedParameter($row['notes'], $row['notes'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR),
			]);
			$q->executeStatement();
		}
	}
}
