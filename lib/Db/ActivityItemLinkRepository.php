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
 * The single write that may change an activity work item after it was created:
 * linking an ad-hoc item (definition_id IS NULL) to a work definition so it
 * counts as a completion of that task. ActivityItemMapper itself stays
 * append/read-only.
 */
final class ActivityItemLinkRepository {
	public function __construct(private IDBConnection $db) {
	}

	/**
	 * Links an ad-hoc work item to a work definition. Returns false when the item
	 * is missing or already linked to a task.
	 */
	public function linkAdHocToDefinition(int $ws, int $id, int $definitionId, string $definitionUuid, ?int $componentId, ?string $componentUuid, ?string $componentName, string $title, string $kind): bool {
		$q = $this->db->getQueryBuilder();
		$q->update('maint_activity_items')
			->set('definition_id', $q->createNamedParameter($definitionId, IQueryBuilder::PARAM_INT))
			->set('definition_uuid', $q->createNamedParameter($definitionUuid, IQueryBuilder::PARAM_STR))
			->set('component_id', $q->createNamedParameter($componentId, $componentId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
			->set('component_uuid', $q->createNamedParameter($componentUuid, $componentUuid === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
			->set('component_name', $q->createNamedParameter($componentName, $componentName === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
			->set('title', $q->createNamedParameter($title, IQueryBuilder::PARAM_STR))
			->set('kind', $q->createNamedParameter($kind, IQueryBuilder::PARAM_STR))
			->where($q->expr()->eq('workspace_id', $q->createNamedParameter($ws, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->isNull('definition_id'));
		return $q->executeStatement() === 1;
	}
}
