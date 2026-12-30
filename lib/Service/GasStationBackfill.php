<?php

declare(strict_types=1);

/**
* SPDX-FileCopyrightText: 2026 Alan Johnson
* SPDX-License-Identifier: AGPL-3.0-or-later
*/

namespace OCA\MaintenanceTracker\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
* Links fuel entries that have free-text station names but no station_id to
* the workspace's gas station catalog. Existing links and station text are kept.
*/
final class GasStationBackfill {
	private const TRIM_CHARACTERS = " \n\r\t\v\0";

	public function __construct(private IDBConnection $db) {
	}

	/** @return array{linked: int, created: int} */
	public function run(): array {
		$q = $this->db->getQueryBuilder();
		$q->selectDistinct(['workspace_id', 'station'])
			->from('maint_fuel')
			->where($q->expr()->isNotNull('station'))
			->andWhere($q->expr()->neq('station', $q->createNamedParameter('', IQueryBuilder::PARAM_STR)))
			->andWhere($q->expr()->isNull('station_id'));
		$res = $q->executeQuery();
		$pairs = [];
		try {
			while (($row = $res->fetchAssociative()) !== false) {
				$raw = (string)$row['station'];
				$trimmed = trim($raw, self::TRIM_CHARACTERS);
				if ($trimmed === '') {
					continue;
				}
				$pairs[] = ['workspaceId' => (int)$row['workspace_id'], 'raw' => $raw, 'name' => mb_substr($trimmed, 0, 255)];
			}
		} finally {
			$res->closeCursor();
		}

		if ($pairs === []) {
			return ['linked' => 0, 'created' => 0];
		}

		$now = time();
		$uuids = new UuidGenerator();
		$stationCache = [];
		$linked = 0;
		$created = 0;

		foreach ($pairs as $pair) {
			$wsId = $pair['workspaceId'];
			$name = $pair['name'];
			$key = $wsId . '|' . mb_strtolower($name);

			if (!isset($stationCache[$key])) {
				$lookup = $this->db->getQueryBuilder();
				$lookup->select('id', 'name')
					->from('maint_gas_stations')
					->where($lookup->expr()->eq('workspace_id', $lookup->createNamedParameter($wsId, IQueryBuilder::PARAM_INT)))
					->andWhere($lookup->expr()->isNull('deleted_at'));
				$existingRes = $lookup->executeQuery();
				$foundId = null;
				try {
					while (($er = $existingRes->fetchAssociative()) !== false) {
						$existingName = trim((string)$er['name'], self::TRIM_CHARACTERS);
						if (mb_strtolower($existingName) === mb_strtolower($name)) {
							$foundId = (int)$er['id'];
							break;
						}
					}
				} finally {
					$existingRes->closeCursor();
				}

				if ($foundId === null) {
					$ins = $this->db->getQueryBuilder();
					$ins->insert('maint_gas_stations')->values([
						'workspace_id' => $ins->createNamedParameter($wsId, IQueryBuilder::PARAM_INT),
						'uuid' => $ins->createNamedParameter($uuids->generate(), IQueryBuilder::PARAM_STR),
						'name' => $ins->createNamedParameter($name, IQueryBuilder::PARAM_STR),
						'revision' => $ins->createNamedParameter(1, IQueryBuilder::PARAM_INT),
						'created_at' => $ins->createNamedParameter($now, IQueryBuilder::PARAM_INT),
						'updated_at' => $ins->createNamedParameter($now, IQueryBuilder::PARAM_INT),
					]);
					$ins->executeStatement();
					$foundId = (int)$ins->getLastInsertId();
					$created++;
				}
				$stationCache[$key] = $foundId;
			}

			$upd = $this->db->getQueryBuilder();
			$upd->update('maint_fuel')
				->set('station_id', $upd->createNamedParameter($stationCache[$key], IQueryBuilder::PARAM_INT))
				->where($upd->expr()->eq('workspace_id', $upd->createNamedParameter($wsId, IQueryBuilder::PARAM_INT)))
				->andWhere($upd->expr()->eq('station', $upd->createNamedParameter($pair['raw'], IQueryBuilder::PARAM_STR)))
				->andWhere($upd->expr()->isNull('station_id'));
			$linked += $upd->executeStatement();
		}

		return ['linked' => $linked, 'created' => $created];
	}
}
