<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Tests\unit\Service;

use OCA\MaintenanceTracker\Exception\ValidationException;
use OCA\MaintenanceTracker\Service\EvidencePolicy;
use PHPUnit\Framework\TestCase;

final class EvidenceLinkTargetsTest extends TestCase {
	public function testWorkDefinitionsAreLinkTargets(): void {
		self::assertSame('work_definition', EvidencePolicy::targetType('work_definition'));
		self::assertSame(['asset', 'activity', 'cost', 'fuel', 'work_definition'], EvidencePolicy::TARGET_TYPES);
	}

	public function testEveryTargetTypeFitsTheLinkColumn(): void {
		// maint_evidence_links.target_type is VARCHAR(16); no migration is needed
		// while every target type fits.
		foreach (EvidencePolicy::TARGET_TYPES as $type) {
			self::assertLessThanOrEqual(16, strlen($type), $type);
		}
	}

	public function testUnknownTargetsAreStillRejected(): void {
		$this->expectException(ValidationException::class);
		EvidencePolicy::targetType('work_definitions');
	}

	public function testCountsFillEveryRequestedTarget(): void {
		$rows = [
			['target_id' => '7', 'evidence_count' => '2'],
			['target_id' => 9, 'evidence_count' => 1],
			['target_id' => 11, 'evidence_count' => 5],
		];
		self::assertSame([7 => 2, 8 => 0, 9 => 1], EvidencePolicy::countsByTarget($rows, [7, 8, 9]));
	}

	public function testCountsWithNoRowsOrNoTargets(): void {
		self::assertSame([3 => 0, 4 => 0], EvidencePolicy::countsByTarget([], [3, 4]));
		self::assertSame([], EvidencePolicy::countsByTarget([['target_id' => 3, 'evidence_count' => 1]], []));
	}
}
