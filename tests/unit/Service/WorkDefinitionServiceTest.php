<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Tests\unit\Service;

use OCA\MaintenanceTracker\Exception\ValidationException;
use OCA\MaintenanceTracker\Service\WorkDefinitionService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class WorkDefinitionServiceTest extends TestCase {
	private function optionalText(mixed $value, string $field, int $maximum, bool $newlines): ?string {
		$service = (new ReflectionClass(WorkDefinitionService::class))->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod(WorkDefinitionService::class, 'optionalText');
		return $method->invoke($service, $value, $field, $maximum, $newlines);
	}

	public function testInstructionsAndNotesKeepLineBreaks(): void {
		self::assertSame("Drain the oil.\nReplace the filter.\n\nRefill to the mark.", $this->optionalText("  Drain the oil.\nReplace the filter.\n\nRefill to the mark.  ", 'instructions', 10000, true));
		self::assertSame("First line\nSecond line", $this->optionalText("First line\nSecond line", 'notes', 20000, true));
	}

	public function testLineBreaksAreNormalizedToLf(): void {
		self::assertSame("One\nTwo\nThree", $this->optionalText("One\r\nTwo\rThree", 'instructions', 10000, true));
	}

	public function testBlankMultilineTextBecomesNull(): void {
		self::assertNull($this->optionalText("\n \r\n", 'notes', 20000, true));
		self::assertNull($this->optionalText(null, 'notes', 20000, true));
	}

	public function testMultilineTextStillRejectsOtherControlCharacters(): void {
		foreach (["bell\x07", "nu\0l", "del\x7F", "v\x0Bt", "ff\x0C"] as $value) {
			try {
				$this->optionalText($value, 'instructions', 10000, true);
				self::fail('Expected rejection of ' . json_encode($value));
			} catch (ValidationException $e) {
				self::assertStringContainsString('instructions', $e->getMessage());
			}
		}
	}

	public function testMultilineTextIsBoundedAndMustBeAString(): void {
		foreach ([str_repeat('a', 11) . "\n", 12, ['x']] as $value) {
			try {
				$this->optionalText($value, 'instructions', 10, true);
				self::fail('Expected rejection');
			} catch (ValidationException) {
				self::assertTrue(true);
			}
		}
	}

	public function testSingleLineFieldsStillRejectLineBreaks(): void {
		$this->expectException(ValidationException::class);
		$this->optionalText("Oil\nChange", 'title', 255, false);
	}
}
