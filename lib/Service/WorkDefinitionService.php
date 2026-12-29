<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Service;

use OCA\MaintenanceTracker\Db\ActivityItem;
use OCA\MaintenanceTracker\Db\ActivityItemLinkRepository;
use OCA\MaintenanceTracker\Db\ActivityItemMapper;
use OCA\MaintenanceTracker\Db\ActivityMapper;
use OCA\MaintenanceTracker\Db\Component;
use OCA\MaintenanceTracker\Db\Meter;
use OCA\MaintenanceTracker\Db\WorkDefinition;
use OCA\MaintenanceTracker\Db\WorkDefinitionMapper;
use OCA\MaintenanceTracker\Db\WorkGroup;
use OCA\MaintenanceTracker\Db\WorkScheduleRule;
use OCA\MaintenanceTracker\Db\WorkScheduleRuleMapper;
use OCA\MaintenanceTracker\Exception\NotFoundException;
use OCA\MaintenanceTracker\Exception\RevisionConflictException;
use OCA\MaintenanceTracker\Exception\ValidationException;
use OCA\MaintenanceTracker\Model\WorkspaceContext;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DatabaseException;

final class WorkDefinitionService {
	public function __construct(
		private AssetService $assets,
		private ComponentService $components,
		private WorkGroupService $groups,
		private MeterService $meters,
		private MeterValueConverter $values,
		private WorkDefinitionMapper $mapper,
		private WorkScheduleRuleMapper $rules,
		private WorkSchedulePolicy $schedulePolicy,
		private UuidGenerator $uuidGenerator,
		private ChangeJournal $journal,
		private ITimeFactory $timeFactory,
		private ActivityMapper $activities,
		private ActivityItemMapper $activityItems,
		private ActivityItemLinkRepository $activityItemLinks,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function list(WorkspaceContext $context, string $assetUuid, ?bool $scheduled = null): array {
		$asset = $this->assets->find($context, $assetUuid);
		return array_map(
			fn (WorkDefinition $definition): array => $this->toApi($context, $definition),
			$this->mapper->findForAsset($context->workspace()->getId(), $asset->getId(), false, $scheduled),
		);
	}

	/** @return array<string,mixed> */
	public function show(WorkspaceContext $context, string $uuid): array {
		return $this->toApi($context, $this->find($context, $uuid));
	}

	public function find(WorkspaceContext $context, string $uuid, bool $includeDeleted = false): WorkDefinition {
		$uuid = $this->uuid($uuid, 'uuid');
		try {
			return $this->mapper->findByUuid($context->workspace()->getId(), $uuid, $includeDeleted);
		} catch (DoesNotExistException) {
			throw new NotFoundException('Work definition not found');
		}
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	public function create(WorkspaceContext $context, string $assetUuid, array $input): array {
		$this->assertKnownFields($input, [
			'uuid', 'componentUuid', 'groupUuid', 'key', 'title', 'kind',
			'instructions', 'notes', 'status', 'schedule', 'linkActivityItemUuid',
		], 'work definition');
		foreach (['key', 'title', 'kind', 'schedule'] as $required) {
			if (!array_key_exists($required, $input)) {
				throw new ValidationException("{$required} is required");
			}
		}

		$asset = $this->assets->find($context, $assetUuid);
		$component = $this->component($context, $asset->getId(), $input['componentUuid'] ?? null);
		$group = $this->group($context, $asset->getId(), $input['groupUuid'] ?? null);
		$key = $this->key($input['key'], 'key');
		$title = $this->text($input['title'], 'title', 255);
		$kind = $this->key($input['kind'], 'kind');
		$instructions = $this->optionalText($input['instructions'] ?? null, 'instructions', 10000, true);
		$notes = $this->optionalText($input['notes'] ?? null, 'notes', 20000, true);
		$status = $this->status($input['status'] ?? 'active');
		$schedule = $this->normalizeSchedule($context, $asset->getId(), $input['schedule']);
		$uuid = array_key_exists('uuid', $input)
			? $this->uuid($input['uuid'], 'uuid')
			: $this->uuidGenerator->generate();
		$linkItemUuid = ($input['linkActivityItemUuid'] ?? null) === null || ($input['linkActivityItemUuid'] ?? null) === ''
			? null
			: $this->uuid($input['linkActivityItemUuid'], 'linkActivityItemUuid');
		// Validate the ad-hoc entry before anything is written, so a bad link does not leave a stray task.
		$linkItem = $linkItemUuid === null ? null : $this->linkableItem($context, $asset->getId(), $linkItemUuid, $uuid, $component);

		try {
			$existing = $this->mapper->findByUuid($context->workspace()->getId(), $uuid, true);
			if (
				$existing->getDeletedAt() === null
				&& $existing->getAssetId() === $asset->getId()
				&& $existing->getComponentId() === $component?->getId()
				&& $existing->getGroupId() === $group?->getId()
				&& $existing->getDefinitionKey() === $key
				&& $existing->getTitle() === $title
				&& $existing->getKind() === $kind
				&& $existing->getInstructions() === $instructions
				&& $existing->getNotes() === $notes
				&& $existing->getStatus() === $status
				&& $this->scheduleMatches($existing, $schedule)
			) {
				if ($linkItem !== null) {
					$this->linkItem($context, $existing, $linkItem);
				}
				return $this->toApi($context, $existing);
			}
			throw new RevisionConflictException('The supplied work-definition UUID already exists with different data');
		} catch (DoesNotExistException) {
			// UUID is available.
		}

		$this->assertKeyAvailable($context->workspace()->getId(), $asset->getId(), $key, null);
		$now = $this->timeFactory->getTime();
		$definition = new WorkDefinition();
		$definition->setWorkspaceId($context->workspace()->getId());
		$definition->setAssetId($asset->getId());
		$definition->setComponentId($component?->getId());
		$definition->setGroupId($group?->getId());
		$definition->setUuid($uuid);
		$definition->setDefinitionKey($key);
		$definition->setTitle($title);
		$definition->setKind($kind);
		$definition->setInstructions($instructions);
		$definition->setNotes($notes);
		$definition->setStatus($status);
		$definition->setScheduleType($schedule['type']);
		$definition->setScheduleCombination($schedule['combination']);
		$definition->setRevision(1);
		$definition->setCreatedAt($now);
		$definition->setUpdatedAt($now);
		$definition->setDeletedAt(null);

		try {
			/** @var WorkDefinition $inserted */
			$inserted = $this->mapper->insert($definition);
			$this->replaceRules($inserted, $schedule['rules']);
			$this->journal->record($inserted->getWorkspaceId(), 'work_definition', $uuid, 'upsert', 1, $now);
			if ($linkItem !== null) {
				$this->linkItem($context, $inserted, $linkItem);
			}
			return $this->toApi($context, $inserted);
		} catch (DatabaseException $exception) {
			if ($exception->getReason() === DatabaseException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new RevisionConflictException('The supplied work-definition UUID already exists', 0, $exception);
			}
			throw $exception;
		}
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	public function update(WorkspaceContext $context, string $uuid, int $expectedRevision, array $input): array {
		if ($expectedRevision < 1) {
			throw new ValidationException('expectedRevision must be positive');
		}
		$this->assertKnownFields(
			$input,
			['groupUuid', 'key', 'title', 'kind', 'instructions', 'notes', 'status', 'schedule', 'nextDue'],
			'work-definition update',
		);
		$definition = $this->find($context, $uuid);
		if ($definition->getRevision() !== $expectedRevision) {
			throw new RevisionConflictException('The work definition has changed since it was last read');
		}

		$key = array_key_exists('key', $input)
			? $this->key($input['key'], 'key')
			: $definition->getDefinitionKey();
		$this->assertKeyAvailable($definition->getWorkspaceId(), $definition->getAssetId(), $key, $definition->getId());
		$definition->setDefinitionKey($key);
		if (array_key_exists('groupUuid', $input)) {
			$definition->setGroupId($this->group($context, $definition->getAssetId(), $input['groupUuid'])?->getId());
		}
		if (array_key_exists('title', $input)) {
			$definition->setTitle($this->text($input['title'], 'title', 255));
		}
		if (array_key_exists('kind', $input)) {
			$definition->setKind($this->key($input['kind'], 'kind'));
		}
		if (array_key_exists('instructions', $input)) {
			$definition->setInstructions($this->optionalText($input['instructions'], 'instructions', 10000, true));
		}
		if (array_key_exists('notes', $input)) {
			$definition->setNotes($this->optionalText($input['notes'], 'notes', 20000, true));
		}
		if (array_key_exists('status', $input)) {
			$definition->setStatus($this->status($input['status']));
		}

		$schedule = null;
		if (array_key_exists('schedule', $input)) {
			$schedule = $this->normalizeSchedule($context, $definition->getAssetId(), $input['schedule']);
			$definition->setScheduleType($schedule['type']);
			$definition->setScheduleCombination($schedule['combination']);
		}
		if (array_key_exists('nextDue', $input)) {
			$this->applyNextDue($context, $definition, $input['nextDue']);
		}

		$definition->setRevision($expectedRevision + 1);
		$definition->setUpdatedAt($this->timeFactory->getTime());
		if (!$this->mapper->updateWithExpectedRevision($definition, $expectedRevision)) {
			throw new RevisionConflictException('The work definition has changed since it was last read');
		}
		if ($schedule !== null) {
			$this->replaceRules($definition, $schedule['rules']);
		}
		$this->journal->record(
			$definition->getWorkspaceId(),
			'work_definition',
			$definition->getUuid(),
			'upsert',
			$definition->getRevision(),
			$definition->getUpdatedAt(),
		);
		return $this->toApi($context, $definition);
	}

	/** @return array<string,mixed> */
	public function archive(WorkspaceContext $context, string $uuid, int $expectedRevision): array {
		if ($expectedRevision < 1) {
			throw new ValidationException('expectedRevision must be positive');
		}
		$definition = $this->find($context, $uuid);
		if ($definition->getRevision() !== $expectedRevision) {
			throw new RevisionConflictException('The work definition has changed since it was last read');
		}
		$now = $this->timeFactory->getTime();
		$definition->setRevision($expectedRevision + 1);
		$definition->setUpdatedAt($now);
		$definition->setDeletedAt($now);
		if (!$this->mapper->updateWithExpectedRevision($definition, $expectedRevision)) {
			throw new RevisionConflictException('The work definition has changed since it was last read');
		}
		$this->journal->record(
			$definition->getWorkspaceId(),
			'work_definition',
			$definition->getUuid(),
			'delete',
			$definition->getRevision(),
			$now,
		);
		return $this->toApi($context, $definition);
	}


	/**
	 * Loads the ad-hoc activity item named by linkActivityItemUuid and checks it may
	 * become a completion of the definition identified by $definitionUuid.
	 *
	 * @return array{item: ActivityItem, alreadyLinked: bool}
	 */
	private function linkableItem(WorkspaceContext $context, int $assetId, string $itemUuid, string $definitionUuid, ?Component $component): array {
		$workspaceId = $context->workspace()->getId();
		try {
			$item = $this->activityItems->findByUuid($workspaceId, $itemUuid);
			$activity = $this->activities->findById($workspaceId, $item->getActivityId(), true);
		} catch (DoesNotExistException) {
			throw new NotFoundException('Activity item not found');
		}
		$decision = ActivityItemLinkPolicy::decide(
			$item->getDefinitionUuid(),
			$item->getComponentUuid(),
			$definitionUuid,
			$component?->getUuid(),
			$activity->getAssetId() === $assetId,
			$activity->getDeletedAt() !== null,
		);
		return ['item' => $item, 'alreadyLinked' => $decision === ActivityItemLinkPolicy::ALREADY_LINKED];
	}

	/**
	 * Links the ad-hoc item to the definition, snapshots the definition's component
	 * the same way a completion logged for the task would, bumps the activity
	 * revision so sync clients see the change, and clears next-due overrides.
	 *
	 * @param array{item: ActivityItem, alreadyLinked: bool} $link
	 */
	private function linkItem(WorkspaceContext $context, WorkDefinition $definition, array $link): void {
		if ($link['alreadyLinked']) {
			return;
		}
		$item = $link['item'];
		$workspaceId = $context->workspace()->getId();
		$componentId = $item->getComponentId();
		$componentUuid = $item->getComponentUuid();
		$componentName = $item->getComponentName();
		if ($definition->getComponentId() !== null) {
			$component = $this->components->findById($context, $definition->getComponentId(), true);
			$componentId = $component->getId();
			$componentUuid = $component->getUuid();
			$componentName = $component->getName();
		}
		$linked = $this->activityItemLinks->linkAdHocToDefinition(
			$workspaceId,
			$item->getId(),
			$definition->getId(),
			$definition->getUuid(),
			$componentId,
			$componentUuid,
			$componentName,
			$definition->getTitle(),
			$definition->getKind(),
		);
		if (!$linked) {
			throw new RevisionConflictException('The activity item was linked to a task by another request');
		}
		try {
			$activity = $this->activities->findById($workspaceId, $item->getActivityId());
			$expected = $activity->getRevision();
			$activity->setRevision($expected + 1);
			$activity->setUpdatedAt($this->timeFactory->getTime());
			if ($this->activities->updateWithExpectedRevision($activity, $expected)) {
				$this->journal->record($workspaceId, 'activity', $activity->getUuid(), 'upsert', $activity->getRevision(), $activity->getUpdatedAt());
			}
		} catch (DoesNotExistException) {
			// The activity was deleted concurrently; the link itself is harmless.
		}
		$this->clearNextDueOverrides($context, $definition->getUuid());
	}

	/** Clear stored next-due overrides after the first completion is logged. */
	public function clearNextDueOverrides(WorkspaceContext $context, string $uuid): void {
		$definition = $this->find($context, $uuid);
		if ($definition->getNextDueOn() === null && $definition->getNextDueCanonical() === null) {
			return;
		}
		$expected = $definition->getRevision();
		$definition->setNextDueOn(null);
		$definition->setNextDueCanonical(null);
		$definition->setRevision($expected + 1);
		$definition->setUpdatedAt($this->timeFactory->getTime());
		if (!$this->mapper->updateWithExpectedRevision($definition, $expected)) {
			throw new RevisionConflictException('The work definition has changed since it was last read');
		}
	}

	/** @return array<string,mixed> */
	public function toApi(WorkspaceContext $context, WorkDefinition $definition): array {
		$componentUuid = $definition->getComponentId() === null
			? null
			: $this->components->findById($context, $definition->getComponentId(), true)->getUuid();
		$groupUuid = $definition->getGroupId() === null
			? null
			: $this->groups->findById($context, $definition->getGroupId(), true)->getUuid();
		return [
			'uuid' => $definition->getUuid(),
			'componentUuid' => $componentUuid,
			'groupUuid' => $groupUuid,
			'key' => $definition->getDefinitionKey(),
			'title' => $definition->getTitle(),
			'kind' => $definition->getKind(),
			'instructions' => $definition->getInstructions(),
			'notes' => $definition->getNotes(),
			'status' => $definition->getStatus(),
			'schedule' => $this->scheduleToApi($context, $definition),
			'nextDue' => $this->nextDueToApi($definition),
			'revision' => $definition->getRevision(),
			'createdAt' => gmdate('Y-m-d\TH:i:s\Z', $definition->getCreatedAt()),
			'updatedAt' => gmdate('Y-m-d\TH:i:s\Z', $definition->getUpdatedAt()),
			'deletedAt' => $definition->getDeletedAt() === null ? null : gmdate('Y-m-d\TH:i:s\Z', $definition->getDeletedAt()),
		];
	}


	/**
	 * @param mixed $nextDue
	 */
	private function applyNextDue(WorkspaceContext $context, WorkDefinition $definition, mixed $nextDue): void {
		if ($nextDue === null) {
			$definition->setNextDueOn(null);
			$definition->setNextDueCanonical(null);
			return;
		}
		if (!is_array($nextDue)) {
			throw new ValidationException('nextDue must be an object or null');
		}
		foreach (array_keys($nextDue) as $key) {
			if (!in_array($key, ['dueOn', 'dueCanonicalValue', 'dueValue', 'dueUnit'], true)) {
				throw new ValidationException('Unknown nextDue field: ' . (string)$key);
			}
		}
		if (array_key_exists('dueOn', $nextDue)) {
			$dueOn = $nextDue['dueOn'];
			if ($dueOn === null || $dueOn === '') {
				$definition->setNextDueOn(null);
			} elseif (!is_string($dueOn) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueOn) !== 1) {
				throw new ValidationException('nextDue.dueOn must be a Y-m-d date');
			} else {
				$definition->setNextDueOn($dueOn);
			}
		}
		if (array_key_exists('dueCanonicalValue', $nextDue)) {
			$canonical = $nextDue['dueCanonicalValue'];
			if ($canonical === null) {
				$definition->setNextDueCanonical(null);
			} elseif ((!is_int($canonical) && !(is_string($canonical) && preg_match('/^(0|[1-9]\d*)$/', $canonical) === 1)) || (int)$canonical < 0) {
				throw new ValidationException('nextDue.dueCanonicalValue must be a non-negative integer');
			} else {
				$definition->setNextDueCanonical((int)$canonical);
			}
			return;
		}
		if (($nextDue['dueValue'] ?? null) !== null) {
			$meterId = null;
			foreach ($this->rules->findForDefinition($definition->getWorkspaceId(), $definition->getId()) as $rule) {
				if ($rule->getRuleType() === 'meter' && $rule->getMeterId() !== null) {
					$meterId = $rule->getMeterId();
					break;
				}
			}
			if ($meterId === null) {
				throw new ValidationException('nextDue.dueValue requires a meter schedule on the task');
			}
			$meter = $this->meters->findById($context, $meterId, true);
			$unit = is_string($nextDue['dueUnit'] ?? null) && $nextDue['dueUnit'] !== ''
				? (string)$nextDue['dueUnit']
				: $meter->getDisplayUnit();
			$converted = $this->values->toCanonical($meter->getDimension(), $nextDue['dueValue'], $unit);
			$definition->setNextDueCanonical($converted['canonicalValue']);
			return;
		}
		if (array_key_exists('dueOn', $nextDue) && !array_key_exists('dueCanonicalValue', $nextDue) && !array_key_exists('dueValue', $nextDue)) {
			// Date-only update leaves meter override unchanged unless cleared via null dueCanonicalValue.
			return;
		}
	}

	/** @return array{dueOn:?string,dueCanonicalValue:?int}|null */
	private function nextDueToApi(WorkDefinition $definition): ?array {
		$dueOn = $definition->getNextDueOn();
		$canonical = $definition->getNextDueCanonical();
		if ($dueOn === null && $canonical === null) {
			return null;
		}
		return [
			'dueOn' => $dueOn,
			'dueCanonicalValue' => $canonical,
		];
	}

	/** @return array{type:string, combination:?string, rules:list<array<string,mixed>>} */
	private function normalizeSchedule(WorkspaceContext $context, int $assetId, mixed $schedule): array {
		return $this->schedulePolicy->normalize(
			$schedule,
			$assetId,
			function (string $meterUuid) use ($context): array {
				$meter = $this->meters->find($context, $meterUuid);
				return [
					'id' => $meter->getId(),
					'assetId' => $meter->getAssetId(),
					'dimension' => $meter->getDimension(),
				];
			},
		);
	}

	/** @return string|array{combination:string,rules:list<array<string,mixed>>} */
	private function scheduleToApi(WorkspaceContext $context, WorkDefinition $definition): string|array {
		if ($definition->getScheduleType() === 'none') {
			return 'none';
		}
		$items = [];
		foreach ($this->rules->findForDefinition($definition->getWorkspaceId(), $definition->getId()) as $rule) {
			$interval = [
				'value' => $rule->getRuleType() === 'meter' ? $rule->getIntervalValue() : (int)$rule->getIntervalValue(),
				'unit' => $rule->getIntervalUnit(),
			];
			$items[] = match ($rule->getRuleType()) {
				'calendar' => ['type' => 'calendar', 'interval' => $interval],
				'business_days' => [
					'type' => 'business_days',
					'interval' => $interval,
					'weekdays' => $this->schedulePolicy->weekdaysFromMask($rule->getWeekdayMask() ?? 0),
				],
				'meter' => [
					'type' => 'meter',
					'meterUuid' => $this->meters->findById($context, $rule->getMeterId() ?? 0, true)->getUuid(),
					'interval' => $interval,
				],
				default => throw new \LogicException('Unsupported persisted schedule rule'),
			};
		}
		return [
			'combination' => $definition->getScheduleCombination() ?? 'any',
			'rules' => $items,
		];
	}

	/** @param array{type:string, combination:?string, rules:list<array<string,mixed>>} $schedule */
	private function scheduleMatches(WorkDefinition $definition, array $schedule): bool {
		if ($definition->getScheduleType() !== $schedule['type'] || $definition->getScheduleCombination() !== $schedule['combination']) {
			return false;
		}
		$existing = $this->rules->findForDefinition($definition->getWorkspaceId(), $definition->getId());
		if (count($existing) !== count($schedule['rules'])) {
			return false;
		}
		foreach ($existing as $index => $rule) {
			$expected = $schedule['rules'][$index];
			if (
				$rule->getPosition() !== $expected['position']
				|| $rule->getRuleType() !== $expected['type']
				|| $rule->getIntervalValue() !== $expected['intervalValue']
				|| $rule->getIntervalUnit() !== $expected['intervalUnit']
				|| $rule->getCanonicalValue() !== $expected['canonicalValue']
				|| $rule->getMeterId() !== $expected['meterId']
				|| $rule->getWeekdayMask() !== $expected['weekdayMask']
			) {
				return false;
			}
		}
		return true;
	}

	/** @param list<array<string,mixed>> $normalizedRules */
	private function replaceRules(WorkDefinition $definition, array $normalizedRules): void {
		$this->rules->deleteForDefinition($definition->getWorkspaceId(), $definition->getId());
		foreach ($normalizedRules as $normalized) {
			$rule = new WorkScheduleRule();
			$rule->setWorkspaceId($definition->getWorkspaceId());
			$rule->setDefinitionId($definition->getId());
			$rule->setPosition($normalized['position']);
			$rule->setRuleType($normalized['type']);
			$rule->setIntervalValue($normalized['intervalValue']);
			$rule->setIntervalUnit($normalized['intervalUnit']);
			$rule->setCanonicalValue($normalized['canonicalValue']);
			$rule->setMeterId($normalized['meterId']);
			$rule->setWeekdayMask($normalized['weekdayMask']);
			$this->rules->insert($rule);
		}
	}

	private function component(WorkspaceContext $context, int $assetId, mixed $uuid): ?Component {
		if ($uuid === null || $uuid === '') {
			return null;
		}
		$component = $this->components->find($context, $this->uuid($uuid, 'componentUuid'));
		if ($component->getAssetId() !== $assetId) {
			throw new ValidationException('componentUuid must belong to the work-definition asset');
		}
		return $component;
	}

	private function group(WorkspaceContext $context, int $assetId, mixed $uuid): ?WorkGroup {
		if ($uuid === null || $uuid === '') {
			return null;
		}
		$group = $this->groups->find($context, $this->uuid($uuid, 'groupUuid'));
		if ($group->getAssetId() !== $assetId) {
			throw new ValidationException('groupUuid must belong to the work-definition asset');
		}
		return $group;
	}

	private function assertKeyAvailable(int $workspaceId, int $assetId, string $key, ?int $excludeId): void {
		foreach ($this->mapper->findByAssetAndKey($workspaceId, $assetId, $key) as $existing) {
			if ($excludeId === null || $existing->getId() !== $excludeId) {
				throw new ValidationException('An active work definition with this key already exists for the asset');
			}
		}
	}

	private function status(mixed $value): string {
		if (!is_string($value) || !in_array($value, ['active', 'suppressed', 'retired'], true)) {
			throw new ValidationException('Unsupported work-definition status');
		}
		return $value;
	}

	private function key(mixed $value, string $field): string {
		$value = $this->text($value, $field, 64);
		if (preg_match('/^[a-z0-9][a-z0-9_-]*$/D', $value) !== 1) {
			throw new ValidationException("{$field} must be a lowercase key");
		}
		return $value;
	}

	private function uuid(mixed $value, string $field): string {
		if (!is_string($value) || !UuidGenerator::isValid(strtolower(trim($value, " \n\r\t\v\0")))) {
			throw new ValidationException("{$field} must be an RFC 4122 version 4 UUID");
		}
		return strtolower(trim($value, " \n\r\t\v\0"));
	}

	private function text(mixed $value, string $field, int $maximum): string {
		if (!is_string($value)) {
			throw new ValidationException("{$field} must be a string");
		}
		$value = trim($value, " \n\r\t\v\0");
		if ($value === '' || mb_strlen($value) > $maximum || preg_match('/[\x00-\x1F\x7F]/u', $value) === 1) {
			throw new ValidationException("{$field} contains unsupported content");
		}
		return $value;
	}

	/**
	 * Optional bounded text. With $newlines, line breaks are kept (CRLF and CR
	 * are normalized to LF) so multi-line instructions and notes survive;
	 * every other control character is still rejected.
	 */
	private function optionalText(mixed $value, string $field, int $maximum, bool $newlines = false): ?string {
		if ($value === null || $value === '') {
			return null;
		}
		if (!$newlines) {
			return $this->text($value, $field, $maximum);
		}
		if (!is_string($value)) {
			throw new ValidationException("{$field} must be a string");
		}
		$value = trim(str_replace(["\r\n", "\r"], "\n", $value), " \n\r\t\v\0");
		if (mb_strlen($value) > $maximum || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value) === 1) {
			throw new ValidationException("{$field} contains unsupported content");
		}
		return $value === '' ? null : $value;
	}

	/** @param list<string> $allowed */
	private function assertKnownFields(array $input, array $allowed, string $label): void {
		$unknown = array_diff(array_keys($input), $allowed);
		if ($unknown !== []) {
			throw new ValidationException('Unknown ' . $label . ' fields: ' . implode(', ', $unknown));
		}
	}
}
