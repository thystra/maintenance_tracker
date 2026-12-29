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
 * Append-only repository for field-level entry edit history.
 */
final class EditHistoryRepository {
	public function __construct(private IDBConnection $db) {
	}

	public function append(int $workspaceId, string $entityType, string $entityUuid, string $editorUid, int $editedAt, string $changesJson): int {
		$q = $this->db->getQueryBuilder();
		$q->insert('maint_edit_history')->values([
			'workspace_id' => $q->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT),
			'entity_type' => $q->createNamedParameter($entityType, IQueryBuilder::PARAM_STR),
			'entity_uuid' => $q->createNamedParameter($entityUuid, IQueryBuilder::PARAM_STR),
			'editor_uid' => $q->createNamedParameter($editorUid, IQueryBuilder::PARAM_STR),
			'edited_at' => $q->createNamedParameter($editedAt, IQueryBuilder::PARAM_INT),
			'changes_json' => $q->createNamedParameter($changesJson, IQueryBuilder::PARAM_STR),
		]);
		$q->executeStatement();
		return (int)$q->getLastInsertId();
	}

	/** @return list<array<string, mixed>> */
	public function listForEntity(int $workspaceId, string $entityType, string $entityUuid, int $limit = 100): array {
		$q = $this->db->getQueryBuilder();
		$q->select('*')
			->from('maint_edit_history')
			->where($q->expr()->eq('workspace_id', $q->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('entity_type', $q->createNamedParameter($entityType, IQueryBuilder::PARAM_STR)))
			->andWhere($q->expr()->eq('entity_uuid', $q->createNamedParameter($entityUuid, IQueryBuilder::PARAM_STR)))
			->orderBy('edited_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults(max(1, min(200, $limit)));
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

	/**
	 * Returns the latest edit metadata keyed by entity UUID.
	 *
	 * @param list<string> $entityUuids
	 * @return array<string, array{editedAt: int, editorUid: string}>
	 */
	public function latestForEntities(int $workspaceId, string $entityType, array $entityUuids): array {
		if ($entityUuids === []) {
			return [];
		}
		$q = $this->db->getQueryBuilder();
		$q->select('entity_uuid', 'editor_uid', 'edited_at', 'id')
			->from('maint_edit_history')
			->where($q->expr()->eq('workspace_id', $q->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT)))
			->andWhere($q->expr()->eq('entity_type', $q->createNamedParameter($entityType, IQueryBuilder::PARAM_STR)))
			->andWhere($q->expr()->in('entity_uuid', $q->createNamedParameter($entityUuids, IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('edited_at', 'DESC')
			->addOrderBy('id', 'DESC');
		$res = $q->executeQuery();
		$out = [];
		try {
			while (($row = $res->fetchAssociative()) !== false) {
				$uuid = (string)$row['entity_uuid'];
				if (!isset($out[$uuid])) {
					$out[$uuid] = [
						'editedAt' => (int)$row['edited_at'],
						'editorUid' => (string)$row['editor_uid'],
					];
				}
			}
		} finally {
			$res->closeCursor();
		}
		return $out;
	}
}
