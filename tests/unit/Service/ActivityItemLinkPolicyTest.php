<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Tests\unit\Service;

use OCA\MaintenanceTracker\Exception\ValidationException;
use OCA\MaintenanceTracker\Service\ActivityItemLinkPolicy;
use PHPUnit\Framework\TestCase;

final class ActivityItemLinkPolicyTest extends TestCase {
	private const TASK = '11111111-1111-4111-8111-111111111111';
	private const OTHER_TASK = '22222222-2222-4222-8222-222222222222';
	private const COMPONENT_A = '33333333-3333-4333-8333-333333333333';
	private const COMPONENT_B = '44444444-4444-4444-8444-444444444444';

	public function testAdHocItemOnTheSameAssetCanBeLinked(): void {
		self::assertSame(ActivityItemLinkPolicy::LINK, ActivityItemLinkPolicy::decide(null, null, self::TASK, null, true, false));
		self::assertSame(ActivityItemLinkPolicy::LINK, ActivityItemLinkPolicy::decide(null, self::COMPONENT_A, self::TASK, null, true, false));
		self::assertSame(ActivityItemLinkPolicy::LINK, ActivityItemLinkPolicy::decide(null, null, self::TASK, self::COMPONENT_A, true, false));
		self::assertSame(ActivityItemLinkPolicy::LINK, ActivityItemLinkPolicy::decide(null, self::COMPONENT_A, self::TASK, self::COMPONENT_A, true, false));
	}

	public function testRetryOfTheSameLinkIsIdempotent(): void {
		self::assertSame(ActivityItemLinkPolicy::ALREADY_LINKED, ActivityItemLinkPolicy::decide(self::TASK, null, self::TASK, null, true, false));
	}

	public function testRejectsItemsLinkedToAnotherTaskOtherAssetsDeletedRecordsAndComponentMismatch(): void {
		$cases = [
			[self::OTHER_TASK, null, null, true, false, 'already linked'],
			[null, null, null, false, false, 'work-definition asset'],
			[null, null, null, true, true, 'deleted'],
			[null, self::COMPONENT_A, self::COMPONENT_B, true, false, 'different component'],
		];
		foreach ($cases as [$linked, $itemComponent, $taskComponent, $sameAsset, $deleted, $message]) {
			try {
				ActivityItemLinkPolicy::decide($linked, $itemComponent, self::TASK, $taskComponent, $sameAsset, $deleted);
				self::fail('Expected rejection: ' . $message);
			} catch (ValidationException $e) {
				self::assertStringContainsString($message, $e->getMessage());
			}
		}
	}
}
