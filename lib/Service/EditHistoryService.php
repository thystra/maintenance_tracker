<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Service;

use OCA\MaintenanceTracker\Exception\ValidationException;
use OCA\MaintenanceTracker\Model\WorkspaceContext;
use OCP\AppFramework\Utility\ITimeFactory;

final class EditHistoryService {
	public function __construct(
		private EditHistoryRepository $repository,
		private ITimeFactory $timeFactory,
		private CurrentUser $currentUser,
	) {
	}

	/**
	 * @param array<string, array{old: mixed, new: mixed}> $changes
	 */
	public function record(WorkspaceContext $context, string $entityType, string $entityUuid, array $changes, ?int $editedAt = null): void {
		if ($changes === []) {
			return;
		}
		$type = EditHistoryPolicy::validateEntityType($entityType);
		$uuid = CatalogInput::uuid($entityUuid, 'entityUuid');
		$this->repository->append(
			$context->workspace()->getId(),
			$type,
			$uuid,
			$this->currentUser->uid(),
			$editedAt ?? $this->timeFactory->getTime(),
			EditHistoryPolicy::encodeChanges($changes),
		);
	}

	/** @return list<array<string, mixed>> */
	public function list(WorkspaceContext $context, string $entityType, string $entityUuid, int $limit = 100): array {
		$type = EditHistoryPolicy::validateEntityType($entityType);
		$uuid = CatalogInput::uuid($entityUuid, 'entityUuid');
		if ($limit < 1 || $limit > 200) {
			throw new ValidationException('limit must be between 1 and 200');
		}
		$rows = $this->repository->listForEntity($context->workspace()->getId(), $type, $uuid, $limit);
		return array_map(static function (array $row): array {
			$decoded = json_decode((string)$row['changes_json'], true);
			return [
				'id' => (int)$row['id'],
				'entityType' => (string)$row['entity_type'],
				'entityUuid' => (string)$row['entity_uuid'],
				'editorUid' => (string)$row['editor_uid'],
				'editedAt' => gmdate('Y-m-d\TH:i:s\Z', (int)$row['edited_at']),
				'changes' => is_array($decoded) ? $decoded : [],
			];
		}, $rows);
	}

	/**
	 * @param list<string> $entityUuids
	 * @return array<string, array{lastEditedAt: string, lastEditedBy: string}>
	 */
	public function latestByUuid(int $workspaceId, string $entityType, array $entityUuids): array {
		$raw = $this->repository->latestForEntities($workspaceId, $entityType, $entityUuids);
		$out = [];
		foreach ($raw as $uuid => $entry) {
			$out[$uuid] = [
				'lastEditedAt' => gmdate('Y-m-d\TH:i:s\Z', $entry['editedAt']),
				'lastEditedBy' => $entry['editorUid'],
			];
		}
		return $out;
	}
}
