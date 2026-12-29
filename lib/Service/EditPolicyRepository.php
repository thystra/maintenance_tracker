<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class EditPolicyRepository {
	public function __construct(private IDBConnection $db) {
	}

	/** @return array<string, mixed>|null */
	public function findForWorkspace(int $workspaceId): ?array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')
			->from('maint_edit_policy')
			->where($q->expr()->eq('workspace_id', $q->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT)));
		$res = $q->executeQuery();
		try {
			$row = $res->fetchAssociative();
			return is_array($row) ? $row : null;
		} finally {
			$res->closeCursor();
		}
	}

	public function insert(int $workspaceId, string $mode, int $windowDays, int $revision, int $updatedAt): void {
		$q = $this->db->getQueryBuilder();
		$q->insert('maint_edit_policy')->values([
			'workspace_id' => $q->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT),
			'mode' => $q->createNamedParameter($mode, IQueryBuilder::PARAM_STR),
			'window_days' => $q->createNamedParameter($windowDays, IQueryBuilder::PARAM_INT),
			'revision' => $q->createNamedParameter($revision, IQueryBuilder::PARAM_INT),
			'updated_at' => $q->createNamedParameter($updatedAt, IQueryBuilder::PARAM_INT),
		]);
		$q->executeStatement();
	}

	public function updateWithExpectedRevision(int $workspaceId, int $expectedRevision, string $mode, int $windowDays, int $updatedAt): bool {
		$q = $this->db->getQueryBuilder();
		$q->update('maint_edit_policy')
			->set('mode', $q->createNamedParameter($mode, IQueryBuilder::PARAM_STR))
			->set('window_days', $q->createNamedParameter($windowDays, IQueryBuilder::PARAM_INT))
			->set('revision', $q->createNamedParameter($expectedRevision + 1, IQueryBuilder::PARAM_INT))
			->set('updated_at', $q->createNamedParameter($updatedAt, IQueryBuilder::PARAM_INT))
			->where($q->expr()->eq('workspace_id', $q->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('revision', $q->createNamedParameter($expectedRevision, IQueryBuilder::PARAM_INT)));
		return $q->executeStatement() === 1;
	}
}
