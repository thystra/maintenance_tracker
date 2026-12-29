<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Controller;

use OCA\MaintenanceTracker\Service\AuthorizationCatalog;
use OCA\MaintenanceTracker\Service\CurrentUser;
use OCA\MaintenanceTracker\Service\EditPolicyService;
use OCA\MaintenanceTracker\Service\WorkspaceService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

final class EditPolicyController extends OCSController {
	use OcsErrorMapping;

	public function __construct(
		string $appName,
		IRequest $request,
		private CurrentUser $currentUser,
		private WorkspaceService $workspaces,
		private EditPolicyService $service,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get workspace edit-history policy
	 *
	 * @param string|null $workspace UUID of the workspace; defaults to the caller's personal workspace
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>
	 *
	 * 200: Policy returned
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/edit-policy')]
	public function show(?string $workspace = null): DataResponse {
		return $this->run(
			AuthorizationCatalog::ACTIVITY_READ,
			$workspace,
			fn ($context): DataResponse => new DataResponse([
				'workspace' => $context->workspace()->getUuid(),
				'policy' => $this->service->get($context),
			]),
		);
	}

	/**
	 * Update workspace edit-history policy
	 *
	 * @param int $expectedRevision Revision the client last read (0 before first change)
	 * @param array<string, mixed> $policy Fields: mode (always, within_days, never), windowDays
	 * @param string|null $workspace UUID of the workspace; defaults to the caller's personal workspace
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>
	 *
	 * 200: Policy updated
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/edit-policy')]
	public function update(int $expectedRevision, array $policy, ?string $workspace = null): DataResponse {
		return $this->run(
			AuthorizationCatalog::INVENTORY_MANAGE,
			$workspace,
			fn ($context): DataResponse => new DataResponse([
				'workspace' => $context->workspace()->getUuid(),
				'policy' => $this->service->update($context, $expectedRevision, $policy),
			]),
		);
	}
}
