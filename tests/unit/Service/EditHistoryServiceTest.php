<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Tests\unit\Service;

use OCA\MaintenanceTracker\Db\Workspace;
use OCA\MaintenanceTracker\Exception\AccessDeniedException;
use OCA\MaintenanceTracker\Model\WorkspaceContext;
use OCA\MaintenanceTracker\Service\CurrentUser;
use OCA\MaintenanceTracker\Service\EditHistoryRepository;
use OCA\MaintenanceTracker\Service\EditHistoryService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

final class EditHistoryServiceTest extends TestCase {
	/** @var list<array<string, mixed>> */
	private array $rows = [];
	private ?string $uid = 'collab_test';

	private function service(): EditHistoryService {
		$rows = &$this->rows;
		$repository = $this->createMock(EditHistoryRepository::class);
		$repository->method('append')->willReturnCallback(static function (int $workspaceId, string $entityType, string $entityUuid, string $editorUid, int $editedAt, string $changesJson) use (&$rows): int {
			$rows[] = [
				'id' => count($rows) + 1,
				'workspace_id' => $workspaceId,
				'entity_type' => $entityType,
				'entity_uuid' => $entityUuid,
				'editor_uid' => $editorUid,
				'edited_at' => $editedAt,
				'changes_json' => $changesJson,
			];
			return count($rows);
		});
		$repository->method('listForEntity')->willReturnCallback(static function (int $workspaceId, string $entityType, string $entityUuid) use (&$rows): array {
			return array_reverse(array_values(array_filter($rows, static fn (array $r): bool => $r['workspace_id'] === $workspaceId && $r['entity_type'] === $entityType && $r['entity_uuid'] === $entityUuid)));
		});
		$repository->method('latestForEntities')->willReturnCallback(static function (int $workspaceId, string $entityType, array $entityUuids) use (&$rows): array {
			$latest = [];
			foreach ($rows as $r) {
				if ($r['workspace_id'] === $workspaceId && $r['entity_type'] === $entityType && in_array($r['entity_uuid'], $entityUuids, true)) {
					$latest[$r['entity_uuid']] = ['editedAt' => $r['edited_at'], 'editorUid' => $r['editor_uid']];
				}
			}
			return $latest;
		});

		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(function (): ?IUser {
			if ($this->uid === null) {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($this->uid);
			return $user;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1767225600);

		return new EditHistoryService($repository, $time, new CurrentUser($session));
	}

	private function context(): WorkspaceContext {
		$workspace = new Workspace();
		$workspace->setId(7);
		// The shared workspace owner differs from the collaborator making the edit.
		$workspace->setOwnerUid('workspace_owner');
		return new WorkspaceContext($workspace, 'manager');
	}

	public function testRecordsTheAuthenticatedCollaboratorAndListsHistory(): void {
		$service = $this->service();
		$context = $this->context();
		$uuid = 'e1111111-1111-4111-8111-111111111111';
		$changes = ['summary' => ['old' => 'Repair', 'new' => 'Manager reviewed repair']];

		foreach (['activity', 'fuel', 'cost'] as $type) {
			$service->record($context, $type, $uuid, $changes);
		}
		$service->record($context, 'fuel', $uuid, ['notes' => ['old' => null, 'new' => "Line 1\nLine 2"]], 1767225700);

		self::assertCount(4, $this->rows);
		self::assertSame([
			'id' => 1,
			'workspace_id' => 7,
			'entity_type' => 'activity',
			'entity_uuid' => $uuid,
			'editor_uid' => 'collab_test',
			'edited_at' => 1767225600,
			'changes_json' => json_encode($changes),
		], $this->rows[0]);
		self::assertSame('fuel', $this->rows[1]['entity_type']);
		self::assertSame('cost', $this->rows[2]['entity_type']);
		self::assertSame(1767225700, $this->rows[3]['edited_at']);

		$list = $service->list($context, 'fuel', $uuid);
		self::assertSame('collab_test', $list[0]['editorUid']);
		self::assertSame('2026-01-01T00:01:40Z', $list[0]['editedAt']);
		self::assertSame(['notes' => ['old' => null, 'new' => "Line 1\nLine 2"]], $list[0]['changes']);
		self::assertSame('collab_test', $service->latestByUuid(7, 'fuel', [$uuid])[$uuid]['lastEditedBy']);
	}

	public function testEmptyChangesDoNotWriteHistory(): void {
		$this->service()->record($this->context(), 'activity', 'e1111111-1111-4111-8111-111111111111', []);
		self::assertSame([], $this->rows);
	}

	public function testRecordingRequiresAnAuthenticatedUser(): void {
		$this->uid = null;
		$service = $this->service();
		try {
			$service->record($this->context(), 'activity', 'e1111111-1111-4111-8111-111111111111', ['notes' => ['old' => null, 'new' => 'x']]);
			self::fail('Expected recording without a user to fail');
		} catch (AccessDeniedException) {
			self::assertSame([], $this->rows);
		}
	}
}
