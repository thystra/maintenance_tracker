<?php

declare(strict_types=1);

/**
* SPDX-FileCopyrightText: 2026 Alan Johnson
* SPDX-License-Identifier: AGPL-3.0-or-later
*/

namespace OCA\MaintenanceTracker\Migration;

use Closure;
use OCA\MaintenanceTracker\Service\GasStationBackfill;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
* Repeats the gas station backfill for installations where
* Version1250Date20261228110000 ran without selecting the station text.
*/
final class Version1260Date20261230181419 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$result = (new GasStationBackfill($this->db))->run();
		$output->info(sprintf(
			'Maintenance Tracker gas station backfill: linked %d fuel entries, created %d gas stations.',
			$result['linked'],
			$result['created'],
		));
	}
}
