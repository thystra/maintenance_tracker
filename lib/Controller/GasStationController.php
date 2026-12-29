<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MaintenanceTracker\Controller;

use OCA\MaintenanceTracker\Service\AuthorizationCatalog;
use OCA\MaintenanceTracker\Service\CurrentUser;
use OCA\MaintenanceTracker\Service\GasStationPolicy;
use OCA\MaintenanceTracker\Service\GasStationService;
use OCA\MaintenanceTracker\Service\WorkspaceService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

final class GasStationController extends OCSController {
	use OcsErrorMapping;

	public function __construct(
		string $appName,
		IRequest $request,
		private CurrentUser $currentUser,
		private WorkspaceService $workspaces,
		private GasStationService $service,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * List or search gas stations
	 *
	 * @param string|null $q Optional case-insensitive name search query
	 * @param string|null $workspace UUID of the workspace; defaults to the caller's personal workspace
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>
	 *
	 * 200: Gas stations returned
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/gas-stations')]
	public function index(?string $q = null, ?string $workspace = null): DataResponse {
		return $this->run(
			AuthorizationCatalog::ACTIVITY_READ,
			$workspace,
			fn ($context): DataResponse => new DataResponse([
				'workspace' => $context->workspace()->getUuid(),
				'items' => $this->service->list($context, $q),
			]),
		);
	}

	/**
	 * Find the nearest gas station within a radius
	 *
	 * @param float $lat Latitude in decimal degrees
	 * @param float $lon Longitude in decimal degrees
	 * @param float $radiusMeters Search radius in meters (default 100)
	 * @param string|null $workspace UUID of the workspace; defaults to the caller's personal workspace
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>
	 *
	 * 200: Nearest station lookup returned
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/gas-stations/nearest')]
	public function nearest(float $lat, float $lon, float $radiusMeters = GasStationPolicy::DEFAULT_RADIUS_METERS, ?string $workspace = null): DataResponse {
		return $this->run(
			AuthorizationCatalog::ACTIVITY_READ,
			$workspace,
			fn ($context): DataResponse => new DataResponse($this->service->nearest($context, $lat, $lon, $radiusMeters)),
		);
	}

	/**
	 * Detect EXIF GPS coordinates from an uploaded receipt photo and match the nearest station
	 *
	 * @param float $radiusMeters Search radius in meters (default 100)
	 * @param string|null $workspace UUID of the workspace; defaults to the caller's personal workspace
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>
	 *
	 * 200: EXIF GPS lookup completed
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/gas-stations/detect-exif')]
	public function detectExif(float $radiusMeters = GasStationPolicy::DEFAULT_RADIUS_METERS, ?string $workspace = null): DataResponse {
		$file = $this->request->getUploadedFile('file');
		$bytes = '';
		if (is_array($file) && isset($file['tmp_name']) && is_string($file['tmp_name']) && is_uploaded_file($file['tmp_name'])) {
			$raw = @file_get_contents($file['tmp_name']);
			if (is_string($raw)) {
				$bytes = $raw;
			}
		}
		$coords = GasStationPolicy::extractExifGpsFromBytes($bytes);
		return $this->run(
			AuthorizationCatalog::ACTIVITY_CREATE,
			$workspace,
			function ($context) use ($coords, $radiusMeters): DataResponse {
				if ($coords === null) {
					return new DataResponse(['latitude' => null, 'longitude' => null, 'station' => null, 'distanceMeters' => null]);
				}
				$match = $this->service->nearest($context, $coords['latitude'], $coords['longitude'], $radiusMeters);
				return new DataResponse([
					'latitude' => $coords['latitude'],
					'longitude' => $coords['longitude'],
					'station' => $match['station'],
					'distanceMeters' => $match['distanceMeters'],
				]);
			},
		);
	}

	/**
	 * Get one gas station
	 *
	 * @param string $uuid UUID of the gas station
	 * @param string|null $workspace UUID of the workspace; defaults to the caller's personal workspace
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>
	 *
	 * 200: Gas station returned
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/gas-stations/{uuid}')]
	public function show(string $uuid, ?string $workspace = null): DataResponse {
		return $this->run(
			AuthorizationCatalog::ACTIVITY_READ,
			$workspace,
			fn ($context): DataResponse => new DataResponse($this->service->show($context, $uuid)),
		);
	}

	/**
	 * Create a gas station
	 *
	 * @param array<string, mixed> $station Station fields: name, address, phone, latitude, longitude, notes
	 * @param string|null $workspace UUID of the workspace; defaults to the caller's personal workspace
	 * @return DataResponse<Http::STATUS_CREATED, array<string, mixed>, array{}>
	 *
	 * 201: Gas station created
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/gas-stations')]
	public function create(array $station, ?string $workspace = null): DataResponse {
		return $this->run(
			AuthorizationCatalog::ACTIVITY_CREATE,
			$workspace,
			fn ($context): DataResponse => new DataResponse($this->service->create($context, $station), Http::STATUS_CREATED),
		);
	}

	/**
	 * Update a gas station
	 *
	 * @param string $uuid UUID of the gas station
	 * @param int $expectedRevision Revision the client last read
	 * @param array<string, mixed> $station Fields to change
	 * @param string|null $workspace UUID of the workspace; defaults to the caller's personal workspace
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>
	 *
	 * 200: Gas station updated
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PATCH', url: '/api/v1/gas-stations/{uuid}')]
	public function update(string $uuid, int $expectedRevision, array $station, ?string $workspace = null): DataResponse {
		return $this->run(
			AuthorizationCatalog::INVENTORY_MANAGE,
			$workspace,
			fn ($context): DataResponse => new DataResponse($this->service->update($context, $uuid, $expectedRevision, $station)),
		);
	}

	/**
	 * Archive (soft-delete) a gas station
	 *
	 * @param string $uuid UUID of the gas station
	 * @param int $expectedRevision Revision the client last read
	 * @param string|null $workspace UUID of the workspace; defaults to the caller's personal workspace
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>
	 *
	 * 200: Gas station archived
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/gas-stations/{uuid}')]
	public function destroy(string $uuid, int $expectedRevision, ?string $workspace = null): DataResponse {
		return $this->run(
			AuthorizationCatalog::INVENTORY_MANAGE,
			$workspace,
			fn ($context): DataResponse => new DataResponse($this->service->archive($context, $uuid, $expectedRevision)),
		);
	}
}
