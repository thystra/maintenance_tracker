<?php

declare(strict_types=1);

/**
* SPDX-FileCopyrightText: 2026 Alan Johnson
* SPDX-License-Identifier: AGPL-3.0-or-later
*/

namespace OCA\MaintenanceTracker\Tests\unit\Service;

require_once dirname(__DIR__, 2) . '/fixtures/doctrine-stubs.php';
use FilesystemIterator;
use OCA\MaintenanceTracker\Migration\Version1250Date20261228110000;
use OCA\MaintenanceTracker\Migration\Version1260Date20261230181419;
use OCA\MaintenanceTracker\Service\GasStationBackfill;
use OCA\MaintenanceTracker\Service\UuidGenerator;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class GasStationBackfillTest extends TestCase {
	private PDO $pdo;
	private IDBConnection $db;
	private IOutput $output;
	/** @var list<string> */
	private array $messages = [];
	/** @var array<string, list<string>> */
	private array $selections = [];
	private int $writes = 0;

	protected function setUp(): void {
		if (!extension_loaded('pdo_sqlite')) {
			self::markTestSkipped('PDO SQLite is required for the gas station backfill tests.');
		}
		$this->pdo = new PDO('sqlite::memory:');
		$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->pdo->exec('CREATE TABLE maint_fuel (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id INTEGER NOT NULL, station TEXT, station_id INTEGER)');
		$this->pdo->exec('CREATE TABLE maint_gas_stations (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id INTEGER NOT NULL, uuid TEXT NOT NULL, name TEXT NOT NULL, address TEXT, revision INTEGER NOT NULL DEFAULT 1, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, deleted_at INTEGER, UNIQUE (workspace_id, uuid))');

		$db = $this->createStub(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturnCallback(fn () => $this->queryBuilder());
		$this->db = $db;

		$output = $this->createStub(IOutput::class);
		$output->method('info')->willReturnCallback(function ($message): void {
			$this->messages[] = (string)$message;
		});
		$this->output = $output;
	}

	/** @return array<string, array{0: string}> */
	public static function migrations(): array {
		return [
			'original migration' => [Version1250Date20261228110000::class],
			'repair migration' => [Version1260Date20261230181419::class],
		];
	}

	/** @param class-string<Version1250Date20261228110000|Version1260Date20261230181419> $migration */
	#[DataProvider('migrations')]
	public function testBackfillLinksStationsAndIsIdempotent(string $migration): void {
		$deleted = $this->station(1, 'Shell', true);
		$manual = $this->station(1, "  MANUAL Stop\t");
		$otherManual = $this->station(1, 'Other choice');
		$manualBefore = $this->rows('SELECT * FROM maint_gas_stations ORDER BY id');

		$shell = $this->fuel(1, '  Shell  ');
		$shellUpper = $this->fuel(1, 'SHELL');
		$shellLower = $this->fuel(1, "\tshell\n");
		$manualFuel = $this->fuel(1, 'manual stop ');
		$unicode = $this->fuel(1, 'Énergie');
		$unicodeLower = $this->fuel(1, 'énergie');
		$zero = $this->fuel(1, '0');
		$otherWorkspace = $this->fuel(2, 'shell');
		$otherManualFuel = $this->fuel(2, 'Manual Stop');
		$empty = $this->fuel(1, '');
		$whitespace = $this->fuel(2, " \t\r\n");
		$null = $this->fuel(1, null);
		$alreadyLinked = $this->fuel(1, 'SHELL', $otherManual);
		$alreadyLinkedNewName = $this->fuel(1, 'Never create this', $otherManual);
		$fuelBefore = $this->rows('SELECT id, workspace_id, station FROM maint_fuel ORDER BY id');

		(new $migration($this->db))->postSchemaChange($this->output, static fn () => null, []);

		$stations = $this->rows('SELECT * FROM maint_gas_stations ORDER BY id');
		$catalog = [];
		foreach ($stations as $station) {
			self::assertTrue(UuidGenerator::isValid((string)$station['uuid']));
			if ((int)$station['id'] > $otherManual) {
				$catalog[] = $station['workspace_id'] . ':' . $station['name'];
				self::assertSame(1, (int)$station['revision']);
				self::assertSame($station['created_at'], $station['updated_at']);
				self::assertNull($station['deleted_at']);
			}
		}
		sort($catalog);
		self::assertSame(['1:0', '1:Shell', '1:Énergie', '2:Manual Stop', '2:shell'], $catalog);
		self::assertCount(count($stations), array_unique(array_column($stations, 'uuid')));
		self::assertSame($manualBefore, array_slice($stations, 0, 3), 'Existing stations must remain unchanged.');

		$fuel = [];
		foreach ($this->rows('SELECT * FROM maint_fuel') as $row) {
			$fuel[(int)$row['id']] = $row['station_id'] === null ? null : (int)$row['station_id'];
		}
		self::assertNotNull($fuel[$shell]);
		self::assertNotSame($deleted, $fuel[$shell]);
		self::assertSame($fuel[$shell], $fuel[$shellUpper]);
		self::assertSame($fuel[$shell], $fuel[$shellLower]);
		self::assertSame($manual, $fuel[$manualFuel]);
		self::assertNotNull($fuel[$unicode]);
		self::assertSame($fuel[$unicode], $fuel[$unicodeLower]);
		self::assertNotNull($fuel[$zero]);
		self::assertNotNull($fuel[$otherWorkspace]);
		self::assertNotSame($fuel[$shell], $fuel[$otherWorkspace]);
		self::assertNotNull($fuel[$otherManualFuel]);
		self::assertNotSame($manual, $fuel[$otherManualFuel]);
		foreach ([$empty, $whitespace, $null] as $id) {
			self::assertNull($fuel[$id]);
		}
		self::assertSame($otherManual, $fuel[$alreadyLinked]);
		self::assertSame($otherManual, $fuel[$alreadyLinkedNewName]);
		self::assertSame($fuelBefore, $this->rows('SELECT id, workspace_id, station FROM maint_fuel ORDER BY id'));
		self::assertCount(0, $this->rows('SELECT f.id FROM maint_fuel f JOIN maint_gas_stations s ON s.id = f.station_id AND s.workspace_id <> f.workspace_id'));
		self::assertSame([
			'Maintenance Tracker gas station backfill: linked 9 fuel entries, created 5 gas stations.',
		], $this->messages);

		$before = [$this->rows('SELECT * FROM maint_fuel ORDER BY id'), $this->rows('SELECT * FROM maint_gas_stations ORDER BY id')];
		$writes = $this->writes;
		(new $migration($this->db))->postSchemaChange($this->output, static fn () => null, []);
		(new Version1260Date20261230181419($this->db))->postSchemaChange($this->output, static fn () => null, []);
		self::assertSame($before, [$this->rows('SELECT * FROM maint_fuel ORDER BY id'), $this->rows('SELECT * FROM maint_gas_stations ORDER BY id')]);
		self::assertSame($writes, $this->writes);
		self::assertSame('Maintenance Tracker gas station backfill: linked 0 fuel entries, created 0 gas stations.', end($this->messages));
	}

	public function testBackfillQuerySelectsWorkspaceAndStation(): void {
		$this->fuel(1, 'Station');
		self::assertSame(['linked' => 1, 'created' => 1], (new GasStationBackfill($this->db))->run());
		self::assertSame(['workspace_id', 'station'], $this->selections['maint_fuel']);
		self::assertSame(['id', 'name'], $this->selections['maint_gas_stations']);
	}

	public function testSelectDistinctCallsPassASingleArgument(): void {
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
				if (!$token->is(T_STRING) || strtolower($token->text) !== 'selectdistinct'
					|| ($tokens[$i + 1]->text ?? '') !== '(') {
					continue;
				}
				$depth = 0;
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
						// A trailing comma before the closing parenthesis is harmless.
						if (($tokens[$j + 1]->text ?? '') !== ')') {
							$problems[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $token->line;
						}
					}
				}
			}
		}
		self::assertSame([], $problems, 'IQueryBuilder::selectDistinct() takes one argument; pass multiple columns as an array.');
	}

	private function fuel(int $workspace, ?string $station, ?int $stationId = null): int {
		$q = $this->pdo->prepare('INSERT INTO maint_fuel (workspace_id, station, station_id) VALUES (?, ?, ?)');
		$q->execute([$workspace, $station, $stationId]);
		return (int)$this->pdo->lastInsertId();
	}

	private function station(int $workspace, string $name, bool $deleted = false): int {
		$q = $this->pdo->prepare('INSERT INTO maint_gas_stations (workspace_id, uuid, name, address, revision, created_at, updated_at, deleted_at) VALUES (?, ?, ?, ?, 3, 1, 2, ?)');
		$q->execute([$workspace, (new UuidGenerator())->generate(), $name, 'Manual address', $deleted ? 3 : null]);
		return (int)$this->pdo->lastInsertId();
	}

	/** @return list<array<string, mixed>> */
	private function rows(string $sql): array {
		/** @var list<array<string, mixed>> $rows */
		$rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
		return $rows;
	}

	/** Executes the migration's query builder calls against SQLite. */
	private function queryBuilder(): IQueryBuilder {
		$state = (object)[
			'columns' => [],
			'distinct' => false,
			'from' => '',
			'where' => [],
			'params' => [],
			'insert' => null,
			'update' => null,
			'values' => [],
		];
		$stmt = function (string $sql) use ($state): \PDOStatement {
			$params = [];
			foreach ($state->params as $name => $value) {
				$params[$name] = $value;
			}
			$prepared = $this->pdo->prepare($sql);
			foreach ($params as $name => $value) {
				$prepared->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
			}
			$prepared->execute();
			return $prepared;
		};
		$where = static fn (): string => $state->where === [] ? '' : ' WHERE ' . implode(' AND ', $state->where);

		$expr = $this->createStub(IExpressionBuilder::class);
		$expr->method('eq')->willReturnCallback(static fn ($x, $y) => "$x = $y");
		$expr->method('neq')->willReturnCallback(static fn ($x, $y) => "$x <> $y");
		$expr->method('isNull')->willReturnCallback(static fn ($x) => "$x IS NULL");
		$expr->method('isNotNull')->willReturnCallback(static fn ($x) => "$x IS NOT NULL");

		$q = $this->createStub(IQueryBuilder::class);
		$q->method('expr')->willReturn($expr);
		$q->method('select')->willReturnCallback(static function (...$columns) use ($q, $state) {
			$state->columns = count($columns) === 1 && is_array($columns[0]) ? $columns[0] : $columns;
			return $q;
		});
		// Match Nextcloud: selectDistinct accepts only one argument.
		$q->method('selectDistinct')->willReturnCallback(static function ($columns) use ($q, $state) {
			$state->columns = (array)$columns;
			$state->distinct = true;
			return $q;
		});
		$q->method('from')->willReturnCallback(static function ($table) use ($q, $state) {
			$state->from = $table;
			return $q;
		});
		$q->method('where')->willReturnCallback(static function (...$predicates) use ($q, $state) {
			$state->where = $predicates;
			return $q;
		});
		$q->method('andWhere')->willReturnCallback(static function (...$predicates) use ($q, $state) {
			$state->where = array_merge($state->where, $predicates);
			return $q;
		});
		$q->method('createNamedParameter')->willReturnCallback(static function ($value) use ($state): string {
			$name = ':p' . count($state->params);
			$state->params[$name] = $value;
			return $name;
		});
		$q->method('insert')->willReturnCallback(static function ($table) use ($q, $state) {
			$state->insert = $table;
			return $q;
		});
		$q->method('values')->willReturnCallback(static function (array $values) use ($q, $state) {
			$state->values = $values;
			return $q;
		});
		$q->method('update')->willReturnCallback(static function ($table) use ($q, $state) {
			$state->update = $table;
			return $q;
		});
		$q->method('set')->willReturnCallback(static function ($key, $value) use ($q, $state) {
			$state->values[$key] = $value;
			return $q;
		});
		$q->method('executeQuery')->willReturnCallback(function () use ($state, $stmt, $where): IResult {
			$this->selections[$state->from] = $state->columns;
			$prepared = $stmt('SELECT ' . ($state->distinct ? 'DISTINCT ' : '') . implode(', ', $state->columns) . ' FROM ' . $state->from . $where());
			$result = $this->createStub(IResult::class);
			$result->method('fetchAssociative')->willReturnCallback(static fn () => $prepared->fetch(PDO::FETCH_ASSOC));
			$result->method('closeCursor')->willReturnCallback(static fn () => $prepared->closeCursor());
			return $result;
		});
		$q->method('executeStatement')->willReturnCallback(function () use ($state, $stmt, $where): int {
			$this->writes++;
			if ($state->insert !== null) {
				return $stmt('INSERT INTO ' . $state->insert . ' (' . implode(', ', array_keys($state->values)) . ') VALUES (' . implode(', ', $state->values) . ')')->rowCount();
			}
			$sets = [];
			foreach ($state->values as $key => $value) {
				$sets[] = $key . ' = ' . $value;
			}
			return $stmt('UPDATE ' . $state->update . ' SET ' . implode(', ', $sets) . $where())->rowCount();
		});
		$q->method('getLastInsertId')->willReturnCallback(fn (): int => (int)$this->pdo->lastInsertId());
		return $q;
	}
}
