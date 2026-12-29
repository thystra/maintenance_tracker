<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Service;

use OCA\MaintenanceTracker\Db\Workspace;
use OCA\MaintenanceTracker\Db\WorkspaceMapper;
use OCA\MaintenanceTracker\Db\WorkspaceMember;
use OCA\MaintenanceTracker\Db\WorkspaceMemberMapper;
use OCA\MaintenanceTracker\Exception\AccessDeniedException;
use OCA\MaintenanceTracker\Exception\RevisionConflictException;
use OCA\MaintenanceTracker\Exception\ValidationException;
use OCA\MaintenanceTracker\Model\WorkspaceContext;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;

final class WorkspaceService {
	public function __construct(
		private WorkspaceMapper $workspaceMapper,
		private WorkspaceMemberMapper $memberMapper,
		private UuidGenerator $uuidGenerator,
		private ITimeFactory $timeFactory,
		private UserLifecycleService $userLifecycleService,
		private AuthorizationCatalog $authorization,
		private AuditService $audit,
	) {
	}

	public function getOrCreatePersonal(string $userUid): Workspace {
		return $this->userLifecycleService->runForActiveUser(
			$userUid,
			fn (): Workspace => $this->getOrCreatePersonalUnlocked($userUid),
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function listAccessible(string $userUid): array {
		return $this->userLifecycleService->runForActiveUser(
			$userUid,
			function () use ($userUid): array {
				$this->getOrCreatePersonalUnlocked($userUid);
				$items = [];
				foreach ($this->memberMapper->findForUser($userUid) as $member) {
					try {
						$workspace = $this->workspaceMapper->findById($member->getWorkspaceId());
					} catch (DoesNotExistException) {
						continue;
					}
					$items[] = $workspace->toApi(
						$this->authorization->normalizeRole($member->getRole()),
					);
				}

				usort(
					$items,
					static fn (array $left, array $right): int =>
						[$left['kind'] !== 'personal', $left['name'], $left['uuid']]
						<=> [$right['kind'] !== 'personal', $right['name'], $right['uuid']],
				);

				return $items;
			},
		);
	}

	/**
	 * Create a shared workspace owned by the caller. Members are added later
	 * through MembershipService.
	 *
	 * @return array<string, mixed>
	 */
	public function createShared(string $userUid, mixed $name): array {
		$name = self::validName($name);
		return $this->userLifecycleService->runForActiveUser($userUid, function () use ($userUid, $name): array {
			$now = $this->timeFactory->getTime();
			$workspace = new Workspace();
			$workspace->setUuid($this->uuidGenerator->generate());
			$workspace->setOwnerUid($userUid);
			$workspace->setPersonalOwnerUid(null);
			$workspace->setName($name);
			$workspace->setKind('shared');
			$workspace->setRevision(1);
			$workspace->setCreatedAt($now);
			$workspace->setUpdatedAt($now);
			/** @var Workspace $workspace */
			$workspace = $this->workspaceMapper->insert($workspace);
			$member = new WorkspaceMember();
			$member->setWorkspaceId($workspace->getId());
			$member->setUserUid($userUid);
			$member->setRole('owner');
			$member->setCreatedAt($now);
			$this->memberMapper->insert($member);
			$this->audit->record($workspace->getId(), 'workspace.created', $userUid, $workspace->getUuid(), 1);
			return $workspace->toApi('owner');
		});
	}

	/**
	 * Rename a workspace. Requires the workspace settings capability (owner).
	 *
	 * @return array<string, mixed>
	 */
	public function rename(string $userUid, string $workspaceUuid, int $expectedRevision, mixed $name): array {
		$name = self::validName($name);
		if ($expectedRevision < 1) {
			throw new ValidationException('expectedRevision must be a positive integer');
		}
		return $this->runWithCapability($userUid, $workspaceUuid, AuthorizationCatalog::WORKSPACE_SETTINGS_MANAGE, function (WorkspaceContext $context) use ($userUid, $expectedRevision, $name): array {
			$workspace = $this->workspaceMapper->findById($context->workspace()->getId());
			if ($workspace->getRevision() !== $expectedRevision) {
				throw new RevisionConflictException('The workspace has changed since it was last read');
			}
			$workspace->setName($name);
			$workspace->setRevision($expectedRevision + 1);
			$workspace->setUpdatedAt($this->timeFactory->getTime());
			/** @var Workspace $workspace */
			$workspace = $this->workspaceMapper->update($workspace);
			$this->audit->record($workspace->getId(), 'workspace.renamed', $userUid, $workspace->getUuid(), $workspace->getRevision());
			return $workspace->toApi($context->role());
		});
	}

	private static function validName(mixed $name): string {
		if (!is_string($name)) {
			throw new ValidationException('name must be a string');
		}
		$name = trim($name, " \n\r\t\v\0");
		if ($name === '' || mb_strlen($name) > 120 || preg_match('/[\x00-\x1F\x7F]/u', $name) === 1) {
			throw new ValidationException('name must be 1 to 120 printable characters');
		}
		return $name;
	}

	/**
	 * @template T
	 * @param callable(WorkspaceContext): T $operation
	 * @return T
	 */
	public function runWithCapability(
		string $userUid,
		?string $workspaceUuid,
		string $capability,
		callable $operation,
	): mixed {
		return $this->userLifecycleService->runForActiveUser(
			$userUid,
			fn (): mixed => $this->runAuthorizedUnlocked(
				$userUid,
				$workspaceUuid,
				$capability,
				$operation,
			),
		);
	}

	/**
	 * Run a workspace operation while holding lifecycle locks for the actor and
	 * all explicitly affected users. Membership mutations use this boundary so
	 * account deletion/UID reuse cannot race a grant, role change, or removal.
	 *
	 * @template T
	 * @param list<string> $affectedUserUids
	 * @param callable(WorkspaceContext): T $operation
	 * @return T
	 */
	public function runWithCapabilityForUsers(
		string $userUid,
		array $affectedUserUids,
		?string $workspaceUuid,
		string $capability,
		callable $operation,
	): mixed {
		return $this->userLifecycleService->runForActiveUsers(
			[$userUid, ...$affectedUserUids],
			fn (): mixed => $this->runAuthorizedUnlocked(
				$userUid,
				$workspaceUuid,
				$capability,
				$operation,
			),
		);
	}

	/**
	 * Authorize without keeping a transaction open, for operations that must
	 * call Nextcloud Files or sharing (which must never run inside our
	 * transaction; see UserLifecycleService::afterCommit). Database writes of
	 * such operations go through runLocked().
	 */
	public function authorize(string $userUid, ?string $workspaceUuid, string $capability): WorkspaceContext {
		return $this->userLifecycleService->runForActiveUser(
			$userUid,
			fn (): WorkspaceContext => $this->requireCapabilityUnlocked($userUid, $workspaceUuid, $capability),
		);
	}

	/**
	 * Short database-only transaction under the actor's lifecycle lock and the
	 * workspace write lock. Never call Files or sharing inside $operation.
	 *
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	public function runLocked(string $userUid, WorkspaceContext $context, callable $operation): mixed {
		return $this->userLifecycleService->runForActiveUser($userUid, function () use ($context, $operation): mixed {
			$this->workspaceMapper->serializeWrite($context->workspace()->getId(), $this->uuidGenerator->generate());
			return $operation();
		});
	}

	private function getOrCreatePersonalUnlocked(string $userUid): Workspace {
		try {
			return $this->workspaceMapper->findPersonalByOwner($userUid);
		} catch (DoesNotExistException) {
			// Continue with lazy creation while holding the user-state lock.
		}

		$now = $this->timeFactory->getTime();
		$workspace = new Workspace();
		$workspace->setUuid($this->uuidGenerator->generate());
		$workspace->setOwnerUid($userUid);
		$workspace->setPersonalOwnerUid($userUid);
		$workspace->setName('Personal maintenance');
		$workspace->setKind('personal');
		$workspace->setRevision(1);
		$workspace->setCreatedAt($now);
		$workspace->setUpdatedAt($now);

		/** @var Workspace $inserted */
		$inserted = $this->workspaceMapper->insert($workspace);
		$member = new WorkspaceMember();
		$member->setWorkspaceId($inserted->getId());
		$member->setUserUid($userUid);
		$member->setRole('owner');
		$member->setCreatedAt($now);
		$this->memberMapper->insert($member);

		return $inserted;
	}

	private function runAuthorizedUnlocked(
		string $userUid,
		?string $workspaceUuid,
		string $capability,
		callable $operation,
	): mixed {
		$context = $this->requireCapabilityUnlocked($userUid, $workspaceUuid, $capability);
		if ($this->authorization->isWrite($capability)) {
			$this->workspaceMapper->serializeWrite(
				$context->workspace()->getId(),
				$this->uuidGenerator->generate(),
			);
		}

		return $operation($context);
	}

	private function requireCapabilityUnlocked(
		string $userUid,
		?string $workspaceUuid,
		string $capability,
	): WorkspaceContext {
		// Validate capability identity even before a personal workspace shortcut.
		$this->authorization->isWrite($capability);

		if ($workspaceUuid === null || $workspaceUuid === '') {
			$workspace = $this->getOrCreatePersonalUnlocked($userUid);
			$role = 'owner';
		} else {
			$workspaceUuid = strtolower(trim($workspaceUuid, " \n\r\t\v\0"));
			if (!UuidGenerator::isValid($workspaceUuid)) {
				throw new AccessDeniedException('The workspace is unavailable');
			}
			try {
				$workspace = $this->workspaceMapper->findByUuid($workspaceUuid);
				$member = $this->memberMapper->findByWorkspaceAndUser(
					$workspace->getId(),
					$userUid,
				);
			} catch (DoesNotExistException) {
				throw new AccessDeniedException('The workspace is unavailable');
			}
			$role = $this->authorization->normalizeRole($member->getRole());
		}

		if (!$this->authorization->allows($role, $capability)) {
			throw new AccessDeniedException('The workspace capability does not permit this action');
		}

		return new WorkspaceContext($workspace, $role);
	}
}
