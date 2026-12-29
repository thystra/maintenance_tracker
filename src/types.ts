/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

export type AssetStatus = 'active' | 'suppressed' | 'retired'
export type AssetClass = 'vehicle' | 'trailer' | 'building' | 'equipment' | 'appliance' | 'system' | 'tool' | 'medical_device' | 'location' | 'other'

export interface Asset {
	uuid: string
	category: string
	assetClass: AssetClass
	name: string
	manufacturer: string | null
	model: string | null
	modelYear: number | null
	serialNumber: string | null
	notes: string | null
	status: AssetStatus
	profile: { key: string, version: string } | null
	acquiredOn: string | null
	purchasePrice: { minor: number, currency: string } | null
	revision: number
	createdAt: string
	updatedAt: string
	deletedAt: string | null
}

export interface AssetList { workspace: string, items: Asset[], nextCursor: string | null }
export interface CreateAsset { uuid?: string, category: string, assetClass?: AssetClass | null, name: string, manufacturer?: string | null, model?: string | null, modelYear?: number | null, serialNumber?: string | null, notes?: string | null }

export interface Category { uuid: string | null, key: string, name: string, defaultAssetClass: AssetClass, description: string | null, builtIn: boolean, revision: number | null }
export interface CategoryList { workspace: string, items: Category[] }
export interface CreateCategory { uuid?: string, key: string, name: string, defaultAssetClass: AssetClass, description?: string | null }

export interface Component { uuid: string, parentUuid: string | null, type: string, name: string, manufacturer: string | null, model: string | null, partNumber: string | null, serialNumber: string | null, notes: string | null, status: AssetStatus, revision: number }
export interface ComponentList { items: Component[] }
export interface CreateComponent { uuid?: string, parentUuid?: string | null, type?: string, name: string, manufacturer?: string | null, model?: string | null, partNumber?: string | null, serialNumber?: string | null, notes?: string | null }

export interface SpecificationSource { type: string, reference: string | null }
export interface Specification { uuid: string, componentUuid: string | null, key: string, label: string, value: unknown, unit: string | null, regime: string | null, source: SpecificationSource | null, revision: number }
export interface SpecificationList { items: Specification[] }
export interface CreateSpecification { uuid?: string, componentUuid?: string | null, key: string, label: string, value: unknown, unit?: string | null, regime?: string | null, source?: SpecificationSource | null }

export interface Capabilities { app: string, appVersion: string, apiVersion: string, apiStability: 'experimental', features: string[] }

export interface AssetReference {
	uuid: string
	name: string
	assetClass: AssetClass
	archived: boolean
}

export interface RelationshipType {
	key: string
	label: string
	inverseKey: string
	inverseLabel: string
	symmetric: boolean
	sourceClasses: AssetClass[]
	targetClasses: AssetClass[]
}

export interface RelationshipTypeList { items: RelationshipType[] }

export interface Relationship {
	uuid: string
	type: string
	label: string
	inverseType: string
	inverseLabel: string
	sourceAsset: AssetReference
	targetAsset: AssetReference
	context: string | null
	isDefault: boolean
	notes: string | null
	revision: number
	createdAt: string
	updatedAt: string
	deletedAt: string | null
}

export interface RelationshipList { workspace: string, items: Relationship[] }
export interface CreateRelationship {
	uuid?: string
	sourceAssetUuid: string
	targetAssetUuid: string
	type: string
	context?: string | null
	isDefault?: boolean
	notes?: string | null
}

export interface Assignment {
	uuid: string
	type: string
	label: string
	inverseType: string
	inverseLabel: string
	sourceAsset: AssetReference
	targetAsset: AssetReference
	context: string | null
	isPrimary: boolean
	effectiveFrom: string
	effectiveUntil: string | null
	notes: string | null
	revision: number
	createdAt: string
	updatedAt: string
	deletedAt: string | null
}

