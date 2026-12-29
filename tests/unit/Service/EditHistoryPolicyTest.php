<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Tests\Unit\Service;

use OCA\MaintenanceTracker\Exception\ValidationException;
use OCA\MaintenanceTracker\Service\EditHistoryPolicy;
use PHPUnit\Framework\TestCase;

final class EditHistoryPolicyTest extends TestCase {
	public function testAlwaysAllowsAnyAge(): void {
		$this->assertTrue(EditHistoryPolicy::canEditFacts(EditHistoryPolicy::MODE_ALWAYS, 30, 1000, 1000 + 365 * 86400));
		EditHistoryPolicy::assertFactsEditable(EditHistoryPolicy::MODE_ALWAYS, 30, 1000, 1000 + 365 * 86400);
	}

	public function testNeverRejectsEvenFreshEntry(): void {
		$this->assertFalse(EditHistoryPolicy::canEditFacts(EditHistoryPolicy::MODE_NEVER, 30, 1000, 1000));
		$this->expectException(ValidationException::class);
		$this->expectExceptionMessage('notes and attachments only');
		EditHistoryPolicy::assertFactsEditable(EditHistoryPolicy::MODE_NEVER, 30, 1000, 1000);
	}

	public function testWithinDaysBoundaryAndExpiry(): void {
		$created = 1700000000;
		$this->assertTrue(EditHistoryPolicy::canEditFacts(EditHistoryPolicy::MODE_WITHIN_DAYS, 30, $created, $created + 30 * 86400));
		$this->assertFalse(EditHistoryPolicy::canEditFacts(EditHistoryPolicy::MODE_WITHIN_DAYS, 30, $created, $created + 30 * 86400 + 1));

		$this->expectException(ValidationException::class);
		$this->expectExceptionMessage('within 30 days');
		EditHistoryPolicy::assertFactsEditable(EditHistoryPolicy::MODE_WITHIN_DAYS, 30, $created, $created + 31 * 86400);
	}

	public function testValidateRejectsInvalidModeAndWindow(): void {
		$this->assertSame(
			['mode' => 'within_days', 'windowDays' => 14],
			EditHistoryPolicy::validate(['mode' => 'within_days', 'windowDays' => 14]),
		);

		try {
			EditHistoryPolicy::validate(['mode' => 'sometimes']);
			$this->fail('Expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertStringContainsString('mode must be', $e->getMessage());
		}

		try {
			EditHistoryPolicy::validate(['windowDays' => 0]);
			$this->fail('Expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertStringContainsString('windowDays', $e->getMessage());
		}
	}

	public function testBuildDiffCapturesOnlyChangedFields(): void {
		$diff = EditHistoryPolicy::buildDiff(
			['performedAt' => '2026-12-01T10:00:00Z', 'summary' => 'Oil change', 'notes' => 'ok'],
			['performedAt' => '2026-12-02T10:00:00Z', 'summary' => 'Oil change', 'notes' => 'Synthetic 5W-30'],
		);
		$this->assertSame([
			'performedAt' => ['old' => '2026-12-01T10:00:00Z', 'new' => '2026-12-02T10:00:00Z'],
			'notes' => ['old' => 'ok', 'new' => 'Synthetic 5W-30'],
		], $diff);
	}

	public function testValidateEntityType(): void {
		$this->assertSame('activity', EditHistoryPolicy::validateEntityType('activity'));
		$this->assertSame('fuel', EditHistoryPolicy::validateEntityType('FUEL'));
		$this->expectException(ValidationException::class);
		EditHistoryPolicy::validateEntityType('asset');
	}
}
