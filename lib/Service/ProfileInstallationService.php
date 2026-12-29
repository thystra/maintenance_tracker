<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Service;

use OCA\MaintenanceTracker\Db\Asset;
use OCA\MaintenanceTracker\Exception\NotFoundException;
use OCA\MaintenanceTracker\Exception\RevisionConflictException;
use OCA\MaintenanceTracker\Exception\ValidationException;
use OCA\MaintenanceTracker\Model\WorkspaceContext;
use OCP\AppFramework\Utility\ITimeFactory;

final class ProfileInstallationService {
	public function __construct(
		private ProfileValidator $validator,
		private ProfileCatalog $catalog,
		private ProfileRepository $repository,
		private AssetService $assets,
		private ComponentService $components,
		private MeterService $meters,
		private WorkGroupService $groups,
		private WorkDefinitionService $definitions,
		private PartService $parts,
		private PartCompatibilityRepository $compatibility,
		private LinkService $links,
		private OutsideLinkSettings $outsideLinks,
		private UuidGenerator $uuidGenerator,
		private ChangeJournal $journal,
		private ITimeFactory $timeFactory,
		private SpecificationService $specifications,
		private FuelService $fuel,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function bundled(): array {
		return $this->catalog->listBundled();
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	public function validateProfile(array $input): array {
		$v = $this->validator->validate($input);
		$source = $this->catalog->classify($v['profile'], $v['contentHash']);
		return [
			'valid' => true,
			'profile' => $this->metadata($v['profile'], $v['contentHash'], $v['summary'], $source),
		];
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	public function preview(WorkspaceContext $context, string $assetUuid, array $input): array {
		$asset = $this->assets->find($context, $assetUuid);
		$v = $this->validator->validate($input);
		$source = $this->catalog->classify($v['profile'], $v['contentHash']);
		$conflicts = $this->conflicts($context, $asset, $v['profile']);
		$skips = $this->setupSkips($context, $asset, $v['profile']);
		$willAdd = $this->setupWillAdd($context, $asset, $v['profile']);
		$warnings = [];
		$applicable = $this->applicable($asset, $v['profile'], $warnings);
		$notices = array_merge($this->notices($context, $asset, $v['profile']), $skips);
		return [
			'assetUuid' => $asset->getUuid(),
			'profile' => $this->metadata($v['profile'], $v['contentHash'], $v['summary'], $source),
			'applicable' => $applicable,
			'installable' => $applicable && $conflicts === [],
			'conflicts' => $conflicts,
			'warnings' => $warnings,
			'notices' => $notices,
			'skipped' => $skips,
			'materializes' => $willAdd,
		];
	}

	/** @return array<string,mixed>|null */
	public function current(WorkspaceContext $context, string $assetUuid): ?array {
		$asset = $this->assets->find($context, $assetUuid);
		$row = $this->repository->findInstallationForAsset($context->workspace()->getId(), $asset->getId());
		return $row === null ? null : $this->installationToApi($context, $row, $asset->getUuid());
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	public function install(WorkspaceContext $context, string $assetUuid, string $installationUuid, array $input): array {
		$installationUuid = strtolower(trim($installationUuid, " \n\r\t\v\0"));
		if (!UuidGenerator::isValid($installationUuid)) {
			throw new ValidationException('installationUuid must be an RFC 4122 version 4 UUID');
		}
		$asset = $this->assets->find($context, $assetUuid);
		$v = $this->validator->validate($input);
		$profile = $v['profile'];
		$source = $this->catalog->classify($profile, $v['contentHash']);

		$byUuid = $this->repository->findInstallationByUuid($context->workspace()->getId(), $installationUuid);
		if ($byUuid !== null) {
			if ((int)$byUuid['asset_id'] === $asset->getId()
				&& $byUuid['profile_key'] === $profile['id']
				&& $byUuid['profile_version'] === $profile['version']
				&& hash_equals((string)$byUuid['content_hash'], $v['contentHash'])) {
				return $this->installationToApi($context, $byUuid, $asset->getUuid());
			}
			throw new RevisionConflictException('The supplied installation UUID already exists with different data');
		}

		$preview = $this->preview($context, $assetUuid, $profile);
		if (!$preview['installable']) {
			$reason = $preview['conflicts'][0] ?? ($preview['warnings'][0] ?? 'Profile is not applicable to this asset');
			throw new ValidationException((string)$reason);
		}

		$workspaceId = $context->workspace()->getId();
		$now = $this->timeFactory->getTime();
		$profileId = $this->profileIdentity($workspaceId, $profile['id'], $source, $now);
		$revisionId = $this->profileRevision($workspaceId, $profileId, $profile, $v['contentHash'], $v['canonicalJson'], $now);
		$assetProfileId = $this->repository->insertInstallation($workspaceId, $asset->getId(), $revisionId, $installationUuid, $now);

		$this->materialize($context, $asset, $profile, $assetProfileId, ['type' => 'profile', 'reference' => $profile['id'] . '@' . $profile['version']], $now);

		$updated = $this->assets->update($context, $asset->getUuid(), $asset->getRevision(), [
			'profileKey' => $profile['id'],
			'profileVersion' => $profile['version'],
		]);
		$this->journal->record(
			$workspaceId,
			'profile_installation',
			$installationUuid,
			'upsert',
			1,
			$now,
			'profile.installed',
			['profileKey' => $profile['id'], 'profileVersion' => $profile['version'], 'contentHash' => $v['contentHash']],
		);

		$row = $this->repository->findInstallationForAsset($workspaceId, $updated->getId());
		if ($row === null) {
			throw new \LogicException('Profile installation disappeared inside its transaction');
		}
		return $this->installationToApi($context, $row, $updated->getUuid());
	}

	/**
	 * Create the ordinary records a validated profile describes. With an
	 * installation id the source keys are bound to the created records;
	 * without one (copying an item's setup) nothing is bound.
	 *
	 * @param array<string,mixed> $profile validated profile
	 * @param array{type:string,reference:string}|null $specSource
	 * @return array<string,int>
	 */
	public function materialize(WorkspaceContext $context, Asset $asset, array $profile, ?int $assetProfileId, ?array $specSource, int $now): array {
		$partIds = $this->materializeParts($context, $assetProfileId, $profile['parts']);
		$componentUuids = $this->materializeComponents($context, $asset, $assetProfileId, $profile['components']);
		$meterUuids = $this->materializeMeters($context, $asset, $assetProfileId, $profile['meters']);
		$groupUuids = $this->materializeGroups($context, $asset, $assetProfileId, $profile['workGroups']);
		$definitionUuids = $this->materializeDefinitions($context, $asset, $assetProfileId, $profile['workDefinitions'], $componentUuids, $meterUuids, $groupUuids);
		$this->materializeCompatibility($context, $asset, $assetProfileId, $profile, $partIds, $componentUuids, $definitionUuids, $now);
		$specifications = $this->materializeSpecifications($context, $asset, $assetProfileId, $profile['specifications'] ?? [], $componentUuids, $specSource);
		$regimes = $this->materializeFuel($context, $asset, $assetProfileId, $profile['fuel'] ?? null);
		return [
			'meters' => count($meterUuids),
			'components' => array_sum(array_map('count', $componentUuids)),
			'parts' => count($partIds),
			'workGroups' => count($groupUuids),
			'workDefinitions' => count($definitionUuids),
			'specifications' => $specifications,
			'fuelRegimes' => $regimes,
		];
	}

	/** @param array{origin:string,trustState:string} $source */
	private function profileIdentity(int $workspaceId, string $profileKey, array $source, int $now): int {
		$existing = $this->repository->findProfile($workspaceId, $profileKey);
		if ($existing !== null) {
			if ($existing['origin'] !== $source['origin'] || $existing['trust_state'] !== $source['trustState']) {
				throw new RevisionConflictException('Profile identity already exists with a different origin or trust state');
			}
			return (int)$existing['id'];
		}
		return $this->repository->insertProfile($workspaceId, $profileKey, $source['origin'], $source['trustState'], $now);
	}

	/** @param array<string,mixed> $profile */
	private function profileRevision(int $workspaceId, int $profileId, array $profile, string $hash, string $json, int $now): int {
		$existing = $this->repository->findRevision($workspaceId, $profileId, $profile['version']);
		if ($existing !== null) {
			if (!hash_equals((string)$existing['content_hash'], $hash)) {
				throw new RevisionConflictException('Profile version already exists with different content');
			}
			return (int)$existing['id'];
		}
		return $this->repository->insertRevision($workspaceId, $profileId, $profile, $hash, $json, $now);
	}

	/** @param list<array<string,mixed>> $templates @return array<string,list<string>> */
	private function materializeComponents(WorkspaceContext $context, Asset $asset, ?int $assetProfileId, array $templates): array {
		$byKey = [];
		foreach ($templates as $template) $byKey[$template['key']] = $template;
		$created = [];
		$creating = [];
		$createKey = function (string $key) use (&$createKey, &$created, &$creating, $byKey, $context, $asset, $assetProfileId): array {
			if (isset($created[$key])) return $created[$key];
			if (isset($creating[$key])) throw new \LogicException('Validated component cycle reached materialization');
			$creating[$key] = true;
			$template = $byKey[$key] ?? throw new \LogicException('Validated component reference disappeared');
			$parentUuid = null;
			if (isset($template['parentKey'])) {
				$parents = $createKey($template['parentKey']);
				$parentUuid = $parents[0] ?? throw new \LogicException('Validated parent failed to materialize');
			}
			$uuids = [];
			for ($ordinal = 1; $ordinal <= $template['quantity']; ++$ordinal) {
				$name = $template['quantity'] > 1 ? $template['name'] . ' ' . $ordinal : $template['name'];
				$row = $this->components->create($context, $asset->getUuid(), [
					'uuid' => $this->uuidGenerator->generate(),
					'parentUuid' => $parentUuid,
					'type' => $template['key'],
					'name' => $name,
					'notes' => $template['notes'] ?? null,
					'status' => $template['enabledByDefault'] ? 'active' : 'suppressed',
				]);
				$uuids[] = $row->getUuid();
				$this->bind($context, $assetProfileId, 'component', $template['key'], $ordinal, $row->getUuid());
			}
			unset($creating[$key]);
			return $created[$key] = $uuids;
		};
		foreach (array_keys($byKey) as $key) $createKey($key);
		return $created;
	}

	/** @param list<array<string,mixed>> $templates @return array<string,string> */
	private function materializeMeters(WorkspaceContext $context, Asset $asset, ?int $assetProfileId, array $templates): array {
		$existing = [];
		foreach ($this->meters->list($context, $asset->getUuid()) as $row) {
			$existing[$row['key']] = $row['uuid'];
		}
		$created = [];
		foreach ($templates as $t) {
			if (isset($existing[$t['key']])) {
				$created[$t['key']] = $existing[$t['key']];
				continue;
			}
			$row = $this->meters->create($context, $asset->getUuid(), [
				'uuid' => $this->uuidGenerator->generate(),
				'key' => $t['key'],
				'name' => $t['name'],
				'dimension' => $t['dimension'],
				'displayUnit' => $t['displayUnit'],
				'monotonic' => $t['monotonic'],
			]);
			$created[$t['key']] = $row['uuid'];
			$this->bind($context, $assetProfileId, 'meter', $t['key'], 1, $row['uuid']);
		}
		return $created;
	}

	/** @param list<array<string,mixed>> $templates @return array<string,string> */
	private function materializeGroups(WorkspaceContext $context, Asset $asset, ?int $assetProfileId, array $templates): array {
		$existing = [];
		foreach ($this->groups->list($context, $asset->getUuid()) as $row) {
			$existing[$row['key']] = $row['uuid'];
		}
		$created = [];
		foreach ($templates as $t) {
			if (isset($existing[$t['key']])) {
				$created[$t['key']] = $existing[$t['key']];
				continue;
			}
			$payload = ['uuid' => $this->uuidGenerator->generate(), 'key' => $t['key'], 'name' => $t['name'], 'sortOrder' => $t['sortOrder']];
			if (isset($t['description'])) {
				$payload['description'] = $t['description'];
			}
			$row = $this->groups->create($context, $asset->getUuid(), $payload);
			$created[$t['key']] = $row['uuid'];
			$this->bind($context, $assetProfileId, 'work_group', $t['key'], 1, $row['uuid']);
		}
		return $created;
	}

	/** @param list<array<string,mixed>> $templates @param array<string,list<string>> $componentUuids @param array<string,string> $meterUuids @param array<string,string> $groupUuids */
	private function materializeDefinitions(WorkspaceContext $context, Asset $asset, ?int $assetProfileId, array $templates, array $componentUuids, array $meterUuids, array $groupUuids): array {
		$existing = [];
		foreach ($this->definitions->list($context, $asset->getUuid()) as $row) {
			$existing[$row['key']] = $row['uuid'];
		}
		$created = [];
		foreach ($templates as $t) {
			if (isset($existing[$t['key']])) {
				$created[$t['key']] = $existing[$t['key']];
				continue;
			}
			$payload = [
				'uuid' => $this->uuidGenerator->generate(),
				'key' => $t['key'],
				'title' => $t['title'],
				'kind' => $t['kind'],
				'status' => $t['enabledByDefault'] ? 'active' : 'suppressed',
				'schedule' => $this->runtimeSchedule($t['schedule'], $meterUuids),
			];
			if (isset($t['groupKey'])) {
				$payload['groupUuid'] = $groupUuids[$t['groupKey']];
			}
			if (isset($t['componentKey'])) {
				$payload['componentUuid'] = $componentUuids[$t['componentKey']][0];
			}
			if (isset($t['instructions'])) {
				$payload['instructions'] = $t['instructions'];
			}
			if (isset($t['notes'])) {
				$payload['notes'] = $t['notes'];
			}
			$row = $this->definitions->create($context, $asset->getUuid(), $payload);
			$this->bind($context, $assetProfileId, 'work_definition', $t['key'], 1, $row['uuid']);
			$created[$t['key']] = $row['uuid'];
		}
		return $created;
	}

	/**
	 * Profile parts converge on the canonical workspace catalog by identity.
	 *
	 * @param list<array<string,mixed>> $templates
	 * @return array<string,int> part key => canonical part id
	 */
	private function materializeParts(WorkspaceContext $context, ?int $assetProfileId, array $templates): array {
		$ids = [];
		foreach ($templates as $t) {
			$row = $this->parts->ensure($context, $this->uuidGenerator->generate(), $t['manufacturer'], $t['partNumber'], $t['description'])['row'];
			$ids[$t['key']] = (int)$row['id'];
			$this->bind($context, $assetProfileId, 'part', $t['key'], 1, (string)$row['uuid']);
			foreach ($t['offers'] as $j => $offer) {
				$linkUuid = $this->links->ensureForPart($context, (int)$row['id'], $offer['label'], $offer['url']);
				$this->bind($context, $assetProfileId, 'offer', $t['key'], $j + 1, $linkUuid);
			}
		}
		return $ids;
	}

	/**
	 * @param array<string,mixed> $profile
	 * @param array<string,int> $partIds
	 * @param array<string,list<string>> $componentUuids
	 * @param array<string,string> $definitionUuids
	 */
	private function materializeCompatibility(WorkspaceContext $context, Asset $asset, ?int $assetProfileId, array $profile, array $partIds, array $componentUuids, array $definitionUuids, int $now): void {
		$workspaceId = $context->workspace()->getId();
		foreach ($profile['components'] as $c) {
			foreach ($componentUuids[$c['key']] ?? [] as $componentUuid) {
				foreach ($c['compatiblePartKeys'] as $partKey) {
					$this->compatibility->insert($workspaceId, $asset->getId(), $partIds[$partKey], 'component', $componentUuid, $assetProfileId, $now);
				}
			}
		}
		foreach ($profile['workDefinitions'] as $d) {
			foreach ($d['compatiblePartKeys'] as $partKey) {
				$this->compatibility->insert($workspaceId, $asset->getId(), $partIds[$partKey], 'work_definition', $definitionUuids[$d['key']], $assetProfileId, $now);
			}
		}
	}

	/**
	 * Fail closed rather than discard or merge profile part facts.
	 *
	 * @param list<array<string,mixed>> $parts
	 * @return list<string>
	 */
	private function partConflicts(array $parts): array {
		$out = [];
		$identities = [];
		foreach ($parts as $part) {
			$identity = $this->parts->identityHash($part['manufacturer'], $part['partNumber']);
			if (isset($identities[$identity])) {
				$out[] = 'Profile parts ' . $identities[$identity] . ' and ' . $part['key'] . ' resolve to the same canonical part identity';
			}
			$identities[$identity] = $part['key'];
			if ($part['offers'] !== [] && !$this->outsideLinks->enabled()) {
				$out[] = 'Profile part ' . $part['key'] . ' carries store offers, but ' . lcfirst(OutsideLinkSettings::DISABLED_MESSAGE);
			}
		}
		return $out;
	}

	private function bind(WorkspaceContext $context, ?int $assetProfileId, string $sourceType, string $sourceKey, int $ordinal, string $targetUuid): void {
		if ($assetProfileId !== null) {
			$this->repository->insertBinding($context->workspace()->getId(), $assetProfileId, $sourceType, $sourceKey, $ordinal, $targetUuid);
		}
	}

	/**
	 * @param list<array<string,mixed>> $templates
	 * @param array<string,list<string>> $componentUuids
	 * @param array{type:string,reference:string}|null $source
	 */
	private function materializeSpecifications(WorkspaceContext $context, Asset $asset, ?int $assetProfileId, array $templates, array $componentUuids, ?array $source): int {
		$count = 0;
		foreach ($templates as $i => $t) {
			$targets = isset($t['componentKey']) ? ($componentUuids[$t['componentKey']] ?? []) : [null];
			foreach ($targets as $ordinal => $componentUuid) {
				$payload = ['uuid' => $this->uuidGenerator->generate(), 'key' => $t['key'], 'label' => $t['label'], 'value' => $t['value']];
				if ($componentUuid !== null) $payload['componentUuid'] = $componentUuid;
				if (isset($t['unit'])) $payload['unit'] = $t['unit'];
				if (isset($t['regime'])) $payload['regime'] = $t['regime'];
				if ($source !== null) $payload['source'] = $source;
				$spec = $this->specifications->create($context, $asset->getUuid(), $payload);
				$this->bind($context, $assetProfileId, 'specification', $t['key'] . (isset($t['componentKey']) ? '@' . $t['componentKey'] : ''), $ordinal + 1, $spec->getUuid());
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Fuel settings apply only while the item still has the defaults; regimes
	 * are added, and the profile's default only wins on an item without
	 * regimes, so existing choices are never overwritten.
	 *
	 * @param array<string,mixed>|null $fuel
	 */
	private function materializeFuel(WorkspaceContext $context, Asset $asset, ?int $assetProfileId, ?array $fuel): int {
		if ($fuel === null) {
			return 0;
		}
		if (($fuel['settings'] ?? []) !== []) {
			$current = $this->fuel->settings($context, $asset->getUuid());
			if ((int)$current['revision'] === 0) {
				$this->fuel->updateSettings($context, $asset->getUuid(), 0, $fuel['settings']);
			}
		}
		$existingNames = [];
		foreach ($this->fuel->regimes($context, $asset->getUuid()) as $existing) {
			$existingNames[mb_strtolower((string)$existing['name'])] = true;
		}
		$hadRegimes = $existingNames !== [];
		$created = 0;
		foreach ($fuel['regimes'] as $r) {
			if (isset($existingNames[mb_strtolower($r['name'])])) {
				continue;
			}
			$row = $this->fuel->createRegime($context, $asset->getUuid(), [
				'uuid' => $this->uuidGenerator->generate(),
				'name' => $r['name'],
				'isDefault' => !$hadRegimes && $r['isDefault'],
			]);
			$this->bind($context, $assetProfileId, 'fuel_regime', $r['key'], 1, (string)$row['uuid']);
			$existingNames[mb_strtolower($r['name'])] = true;
			$created++;
			$hadRegimes = true;
		}
		return $created;
	}

	/** @param array<string,mixed> $profile @return list<string> */
	private function notices(WorkspaceContext $context, Asset $asset, array $profile): array {
		$out = [];
		if (($profile['fuel']['settings'] ?? []) !== [] && (int)$this->fuel->settings($context, $asset->getUuid())['revision'] !== 0) {
			$out[] = 'The item already has its own fuel settings; the profile\'s fuel settings are not applied';
		}
		return $out;
	}

	/** @param array<string,string> $meterUuids */
	private function runtimeSchedule(string|array $schedule, array $meterUuids): string|array {
		if ($schedule === 'none') return 'none';
		$rules=[];foreach($schedule['rules'] as $r){if($r['type']==='meter'){$rules[]=['type'=>'meter','meterUuid'=>$meterUuids[$r['meterKey']],'interval'=>$r['interval']];}else{$rules[]=$r;}}
		return ['combination'=>'any','rules'=>$rules];
	}

	/** @param array<string,mixed> $profile @return list<string> */
	private function conflicts(WorkspaceContext $context, Asset $asset, array $profile): array {
		$out=[];$workspaceId=$context->workspace()->getId();
		if($this->repository->findInstallationForAsset($workspaceId,$asset->getId())!==null)$out[]='Asset already has a materialized profile installation; profile upgrades are a later explicit-diff workflow';
		if($asset->getProfileKey()!==null||$asset->getProfileVersion()!==null)$out[]='Asset already carries profile metadata and cannot be adopted silently';
		$out=array_merge($out,$this->setupConflicts($context,$asset,$profile));
		return array_values(array_unique($out));
	}

	/**
	 * Conflicts that also block copying a setup between items.
	 *
	 * @param array<string,mixed> $profile
	 * @return list<string>
	 */
	/**
	 * Hard conflicts that still block install/copy. Overlapping meter, group,
	 * work-definition and regime keys are no longer hard conflicts: they are
	 * skipped (or reused) and reported through setupSkips()/preview.
	 *
	 * @param array<string,mixed> $profile
	 * @return list<string>
	 */
	public function setupConflicts(WorkspaceContext $context, Asset $asset, array $profile): array {
		return $this->partConflicts($profile['parts']);
	}

	/**
	 * Keys already present on the asset that will be skipped on apply.
	 *
	 * @param array<string,mixed> $profile
	 * @return list<string>
	 */
	public function setupSkips(WorkspaceContext $context, Asset $asset, array $profile): array {
		$out = [];
		$meterKeys = array_fill_keys(array_map(static fn (array $i): string => $i['key'], $this->meters->list($context, $asset->getUuid())), true);
		$groupKeys = array_fill_keys(array_map(static fn (array $i): string => $i['key'], $this->groups->list($context, $asset->getUuid())), true);
		$defKeys = array_fill_keys(array_map(static fn (array $i): string => $i['key'], $this->definitions->list($context, $asset->getUuid())), true);
		foreach ($profile['meters'] as $i) {
			if (isset($meterKeys[$i['key']])) {
				$out[] = 'Meter already present, skipped: ' . $i['key'];
			}
		}
		foreach ($profile['workGroups'] as $i) {
			if (isset($groupKeys[$i['key']])) {
				$out[] = 'Task group already present, skipped: ' . $i['key'];
			}
		}
		foreach ($profile['workDefinitions'] as $i) {
			if (isset($defKeys[$i['key']])) {
				$out[] = 'Task already present, skipped: ' . $i['key'];
			}
		}
		$regimeNames = [];
		foreach ($this->fuel->regimes($context, $asset->getUuid()) as $r) {
			$regimeNames[mb_strtolower((string)$r['name'])] = true;
		}
		foreach ($profile['fuel']['regimes'] ?? [] as $r) {
			if (isset($regimeNames[mb_strtolower($r['name'])])) {
				$out[] = 'Fuel regime already present, skipped: ' . $r['name'];
			}
		}
		return $out;
	}

	/**
	 * Counts of profile rows that will actually be created (excluding skips).
	 *
	 * @param array<string,mixed> $profile
	 * @return array<string,int>
	 */
	public function setupWillAdd(WorkspaceContext $context, Asset $asset, array $profile): array {
		$meterKeys = array_fill_keys(array_map(static fn (array $i): string => $i['key'], $this->meters->list($context, $asset->getUuid())), true);
		$groupKeys = array_fill_keys(array_map(static fn (array $i): string => $i['key'], $this->groups->list($context, $asset->getUuid())), true);
		$defKeys = array_fill_keys(array_map(static fn (array $i): string => $i['key'], $this->definitions->list($context, $asset->getUuid())), true);
		$regimeNames = [];
		foreach ($this->fuel->regimes($context, $asset->getUuid()) as $r) {
			$regimeNames[mb_strtolower((string)$r['name'])] = true;
		}
		$meters = 0;
		foreach ($profile['meters'] as $i) {
			if (!isset($meterKeys[$i['key']])) {
				$meters++;
			}
		}
		$groups = 0;
		foreach ($profile['workGroups'] as $i) {
			if (!isset($groupKeys[$i['key']])) {
				$groups++;
			}
		}
		$defs = 0;
		foreach ($profile['workDefinitions'] as $i) {
			if (!isset($defKeys[$i['key']])) {
				$defs++;
			}
		}
		$regimes = 0;
		foreach ($profile['fuel']['regimes'] ?? [] as $r) {
			if (!isset($regimeNames[mb_strtolower($r['name'])])) {
				$regimes++;
			}
		}
		return [
			'meters' => $meters,
			'workGroups' => $groups,
			'workDefinitions' => $defs,
			'components' => count($profile['components']),
			'componentTemplates' => count($profile['components']),
			'parts' => count($profile['parts']),
			'specifications' => count($profile['specifications'] ?? []),
			'fuelRegimes' => $regimes,
		];
	}

	/** @param array<string,mixed> $profile @param list<string> $warnings */
	private function applicable(Asset $asset,array $profile,array &$warnings):bool{
		$app=$profile['applicability'];$ok=true;
		if($profile['category']!==$asset->getCategoryKey()&&$profile['category']!==$asset->getAssetClass()){$ok=false;$warnings[]='Profile category does not match the asset category/class';}
		if(isset($app['manufacturer'])&&strcasecmp((string)$asset->getManufacturer(),$app['manufacturer'])!==0){$ok=false;$warnings[]='Profile manufacturer does not match the asset';}
		if(isset($app['model'])&&strcasecmp((string)$asset->getModel(),$app['model'])!==0){$ok=false;$warnings[]='Profile model does not match the asset';}
		$year=$asset->getModelYear();if(isset($app['yearFrom'])&&($year===null||$year<$app['yearFrom'])){$ok=false;$warnings[]='Asset model year is before or unknown for the profile applicability range';}if(isset($app['yearTo'])&&($year===null||$year>$app['yearTo'])){$ok=false;$warnings[]='Asset model year is after or unknown for the profile applicability range';}
		return $ok;
	}

	/** @param array<string,mixed> $profile @param array<string,int> $summary @param array{origin:string,trustState:string} $source @return array<string,mixed> */
	private function metadata(array $profile,string $hash,array $summary,array $source):array{return ['id'=>$profile['id'],'version'=>$profile['version'],'name'=>$profile['name'],'category'=>$profile['category'],'description'=>$profile['description'],'dataLicense'=>$profile['dataLicense'],'provenance'=>$profile['provenance'],'applicability'=>$profile['applicability'],'contentHash'=>$hash,'summary'=>$summary,'origin'=>$source['origin'],'trustState'=>$source['trustState']];}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function installationToApi(WorkspaceContext $context,array $row,string $assetUuid):array{$bindings=array_map(static fn(array $b):array=>['sourceType'=>(string)$b['source_type'],'sourceKey'=>(string)$b['source_key'],'ordinal'=>(int)$b['source_ordinal'],'targetUuid'=>(string)$b['target_uuid']],$this->repository->findBindings($context->workspace()->getId(),(int)$row['id']));return ['installationUuid'=>(string)$row['installation_uuid'],'assetUuid'=>$assetUuid,'profile'=>['id'=>(string)$row['profile_key'],'version'=>(string)$row['profile_version'],'contentHash'=>(string)$row['content_hash'],'origin'=>(string)$row['origin'],'trustState'=>(string)$row['trust_state'],'dataLicense'=>(string)$row['data_license'],'provenance'=>['author'=>(string)$row['author_name'],'sourceUrl'=>(string)$row['source_url']===''?null:(string)$row['source_url'],'sourceRevision'=>$row['source_revision']===null?null:(string)$row['source_revision']]],'installedAt'=>gmdate('Y-m-d\TH:i:s\Z',(int)$row['installed_at']),'bindings'=>$bindings];}
}