export interface AssignmentList { workspace: string, items: Assignment[] }
export interface CreateAssignment {
	uuid?: string
	sourceAssetUuid: string
	targetAssetUuid: string
	type: string
	context?: string | null
	isPrimary?: boolean
	effectiveFrom: string
	effectiveUntil?: string | null
	notes?: string | null
}

export type MeterDimension = 'distance' | 'runtime' | 'usage_count'
export interface Meter {
	uuid: string
	componentUuid: string | null
	key: string
	name: string
	dimension: MeterDimension
	canonicalUnit: 'mm' | 's' | 'count'
	displayUnit: string
	monotonic: boolean
	revision: number
	createdAt: string
	updatedAt: string
	deletedAt: string | null
}
export interface MeterList { workspace: string, items: Meter[] }
export interface CreateMeter { uuid?: string, componentUuid?: string | null, key: string, name: string, dimension: MeterDimension, displayUnit: string, monotonic?: boolean }

export interface ReadingSource { type: string, reference: string | null }
export interface Reading {
	uuid: string
	observedAt: string
	canonicalValue: number
	originalValue: string
	originalUnit: string
	source: ReadingSource
	notes: string | null
	supersedesUuid: string | null
	supersededByUuid: string | null
	effective: boolean
	createdAt: string
}
export interface ReadingList { workspace: string, items: Reading[] }
export interface CreateReading { uuid?: string, observedAt: string, value: string | number, unit?: string, source?: ReadingSource, notes?: string | null }

export interface WorkGroup {
	uuid: string
	key: string
	name: string
	description: string | null
	sortOrder: number
	revision: number
	createdAt: string
	updatedAt: string
	deletedAt: string | null
}
export interface WorkGroupList { workspace: string, items: WorkGroup[] }
export interface CreateWorkGroup { uuid?: string, key: string, name: string, description?: string | null, sortOrder?: number }

export type CalendarScheduleUnit = 'day' | 'week' | 'month' | 'year'
export type BusinessWeekday = 'sun' | 'mon' | 'tue' | 'wed' | 'thu' | 'fri' | 'sat'
export interface CalendarScheduleRule { type: 'calendar', interval: { value: number, unit: CalendarScheduleUnit } }
export interface BusinessDaysScheduleRule { type: 'business_days', interval: { value: number, unit: 'business_day' }, weekdays: BusinessWeekday[] }
export interface MeterScheduleRule { type: 'meter', meterUuid: string, interval: { value: string | number, unit: string } }
export type WorkScheduleRule = CalendarScheduleRule | BusinessDaysScheduleRule | MeterScheduleRule
export type WorkSchedule = 'none' | { combination: 'any', rules: WorkScheduleRule[] }
export interface WorkDefinitionNextDue {
	dueOn: string | null
	dueCanonicalValue: number | null
}
/** Writable next-due payload: dueValue/dueUnit are converted server-side. */
export interface WorkDefinitionNextDueInput {
	dueOn?: string | null
	dueCanonicalValue?: number | null
	dueValue?: string | null
	dueUnit?: string | null
}
export interface WorkDefinition {
	uuid: string
	componentUuid: string | null
	groupUuid: string | null
	key: string
	title: string
	kind: string
	instructions: string | null
	notes: string | null
	status: AssetStatus
	schedule: WorkSchedule
	nextDue: WorkDefinitionNextDue | null
	revision: number
	createdAt: string
	updatedAt: string
	deletedAt: string | null
}
export interface WorkDefinitionList { workspace: string, items: WorkDefinition[] }
export interface CreateWorkDefinition {
	uuid?: string
	nextDue?: WorkDefinitionNextDueInput | null
	componentUuid?: string | null
	groupUuid?: string | null
	key: string
	title: string
	kind: string
	instructions?: string | null
	notes?: string | null
	status?: AssetStatus
	schedule: WorkSchedule
	/** UUID of an ad-hoc activity item that becomes this new task's first completion. */
	linkActivityItemUuid?: string | null
}

