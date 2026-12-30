<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Migration;

use Closure;
use OCA\MaintenanceTracker\Service\GasStationBackfill;
use OCP\DB\ISchemaWrapper;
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
		$result = (new GasStationBackfill($this->db))->run();
		$output->info(sprintf(
			'Maintenance Tracker gas station backfill: linked %d fuel entries, created %d gas stations.',
			$result['linked'],
			$result['created'],
		));
	}
}
