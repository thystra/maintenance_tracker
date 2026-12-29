<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Controller;

use OCA\MaintenanceTracker\Service\AuthorizationCatalog;
use OCA\MaintenanceTracker\Service\CurrentUser;
use OCA\MaintenanceTracker\Service\EditHistoryService;
use OCA\MaintenanceTracker\Service\WorkspaceService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

final class EditHistoryController extends OCSController {
	use OcsErrorMapping;

	public function __construct(
		string $appName,
		IRequest $request,
		private CurrentUser $currentUser,
		private WorkspaceService $workspaces,
		private EditHistoryService $service,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List field-level edit history for a log entry
	 *
	 * @param string $entityType Entity type (activity, fuel, or cost)
	 * @param string $entityUuid UUID of the entry
	 * @param int $limit Maximum number of edit records to return
	 * @param string|null $workspace UUID of the workspace; defaults to the caller's personal workspace
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>
	 *
	 * 200: Edit history returned
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/edit-history/{entityType}/{entityUuid}')]
	public function index(string $entityType, string $entityUuid, int $limit = 100, ?string $workspace = null): DataResponse {
		return $this->run(
			AuthorizationCatalog::ACTIVITY_READ,
			$workspace,
			fn ($context): DataResponse => new DataResponse([
				'workspace' => $context->workspace()->getUuid(),
				'entityType' => $entityType,
				'entityUuid' => $entityUuid,
				'items' => $this->service->list($context, $entityType, $entityUuid, $limit),
			]),
		);
	}
}
