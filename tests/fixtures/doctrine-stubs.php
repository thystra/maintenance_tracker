<?php

declare(strict_types=1);

/**
* SPDX-FileCopyrightText: 2026 Alan Johnson
* SPDX-License-Identifier: AGPL-3.0-or-later
*/

// The standalone unit tests do not include Nextcloud's bundled Doctrine classes.
// Define only the constants needed to use its database interfaces.
$gasStationDoctrineStubs = [
	'Doctrine\\DBAL\\ParameterType' => ['namespace' => 'Doctrine\\DBAL', 'class' => 'ParameterType', 'constants' => [
		'NULL' => 0, 'INTEGER' => 1, 'STRING' => 2, 'LARGE_OBJECT' => 3, 'BOOLEAN' => 5, 'BINARY' => 16,
	]],
	'Doctrine\\DBAL\\ArrayParameterType' => ['namespace' => 'Doctrine\\DBAL', 'class' => 'ArrayParameterType', 'constants' => [
		'INTEGER' => 101, 'STRING' => 102, 'ASCII' => 116, 'BINARY' => 116,
	]],
	'Doctrine\\DBAL\\Types\\Types' => ['namespace' => 'Doctrine\\DBAL\\Types', 'class' => 'Types', 'constants' => [
		'BOOLEAN' => 'boolean', 'DATETIME_MUTABLE' => 'datetime', 'DATETIMETZ_MUTABLE' => 'datetimetz', 'DATETIMETZ_IMMUTABLE' => 'datetimetz_immutable', 'TIME_MUTABLE' => 'time',
		'DATE_MUTABLE' => 'date', 'DATETIME_IMMUTABLE' => 'datetime_immutable',
		'TIME_IMMUTABLE' => 'time_immutable', 'DATE_IMMUTABLE' => 'date_immutable',
	]],
	'Doctrine\\DBAL\\Query\\Expression\\ExpressionBuilder' => ['namespace' => 'Doctrine\\DBAL\\Query\\Expression', 'class' => 'ExpressionBuilder', 'constants' => [
		'EQ' => '=', 'NEQ' => '<>', 'LT' => '<', 'LTE' => '<=', 'GT' => '>', 'GTE' => '>=',
	]],
];
spl_autoload_register(static function (string $class) use ($gasStationDoctrineStubs): void {
	if (!isset($gasStationDoctrineStubs[$class])) {
		return;
	}
	$stub = $gasStationDoctrineStubs[$class];
	$code = 'namespace ' . $stub['namespace'] . '; class ' . $stub['class'] . ' {';
	foreach ($stub['constants'] as $name => $value) {
		$code .= ' public const ' . $name . ' = ' . var_export($value, true) . ';';
	}
	eval($code . '}');
});
