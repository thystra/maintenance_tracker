<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Tests\unit\Service;

use PHPUnit\Framework\TestCase;

final class PhpCallValidationTest extends TestCase {
	public function testApplicationCallsMatchDeclaredClassesAndMethods(): void {
		$script = dirname(__DIR__, 2) . '/check-php-calls.php';
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $status);
		self::assertSame(0, $status, implode(PHP_EOL, $output));
		self::assertStringContainsString('no invalid application calls found', implode(PHP_EOL, $output));
	}
}
