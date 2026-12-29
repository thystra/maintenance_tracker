<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class GasStationRepository {
	public function __construct(private IDBConnection $db) {
	}

	/** @return list<array<string, mixed>> */
	public function listActive(int $workspaceId, ?string $query = null): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')
			->from('maint_gas_stations')
			->where($q->expr()->eq('workspace_id', $q->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->isNull('deleted_at'))
			->orderBy('name', 'ASC');
		if ($query !== null && trim($query, " \n\r\t\v\0") !== '') {
			$needle = '%' . mb_strtolower(trim($query, " \n\r\t\v\0")) . '%';
			$q->andWhere($q->expr()->iLike('name', $q->createNamedParameter($needle, IQueryBuilder::PARAM_STR)));
		}
		$res = $q->executeQuery();
		$out = [];
		try {
			while (($row = $res->fetchAssociative()) !== false) {
				$out[] = $row;
			}
		} finally {
			$res->closeCursor();
		}
		return $out;
	}

	/** @return array<string, mixed>|null */
	public function findByUuid(int $workspaceId, string $uuid, bool $includeDeleted = false): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')
			->from('maint_gas_stations')
			->where($q->expr()->eq('workspace_id', $q->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('uuid', $q->createNamedParameter($uuid, IQueryBuilder::PARAM_STR)));
		if (!$includeDeleted) {
			$q->andWhere($q->expr()->isNull('deleted_at'));
		}
		$res = $q->executeQuery();
		try {
			$row = $res->fetchAssociative();
			return is_array($row) ? $row : null;
		} finally {
			$res->closeCursor();
		}
	}

	/** @return array<string, mixed>|null */
	public function findByNameIgnoreCase(int $workspaceId, string $name): ?array {
		$target = mb_strtolower(trim($name, " \n\r\t\v\0"));
		foreach ($this->listActive($workspaceId) as $row) {
			if (mb_strtolower((string)$row['name']) === $target) {
				return $row;
			}
		}
		return null;
	}

	/** @param array<string, mixed> $values */
	public function insert(array $values): int {
		$q = $this->db->getQueryBuilder();
		$params = [];
		foreach ($values as $col => $val) {
			$type = match (true) {
				$val === null => IQueryBuilder::PARAM_NULL,
				is_int($val) => IQueryBuilder::PARAM_INT,
				default => IQueryBuilder::PARAM_STR,
			};
			$params[$col] = $q->createNamedParameter($val, $type);
		}
		$q->insert('maint_gas_stations')->values($params);
		$q->executeStatement();
		return (int)$q->getLastInsertId();
	}

	/** @param array<string, mixed> $changes */
	public function update(int $workspaceId, int $id, int $expectedRevision, array $changes): bool {
		$q = $this->db->getQueryBuilder();
		$q->update('maint_gas_stations');
		foreach ($changes as $col => $val) {
			$type = match (true) {
				$val === null => IQueryBuilder::PARAM_NULL,
				is_int($val) => IQueryBuilder::PARAM_INT,
				default => IQueryBuilder::PARAM_STR,
			};
			$q->set($col, $q->createNamedParameter($val, $type));
		}
		$q->where($q->expr()->eq('workspace_id', $q->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('revision', $q->createNamedParameter($expectedRevision, IQueryBuilder::PARAM_INT)));
		return $q->executeStatement() === 1;
	}

	/**
	 * Fill count and last fill timestamp per station_id in a workspace.
	 *
	 * @return array<int, array{fillCount: int, lastFilledAt: ?int}>
	 */
	public function fillSummaries(int $workspaceId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('station_id')
			->addSelect($q->func()->count('id', 'fill_count'))
			->addSelect($q->func()->max('filled_at', 'last_filled_at'))
			->from('maint_fuel')
			->where($q->expr()->eq('workspace_id', $q->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->isNotNull('station_id'))
			->andWhere($q->expr()->isNull('deleted_at'))
			->groupBy('station_id');
		$res = $q->executeQuery();
		$out = [];
		try {
			while (($row = $res->fetchAssociative()) !== false) {
				$out[(int)$row['station_id']] = [
					'fillCount' => (int)$row['fill_count'],
					'lastFilledAt' => $row['last_filled_at'] !== null ? (int)$row['last_filled_at'] : null,
				];
			}
		} finally {
			$res->closeCursor();
		}
		return $out;
	}
}