export interface ActivityItem {
	uuid: string
	definitionUuid: string | null
	componentUuid: string | null
	componentName: string | null
	title: string
	kind: string
	notes: string | null
}
export interface ActivityMeterSnapshot {
	uuid: string
	meterUuid: string
	meterName: string
	readingUuid: string
	observedAt: string
	canonicalValue: number
	originalValue: string
	originalUnit: string
}
export interface Activity {
	uuid: string
	performedAt: string
	summary: string | null
	notes: string | null
	revision: number
	items: ActivityItem[]
	meters: ActivityMeterSnapshot[]
	parts?: ActivityPartUsage[]
	createdAt: string
	updatedAt: string
	deletedAt: string | null
	/** Active photos and attachments linked to this record (list endpoint only). */
	evidenceCount?: number
	lastEditedAt?: string | null
	lastEditedBy?: string | null
}
export interface ActivityList { workspace: string, items: Activity[] }
export interface CreateActivityItem { uuid: string, definitionUuid?: string | null, componentUuid?: string | null, title?: string, kind?: string, notes?: string | null }
export interface CreateActivityMeter { uuid: string, meterUuid: string, readingUuid?: string, reading?: { uuid: string, value: string | number, unit: string, notes?: string | null } }
export interface ActivityPartUsage { uuid: string, partUuid: string, manufacturer: string, partNumber: string, description: string, quantity: string, unit: string, vendorUuid: string | null, vendorName: string | null, notes: string | null }
export interface CreateActivityPart { uuid: string, partUuid: string, quantity: string, unit: string, vendorUuid?: string | null, notes?: string | null }
export interface CreateActivity { uuid: string, performedAt: string, summary?: string | null, notes?: string | null, items: CreateActivityItem[], meters?: CreateActivityMeter[], parts?: CreateActivityPart[] }

export type ProfileDocument = Record<string, unknown>
export interface ProfileSummary { meters: number, components: number, componentTemplates: number, parts: number, workGroups: number, workDefinitions: number, specifications?: number, fuelRegimes?: number }
export interface ProfileMetadata {
	id: string
	version: string
	name: string
	category: string
	description: string
	dataLicense: string
	provenance: { author: string, sourceUrl?: string, sourceRevision?: string }
	applicability: Record<string, unknown>
	contentHash: string
	summary: ProfileSummary
	origin: 'bundled' | 'local' | 'workspace'
	trustState: 'first_party' | 'local'
}
export interface BundledProfile extends ProfileMetadata {
	profile: ProfileDocument
	/** Workspace profiles (origin workspace) only. */
	uuid?: string
	revision?: number
	updatedAt?: string
}
export interface ProfileCatalogList { workspace: string, items: BundledProfile[] }
export interface ProfileValidationResult { valid: true, profile: ProfileMetadata }
export interface ProfilePreview {
	assetUuid: string
	profile: ProfileMetadata
	applicable: boolean
	installable: boolean
	conflicts: string[]
	warnings: string[]
	notices?: string[]
	skipped?: string[]
	materializes: ProfileSummary
}
export interface ProfileBinding { sourceType: 'component' | 'meter' | 'work_group' | 'work_definition' | 'part' | 'offer' | 'specification' | 'fuel_regime', sourceKey: string, ordinal: number, targetUuid: string }
export interface ProfileInstallation {
	installationUuid: string
	assetUuid: string
	profile: {
		id: string
		version: string
		contentHash: string
		origin: 'bundled' | 'local'
		trustState: 'first_party' | 'local'
		dataLicense: string
		provenance: { author: string, sourceUrl: string | null, sourceRevision: string | null }
	}
	installedAt: string
	bindings: ProfileBinding[]
}
export interface ProfileInstallationEnvelope { installation: ProfileInstallation | null }

