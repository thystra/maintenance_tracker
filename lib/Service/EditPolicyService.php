<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Service;

use OCA\MaintenanceTracker\Exception\RevisionConflictException;
use OCA\MaintenanceTracker\Exception\ValidationException;
use OCA\MaintenanceTracker\Model\WorkspaceContext;
use OCP\AppFramework\Utility\ITimeFactory;

final class EditPolicyService {
	public function __construct(
		private EditPolicyRepository $repository,
		private AuditService $audit,
		private ChangeJournal $journal,
		private ITimeFactory $timeFactory,
	) {
	}

	/** @return array{mode: string, windowDays: int, revision: int, source: string} */
	public function get(WorkspaceContext $context): array {
		$row = $this->repository->findForWorkspace($context->workspace()->getId());
		if ($row === null) {
			return [
				'mode' => EditHistoryPolicy::DEFAULT_MODE,
				'windowDays' => EditHistoryPolicy::DEFAULT_WINDOW_DAYS,
				'revision' => 0,
				'source' => 'default',
			];
		}
		return [
			'mode' => (string)$row['mode'],
			'windowDays' => (int)$row['window_days'],
			'revision' => (int)$row['revision'],
			'source' => 'workspace',
		];
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array{mode: string, windowDays: int, revision: int, source: string}
	 */
	public function update(WorkspaceContext $context, int $expectedRevision, array $input): array {
		if ($expectedRevision < 0) {
			throw new ValidationException('expectedRevision cannot be negative');
		}
		$workspaceId = $context->workspace()->getId();
		$existing = $this->repository->findForWorkspace($workspaceId);
		$now = $this->timeFactory->getTime();

		if ($existing === null) {
			if ($expectedRevision !== 0) {
				throw new RevisionConflictException('The edit policy has changed since it was last read');
			}
			$validated = EditHistoryPolicy::validate($input);
			$this->repository->insert($workspaceId, $validated['mode'], $validated['windowDays'], 1, $now);
			$revision = 1;
		} else {
			if ($expectedRevision === 0 || (int)$existing['revision'] !== $expectedRevision) {
				throw new RevisionConflictException('The edit policy has changed since it was last read');
			}
			$validated = EditHistoryPolicy::validate($input, (string)$existing['mode'], (int)$existing['window_days']);
			if (!$this->repository->updateWithExpectedRevision($workspaceId, $expectedRevision, $validated['mode'], $validated['windowDays'], $now)) {
				throw new RevisionConflictException('The edit policy has changed since it was last read');
			}
			$revision = $expectedRevision + 1;
		}

		$this->journal->record($workspaceId, 'edit_policy', $context->workspace()->getUuid(), 'upsert', $revision, $now);
		$this->audit->record($context, 'edit_policy.updated', $context->workspace()->getUuid(), [
			'mode' => $validated['mode'],
			'windowDays' => $validated['windowDays'],
		]);

		return [
			'mode' => $validated['mode'],
			'windowDays' => $validated['windowDays'],
			'revision' => $revision,
			'source' => 'workspace',
		];
	}

	public function assertFactsEditable(WorkspaceContext $context, int $createdAt, ?int $now = null): void {
		$policy = $this->get($context);
		EditHistoryPolicy::assertFactsEditable(
			$policy['mode'],
			$policy['windowDays'],
			$createdAt,
			$now ?? $this->timeFactory->getTime(),
		);
	}
}
