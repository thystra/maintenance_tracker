<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Migration;

use Closure;
use OCA\MaintenanceTracker\Service\UuidGenerator;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Gas stations catalog separate from Vendors, plus nullable maint_fuel.station_id.
 * Migrates distinct existing maint_fuel.station text per workspace into
 * placeholder station rows and populates station_id while keeping station text.
 */
#[CreateTable(table: 'maint_gas_stations', description: 'Gas stations per workspace with optional address, phone, GPS coordinates, and notes')]
#[AddColumn(table: 'maint_fuel', name: 'station_id', type: ColumnType::BIGINT, description: 'Optional foreign key to maint_gas_stations.id')]
final class Version1250Date20261228110000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		if (!$schema->hasTable('maint_gas_stations')) {
			$stations = $schema->createTable('maint_gas_stations');
			$stations->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$stations->addColumn('workspace_id', Types::BIGINT, ['notnull' => true]);
			$stations->addColumn('uuid', Types::STRING, ['notnull' => true, 'length' => 36]);
			$stations->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$stations->addColumn('address', Types::STRING, ['notnull' => false, 'length' => 500, 'default' => null]);
			$stations->addColumn('phone', Types::STRING, ['notnull' => false, 'length' => 64, 'default' => null]);
			$stations->addColumn('latitude', Types::FLOAT, ['notnull' => false, 'default' => null]);
			$stations->addColumn('longitude', Types::FLOAT, ['notnull' => false, 'default' => null]);
			$stations->addColumn('notes', Types::TEXT, ['notnull' => false, 'length' => 4000, 'default' => null]);
			$stations->addColumn('revision', Types::INTEGER, ['notnull' => true, 'default' => 1]);
			$stations->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$stations->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
			$stations->addColumn('deleted_at', Types::BIGINT, ['notnull' => false, 'default' => null]);
			$stations->setPrimaryKey(['id']);
			$stations->addUniqueIndex(['workspace_id', 'uuid'], 'maint_gstat_ws_uuid_uq');
			$stations->addIndex(['workspace_id', 'name'], 'maint_gstat_ws_name_idx');
			$changed = true;
		}

		if ($schema->hasTable('maint_fuel')) {
			$fuel = $schema->getTable('maint_fuel');
			if (!$fuel->hasColumn('station_id')) {
				$fuel->addColumn('station_id', Types::BIGINT, ['notnull' => false, 'default' => null]);
				$fuel->addIndex(['workspace_id', 'station_id'], 'maint_fuel_stat_idx');
				$changed = true;
			}
		}

		return $changed ? $schema : null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$q = $this->db->getQueryBuilder();
		$q->selectDistinct('workspace_id', 'station')
			->from('maint_fuel')
			->where($q->expr()->isNotNull('station'))
			->andWhere($q->expr()->neq('station', $q->createNamedParameter('', IQueryBuilder::PARAM_STR)))
			->andWhere($q->expr()->isNull('station_id'));
		$res = $q->executeQuery();
		$pairs = [];
		try {
			while (($row = $res->fetchAssociative()) !== false) {
				$raw = (string)$row['station'];
				$trimmed = trim($raw, " \n\r\t\v\0");
				if ($trimmed === '') {
					continue;
				}
				$pairs[] = ['workspaceId' => (int)$row['workspace_id'], 'raw' => $raw, 'name' => mb_substr($trimmed, 0, 255)];
			}
		} finally {
			$res->closeCursor();
		}

		if ($pairs === []) {
			return;
		}

		$now = time();
		$uuids = new UuidGenerator();
		$stationCache = [];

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
						if (mb_strtolower((string)$er['name']) === mb_strtolower($name)) {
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
				}
				$stationCache[$key] = $foundId;
			}

			$upd = $this->db->getQueryBuilder();
			$upd->update('maint_fuel')
				->set('station_id', $upd->createNamedParameter($stationCache[$key], IQueryBuilder::PARAM_INT))
				->where($upd->expr()->eq('workspace_id', $upd->createNamedParameter($wsId, IQueryBuilder::PARAM_INT)))
				->andWhere($upd->expr()->eq('station', $upd->createNamedParameter($pair['raw'], IQueryBuilder::PARAM_STR)))
				->andWhere($upd->expr()->isNull('station_id'));
			$upd->executeStatement();
		}
	}
}