export type MaintenanceDueState = 'inactive' | 'unscheduled' | 'baseline_required' | 'upcoming' | 'due' | 'overdue' | 'unknown'
export interface MaintenanceStatusRule {
	position: number
	type: 'calendar' | 'business_days' | 'meter'
	state: 'upcoming' | 'due' | 'overdue' | 'unknown'
	reason: string | null
	interval?: { value: number | string, unit: string, canonicalValue?: number }
	dueOn?: string
	remainingDays?: number
	meter?: { uuid: string, name: string, canonicalUnit: string, displayUnit: string }
	baselineCanonicalValue?: number
	current?: { uuid: string, observedAt: string, canonicalValue: number, originalValue: string, originalUnit: string }
	dueCanonicalValue?: number
	remainingCanonicalValue?: number
}
export interface MaintenanceStatusItem {
	definition: WorkDefinition
	state: MaintenanceDueState
	reason: string | null
	lastPerformedAt: string | null
	lastActivityUuid: string | null
	rules: MaintenanceStatusRule[]
	triggerRulePosition: number | null
}
export interface MaintenanceStatusList {
	workspace: string
	assetUuid: string
	asOf: string
	items: MaintenanceStatusItem[]
}

export interface ReminderPolicy {
	calendarLeadDays: number
	meterLeadPercent: number
	revision: number
	source: 'default' | 'workspace'
}
export type MaintenanceForecastState = 'inactive' | 'unscheduled' | 'setup_required' | 'not_due' | 'due_soon' | 'due' | 'overdue' | 'blocked'
export interface MaintenanceForecast {
	state: MaintenanceForecastState
	materialize: boolean
	triggerRulePosition: number | null
	reason: string | null
}
export interface MaintenanceForecastItem extends MaintenanceStatusItem {
	forecast: MaintenanceForecast
}
export interface MaintenanceForecastList {
	workspace: string
	assetUuid: string
	asOf: string
	policy: ReminderPolicy
	items: MaintenanceForecastItem[]
}
export interface MaintenanceOccurrence {
	uuid: string
	definitionUuid: string
	baselineActivityUuid: string | null
	open: boolean
	openedAt: string
	closedAt: string | null
	closedReason: string | null
	revision: number
	current: MaintenanceForecastItem | null
}
export interface MaintenanceOccurrenceList {
	workspace: string
	assetUuid: string
	asOf: string
	policy: ReminderPolicy
	items: MaintenanceOccurrence[]
}

export interface WorkspaceForecastItem {
	asset: { uuid: string, name: string, category: string }
	definition: { uuid: string, title: string, kind: string }
	state: 'overdue' | 'due' | 'due_soon' | 'blocked' | 'setup_required' | 'not_due'
	reason: string | null
	lastPerformedAt: string | null
	dueOn: string | null
	remainingDays: number | null
	meter: { name: string, displayUnit: string, canonicalUnit: string, remainingCanonicalValue: number | null } | null
}
export interface WorkspaceForecast {
	workspace: string
	asOf: string | null
	scannedAssets: number
	truncated: boolean
	policy: ReminderPolicy
	items: WorkspaceForecastItem[]
}

export interface AuditEntry {
	id: number
	eventType: string
	actorUid: string
	subjectType: string
	subjectId: string
	createdAt: string
}

export type EditPolicyMode = 'always' | 'within_days' | 'never'

export interface EditPolicy {
	mode: EditPolicyMode
	windowDays: number
	revision: number
	source: 'default' | 'workspace'
}

export interface EditHistoryChange {
	old: unknown
	new: unknown
}

export interface EditHistoryEntry {
	id: number
	entityType: 'activity' | 'fuel' | 'cost'
	entityUuid: string
	editorUid: string
	editedAt: string
	changes: Record<string, EditHistoryChange>
}

export interface EditHistoryList {
	workspace: string
	entityType: string
	entityUuid: string
	items: EditHistoryEntry[]
}

export interface ActivityMeterEditInput {
	uuid?: string
	meterUuid: string
	value: string | number
	unit: string
}

export interface ActivityPartEditInput {
	uuid?: string
	partUuid: string
	quantity: string | number
	unit: string
	vendorUuid?: string | null
	notes?: string | null
}

export interface ActivityUpdateInput {
	performedAt?: string
	summary?: string | null
	notes?: string | null
	meters?: ActivityMeterEditInput[]
	parts?: ActivityPartEditInput[]
}
