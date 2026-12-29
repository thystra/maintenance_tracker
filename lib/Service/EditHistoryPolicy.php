<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Service;

use OCA\MaintenanceTracker\Exception\ValidationException;

/**
 * Pure policy for editing historical log entries (activities, fuel tickets,
 * cost entries) and computing structured field-level edit diffs.
 */
final class EditHistoryPolicy {
	public const MODE_ALWAYS = 'always';
	public const MODE_WITHIN_DAYS = 'within_days';
	public const MODE_NEVER = 'never';

	public const MODES = [self::MODE_ALWAYS, self::MODE_WITHIN_DAYS, self::MODE_NEVER];
	public const DEFAULT_MODE = self::MODE_ALWAYS;
	public const DEFAULT_WINDOW_DAYS = 30;
	public const MIN_WINDOW_DAYS = 1;
	public const MAX_WINDOW_DAYS = 3650;
	public const ENTITY_TYPES = ['activity', 'fuel', 'cost'];
	public const MAX_CHANGES_BYTES = 16384;

	/**
	 * @param array<string, mixed> $input
	 * @return array{mode: string, windowDays: int}
	 */
	public static function validate(array $input, string $currentMode = self::DEFAULT_MODE, int $currentWindowDays = self::DEFAULT_WINDOW_DAYS): array {
		$unknown = array_diff(array_keys($input), ['mode', 'windowDays']);
		if ($unknown !== []) {
			throw new ValidationException('Unknown edit policy fields: ' . implode(', ', $unknown));
		}
		if ($input === []) {
			throw new ValidationException('At least one edit policy field is required');
		}
		$mode = $currentMode;
		if (array_key_exists('mode', $input)) {
			if (!is_string($input['mode']) || !in_array($input['mode'], self::MODES, true)) {
				throw new ValidationException('mode must be always, within_days, or never');
			}
			$mode = $input['mode'];
		}
		$windowDays = $currentWindowDays;
		if (array_key_exists('windowDays', $input)) {
			if (!is_int($input['windowDays']) || $input['windowDays'] < self::MIN_WINDOW_DAYS || $input['windowDays'] > self::MAX_WINDOW_DAYS) {
				throw new ValidationException('windowDays must be an integer between 1 and 3650');
			}
			$windowDays = $input['windowDays'];
		}
		return ['mode' => $mode, 'windowDays' => $windowDays];
	}

	public static function canEditFacts(string $mode, int $windowDays, int $createdAt, int $now): bool {
		if ($mode === self::MODE_ALWAYS) {
			return true;
		}
		if ($mode === self::MODE_NEVER) {
			return false;
		}
		if ($mode === self::MODE_WITHIN_DAYS) {
			$ageSeconds = max(0, $now - $createdAt);
			return $ageSeconds <= $windowDays * 86400;
		}
		return false;
	}

	public static function assertFactsEditable(string $mode, int $windowDays, int $createdAt, int $now): void {
		if (self::canEditFacts($mode, $windowDays, $createdAt, $now)) {
			return;
		}
		if ($mode === self::MODE_NEVER) {
			throw new ValidationException('Workspace settings do not allow editing entry facts after creation (notes and attachments only)');
		}
		throw new ValidationException("Workspace settings only allow editing entry facts within {$windowDays} days of creation (notes and attachments only)");
	}

	public static function validateEntityType(string $entityType): string {
		$normalized = strtolower(trim($entityType, " \n\r\t\v\0"));
		if (!in_array($normalized, self::ENTITY_TYPES, true)) {
			throw new ValidationException('entityType must be activity, fuel, or cost');
		}
		return $normalized;
	}

	/**
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $after
	 * @return array<string, array{old: mixed, new: mixed}>
	 */
	public static function buildDiff(array $before, array $after): array {
		$keys = array_unique(array_merge(array_keys($before), array_keys($after)));
		$diff = [];
		foreach ($keys as $key) {
			$old = $before[$key] ?? null;
			$new = $after[$key] ?? null;
			if ($old !== $new) {
				$diff[$key] = ['old' => $old, 'new' => $new];
			}
		}
		return $diff;
	}

	/**
	 * @param array<string, array{old: mixed, new: mixed}> $changes
	 */
	public static function encodeChanges(array $changes): string {
		$json = json_encode($changes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (!is_string($json)) {
			throw new ValidationException('Could not encode edit history changes');
		}
		if (strlen($json) <= self::MAX_CHANGES_BYTES) {
			return $json;
		}
		// Bounded fallback: keep changed field names when a large notes diff exceeds storage bound.
		$summary = [];
		foreach (array_keys($changes) as $field) {
			$summary[$field] = ['old' => '(truncated)', 'new' => '(truncated)'];
		}
		$fallback = json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		return is_string($fallback) ? $fallback : '{}';
	}
}
