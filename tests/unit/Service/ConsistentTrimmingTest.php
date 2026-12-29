<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Tests\unit\Service;

use FilesystemIterator;
use OCA\MaintenanceTracker\Exception\ValidationException;
use OCA\MaintenanceTracker\Service\CatalogInput;
use OCA\MaintenanceTracker\Service\DecimalQuantity;
use OCA\MaintenanceTracker\Service\WorkDefinitionService;
use PHPUnit\Framework\TestCase;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;

final class ConsistentTrimmingTest extends TestCase {
	public function testFormFeedsAreRejectedAtEitherEndOfText(): void {
		$service = (new ReflectionClass(WorkDefinitionService::class))->newInstanceWithoutConstructor();
		$text = new ReflectionMethod(WorkDefinitionService::class, 'text');
		$optional = new ReflectionMethod(WorkDefinitionService::class, 'optionalText');
		$calls = [
			fn (string $v) => $text->invoke($service, $v, 'title', 255),
			fn (string $v) => $optional->invoke($service, $v, 'notes', 255, false),
			fn (string $v) => $optional->invoke($service, $v, 'notes', 255, true),
			fn (string $v) => CatalogInput::text($v, 'title', 255),
			fn (string $v) => CatalogInput::optionalText($v, 'notes', 255, false),
			fn (string $v) => CatalogInput::optionalText($v, 'notes', 255, true),
			fn (string $v) => DecimalQuantity::parse(str_replace('abc', '12', $v), 2, 'quantity'),
		];
		foreach ($calls as $call) {
			foreach (["\x0Cabc", "abc\x0C", " \x0C abc \x0C ", "\x0C", "a\x0Cbc"] as $value) {
				try {
					$call($value);
					self::fail('Expected rejection of ' . json_encode($value));
				} catch (ValidationException) {
					self::assertTrue(true);
				}
			}
		}
	}

	public function testNormalSurroundingWhitespaceIsStillTrimmed(): void {
		self::assertSame('abc', CatalogInput::text(" \t\r\nabc \n\t", 'title', 255));
		self::assertSame("one\ntwo", CatalogInput::optionalText("\r\n one\ntwo \n", 'notes', 255, true));
		self::assertNull(CatalogInput::optionalText(" \r\n\t", 'notes', 255, true));
		$service = (new ReflectionClass(WorkDefinitionService::class))->newInstanceWithoutConstructor();
		$optional = new ReflectionMethod(WorkDefinitionService::class, 'optionalText');
		self::assertSame("one\ntwo", $optional->invoke($service, " \r\none\r\ntwo\t", 'notes', 255, true));
		self::assertNull($optional->invoke($service, " \n\t", 'notes', 255, true));
	}

	public function testApplicationTrimmingAlwaysUsesAnExplicitCharacterList(): void {
		$root = dirname(__DIR__, 3);
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/lib', FilesystemIterator::SKIP_DOTS));
		$problems = [];
		foreach ($iterator as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}
			$tokens = array_values(array_filter(
				PhpToken::tokenize((string)file_get_contents($file->getPathname())),
				static fn (PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
			));
			foreach ($tokens as $i => $token) {
				if (!$token->is([T_STRING, T_NAME_FULLY_QUALIFIED])
					|| !in_array(strtolower(ltrim($token->text, '\\')), ['trim', 'ltrim', 'rtrim', 'chop'], true)
					|| ($tokens[$i + 1]->text ?? '') !== '(') {
					continue;
				}
				if (isset($tokens[$i - 1]) && $tokens[$i - 1]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION])) {
					continue;
				}
				$depth = 0;
				$arguments = 1;
				for ($j = $i + 1; $j < count($tokens); $j++) {
					$t = $tokens[$j];
					if (in_array($t->text, ['(', '[', '{'], true) || $t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
						$depth++;
					} elseif (in_array($t->text, [')', ']', '}'], true)) {
						$depth--;
						if ($depth === 0) {
							break;
						}
					} elseif ($depth === 1 && $t->text === ',') {
						$arguments++;
					}
				}
				if ($arguments < 2) {
					$problems[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $token->line;
				}
			}
		}
		self::assertSame([], $problems, 'PHP 8.6 changed default trim(); use an explicit character list, for example " \\n\\r\\t\\v\\0".');
	}
}
