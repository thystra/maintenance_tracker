<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Service;

use OCA\MaintenanceTracker\Exception\ValidationException;

/**
 * Rules for linking an existing ad-hoc activity item ("Something else") to a
 * newly created work definition so that entry becomes the task's first completion.
 *
 * Activity work items are otherwise immutable; this is the single, explicit
 * exception, and it only ever turns an unlinked ad-hoc item into a linked one.
 */
final class ActivityItemLinkPolicy {
	public const LINK = 'link';
	public const ALREADY_LINKED = 'already_linked';

	/**
	 * @param string|null $itemDefinitionUuid Definition the item is linked to now, if any
	 * @param string|null $itemComponentUuid Component recorded on the ad-hoc item, if any
	 * @param string $definitionUuid Definition being linked
	 * @param string|null $definitionComponentUuid Component of the definition, if any
	 * @param bool $sameAsset Whether the item's activity belongs to the definition's asset
	 * @param bool $activityDeleted Whether the item's activity has been deleted
	 * @return self::LINK|self::ALREADY_LINKED
	 */
	public static function decide(
		?string $itemDefinitionUuid,
		?string $itemComponentUuid,
		string $definitionUuid,
		?string $definitionComponentUuid,
		bool $sameAsset,
		bool $activityDeleted,
	): string {
		if ($activityDeleted) {
			throw new ValidationException('linkActivityItemUuid refers to a deleted maintenance record');
		}
		if (!$sameAsset) {
			throw new ValidationException('linkActivityItemUuid must belong to the work-definition asset');
		}
		if ($itemDefinitionUuid !== null) {
			if ($itemDefinitionUuid === $definitionUuid) {
				// Idempotent retry of the same create request.
				return self::ALREADY_LINKED;
			}
			throw new ValidationException('linkActivityItemUuid is already linked to a task');
		}
		if ($itemComponentUuid !== null && $definitionComponentUuid !== null && $itemComponentUuid !== $definitionComponentUuid) {
			throw new ValidationException('linkActivityItemUuid records a different component than the task');
		}
		return self::LINK;
	}
}
