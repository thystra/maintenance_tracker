<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Workspace-level old-entry editing policy and append-only field-level edit
 * history for maintenance activities, fuel tickets, and cost entries.
 */
#[CreateTable(table: 'maint_edit_policy', description: 'Per-workspace policy governing edits to historical log entries')]
#[CreateTable(table: 'maint_edit_history', description: 'Append-only audit trail of field-level edits to log entries')]
final class Version1240Date20261228100000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		if (!$schema->hasTable('maint_edit_policy')) {
			$policy = $schema->createTable('maint_edit_policy');
			$policy->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$policy->addColumn('workspace_id', Types::BIGINT, ['notnull' => true]);
			$policy->addColumn('mode', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'always']);
			$policy->addColumn('window_days', Types::INTEGER, ['notnull' => true, 'default' => 30]);
			$policy->addColumn('revision', Types::INTEGER, ['notnull' => true, 'default' => 1]);
			$policy->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
			$policy->setPrimaryKey(['id']);
			$policy->addUniqueIndex(['workspace_id'], 'maint_editpol_ws_uq');
			$changed = true;
		}

		if (!$schema->hasTable('maint_edit_history')) {
			$history = $schema->createTable('maint_edit_history');
			$history->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$history->addColumn('workspace_id', Types::BIGINT, ['notnull' => true]);
			$history->addColumn('entity_type', Types::STRING, ['notnull' => true, 'length' => 32]);
			$history->addColumn('entity_uuid', Types::STRING, ['notnull' => true, 'length' => 36]);
			$history->addColumn('editor_uid', Types::STRING, ['notnull' => true, 'length' => 255]);
			$history->addColumn('edited_at', Types::BIGINT, ['notnull' => true]);
			$history->addColumn('changes_json', Types::TEXT, ['notnull' => true, 'length' => 16384]);
			$history->setPrimaryKey(['id']);
			$history->addIndex(['workspace_id', 'entity_type', 'entity_uuid', 'edited_at'], 'maint_edithist_ent_idx');
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
