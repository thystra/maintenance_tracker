<!--
  SPDX-FileCopyrightText: 2026 Alan Johnson
  SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { CostCategory, CostEntry, Part, Vendor } from '../catalogTypes.ts'
import type {
	Activity,
	ActivityMeterEditInput,
	ActivityPartEditInput,
	Asset,
	EditHistoryEntry,
	EditPolicy,
	Meter,
} from '../types.ts'

import { mdiArrowLeft, mdiDeleteOutline, mdiHistory, mdiPencilOutline, mdiPlus } from '@mdi/js'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import EvidencePanel from '../components/EvidencePanel.vue'
import PageHeader from '../components/PageHeader.vue'
import SelectField from '../components/SelectField.vue'
import { errorMessage, formatDate } from '../format.ts'
import { t } from '../l10n.ts'
import {
	getActivity,
	getEditHistory,
	getEditPolicy,
	getMeters,
	updateActivity,
} from '../services/api.ts'
import {
	archiveCost,
	createCost,
	getAssetCosts,
	getParts,
	getVendors,
	updateCost,
} from '../services/catalogApi.ts'
import { can, loadAssets, state } from '../store.ts'

const props = defineProps<{ uuid: string, activityUuid: string }>()
const router = useRouter()

const asset = ref<Asset | null>(null)
const activity = ref<Activity | null>(null)
const meters = ref<Meter[]>([])
const partsCatalog = ref<Part[]>([])
const vendors = ref<Vendor[]>([])
const linkedCosts = ref<CostEntry[]>([])
const defaultCurrency = ref('USD')
const editPolicy = ref<EditPolicy | null>(null)
const editHistory = ref<EditHistoryEntry[]>([])
const showHistory = ref(false)
const loading = ref(true)
const error = ref('')
const saveError = ref('')
const statusMessage = ref('')
const editing = ref(false)
const saving = ref(false)

interface MeterRowDraft {
	uuid?: string
	meterUuid: string
	value: string
	unit: string
}

interface PartRowDraft {
	uuid?: string
	partUuid: string
	quantity: string
	unit: string
	vendorUuid: string
	notes: string
}

const draft = reactive({
	date: '',
	summary: '',
	notes: '',
	meters: [] as MeterRowDraft[],
	parts: [] as PartRowDraft[],
	costUuid: null as string | null,
	costRevision: 0,
	costAmount: '',
	costCurrency: 'USD',
	costCategory: 'parts' as CostCategory,
	costDescription: '',
	costVendorUuid: '',
})

const partUnits = ['each', 'pair', 'set', 'kit', 'ml', 'l', 'fl_oz', 'qt', 'gal', 'g', 'kg', 'oz', 'lb', 'mm', 'cm', 'm', 'in', 'ft']
	.map((unit) => ({ value: unit, label: unit }))

const categoryOptions = [
	{ value: 'parts', label: t('maintenance_tracker', 'Parts') },
	{ value: 'labor', label: t('maintenance_tracker', 'Labor') },
	{ value: 'fluids', label: t('maintenance_tracker', 'Fluids') },
	{ value: 'consumables', label: t('maintenance_tracker', 'Consumables') },
	{ value: 'service', label: t('maintenance_tracker', 'Service') },
	{ value: 'fees', label: t('maintenance_tracker', 'Fees') },
	{ value: 'other', label: t('maintenance_tracker', 'Other') },
]

const meterOptions = computed(() => meters.value.map((m) => ({ value: m.uuid, label: m.name })))
const partOptions = computed(() => partsCatalog.value.map((p) => ({ value: p.uuid, label: [p.manufacturer, p.partNumber, p.description].filter(Boolean).join(' · ') })))
const vendorOptions = computed(() => vendors.value.map((v) => ({ value: v.uuid, label: v.name })))

const canEditFacts = computed(() => {
	if (!can.manageInventory || activity.value === null) {
		return false
	}
	const policy = editPolicy.value
	if (policy === null || policy.mode === 'always') {
		return true
	}
	if (policy.mode === 'never') {
		return false
	}
	const createdMs = Date.parse(activity.value.createdAt)
	if (Number.isNaN(createdMs)) {
		return true
	}
	return Date.now() - createdMs <= policy.windowDays * 86400 * 1000
})

const factEditRestrictionNote = computed(() => {
	if (!can.manageInventory) {
		return ''
	}
	if (canEditFacts.value || editPolicy.value === null) {
		return ''
	}
	if (editPolicy.value.mode === 'never') {
		return t('maintenance_tracker', 'Workspace settings allow editing notes and attachments only after creation.')
	}
	return t('maintenance_tracker', 'This entry is older than {days} days. Workspace settings allow editing notes and attachments only for older entries.', { days: editPolicy.value.windowDays })
})

const title = computed(() => {
	if (!activity.value) {
		return t('maintenance_tracker', 'Log entry')
	}
	return activity.value.items.map((item) => item.title).join(', ') || t('maintenance_tracker', 'Log entry')
})

function startEdit(): void {
	if (!activity.value) {
		return
	}
	saveError.value = ''
	statusMessage.value = ''
	draft.date = activity.value.performedAt.slice(0, 10)
	draft.summary = activity.value.summary ?? ''
	draft.notes = activity.value.notes ?? ''
	draft.meters = activity.value.meters.map((m) => ({
		uuid: m.uuid,
		meterUuid: m.meterUuid,
		value: String(m.originalValue),
		unit: m.originalUnit,
	}))
	draft.parts = (activity.value.parts ?? []).map((p) => ({
		uuid: p.uuid,
		partUuid: p.partUuid,
		quantity: String(p.quantity),
		unit: p.unit,
		vendorUuid: p.vendorUuid ?? '',
		notes: p.notes ?? '',
	}))
	const primaryCost = linkedCosts.value[0] ?? null
	draft.costUuid = primaryCost?.uuid ?? null
	draft.costRevision = primaryCost?.revision ?? 0
	draft.costAmount = primaryCost?.amount ?? ''
	draft.costCurrency = primaryCost?.currency ?? defaultCurrency.value
	draft.costCategory = (primaryCost?.category && primaryCost.category !== 'tax' ? primaryCost.category : 'parts') as CostCategory
	draft.costDescription = primaryCost?.description ?? title.value
	draft.costVendorUuid = primaryCost?.vendorUuid ?? ''
	editing.value = true
}

function addMeterRow(): void {
	const first = meters.value[0]
	if (!first) {
		return
	}
	draft.meters.push({
		meterUuid: first.uuid,
		value: '',
		unit: first.displayUnit,
	})
}

function removeMeterRow(index: number): void {
	draft.meters.splice(index, 1)
}

function onMeterSelected(row: MeterRowDraft): void {
	const found = meters.value.find((m) => m.uuid === row.meterUuid)
	if (found) {
		row.unit = found.displayUnit
	}
}

function addPartRow(): void {
	const first = partsCatalog.value[0]
	if (!first) {
		return
	}
	draft.parts.push({
		partUuid: first.uuid,
		quantity: '1',
		unit: 'each',
		vendorUuid: '',
		notes: '',
	})
}

function removePartRow(index: number): void {
	draft.parts.splice(index, 1)
}

async function saveEdit(): Promise<void> {
	if (!activity.value) {
		return
	}
	saving.value = true
	saveError.value = ''
	statusMessage.value = ''
	try {
		if (canEditFacts.value) {
			const meterPayload: ActivityMeterEditInput[] = draft.meters
				.filter((row) => row.meterUuid !== '' && row.value.trim() !== '')
				.map((row) => ({
					...(row.uuid ? { uuid: row.uuid } : {}),
					meterUuid: row.meterUuid,
					value: row.value.trim(),
					unit: row.unit.trim(),
				}))
			const partPayload: ActivityPartEditInput[] = draft.parts
				.filter((row) => row.partUuid !== '' && row.quantity.trim() !== '')
				.map((row) => ({
					...(row.uuid ? { uuid: row.uuid } : {}),
					partUuid: row.partUuid,
					quantity: row.quantity.trim(),
					unit: row.unit,
					vendorUuid: row.vendorUuid || null,
					notes: row.notes.trim() || null,
				}))
			await updateActivity(activity.value.uuid, activity.value.revision, {
				performedAt: draft.date + 'T12:00:00Z',
				summary: draft.summary.trim() || null,
				notes: draft.notes.trim() || null,
				meters: meterPayload,
				parts: partPayload,
			})

			const amountText = draft.costAmount.trim()
			if (draft.costUuid !== null) {
				if (amountText === '') {
					await archiveCost(draft.costUuid, draft.costRevision)
				} else {
					await updateCost(draft.costUuid, draft.costRevision, {
						incurredOn: draft.date,
						category: draft.costCategory,
						description: draft.costDescription.trim() || title.value,
						amount: amountText,
						currency: draft.costCurrency.trim() || defaultCurrency.value,
						vendorUuid: draft.costVendorUuid || null,
					})
				}
			} else if (amountText !== '') {
				await createCost(props.uuid, {
					uuid: crypto.randomUUID(),
					incurredOn: draft.date,
					lineType: 'charge',
					category: draft.costCategory,
					description: draft.costDescription.trim() || title.value,
					amount: amountText,
					currency: draft.costCurrency.trim() || defaultCurrency.value,
					activityUuid: activity.value.uuid,
					vendorUuid: draft.costVendorUuid || null,
				})
			}
		} else {
			await updateActivity(activity.value.uuid, activity.value.revision, {
				notes: draft.notes.trim() || null,
			})
		}
		editing.value = false
		await load()
		statusMessage.value = t('maintenance_tracker', 'Changes saved.')
	} catch (reason) {
		saveError.value = errorMessage(reason)
	} finally {
		saving.value = false
	}
}

function formatChangeValue(value: unknown): string {
	if (value === null || value === undefined || value === '') {
		return t('maintenance_tracker', '(empty)')
	}
	if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') {
		return String(value)
	}
	return JSON.stringify(value)
}

async function load(): Promise<void> {
	loading.value = true
	error.value = ''
	try {
		if (!state.assetsLoaded) {
			await loadAssets()
		}
		asset.value = state.assets.find((item) => item.uuid === props.uuid) ?? null
		const [act, meterList, costList, policy, history, partList, vendorList] = await Promise.all([
			getActivity(props.activityUuid),
			getMeters(props.uuid),
			getAssetCosts(props.uuid),
			getEditPolicy(),
			getEditHistory('activity', props.activityUuid),
			getParts(),
			getVendors(),
		])
		activity.value = act
		state.pageTitle = act.items.map((i) => i.title).join(', ') || t('maintenance_tracker', 'Log entry')
		meters.value = meterList.items
		linkedCosts.value = costList.items.filter((entry) => entry.activityUuid === act.uuid)
		defaultCurrency.value = costList.settings.defaultCurrency || 'USD'
		editPolicy.value = policy
		editHistory.value = history.items
		partsCatalog.value = partList.items
		vendors.value = vendorList.items
	} catch (reason) {
		error.value = errorMessage(reason)
	} finally {
		loading.value = false
	}
}

watch(() => [props.uuid, props.activityUuid, state.generation], load)
onMounted(load)
</script>

<template>
	<div class="detail-page">
		<div class="back-row">
			<NcButton
				variant="tertiary"
				@click="router.push({ name: 'item', params: { uuid: props.uuid, tab: 'history' } })">
				<template #icon>
					<NcIconSvgWrapper :path="mdiArrowLeft" />
				</template>
				{{ asset ? t('maintenance_tracker', 'Back to {name}', { name: asset.name }) : t('maintenance_tracker', 'Back to item') }}
			</NcButton>
		</div>

		<NcLoadingIcon v-if="loading" :size="32" />
		<NcNoteCard v-else-if="error" type="error">
			<p role="alert">
				{{ error }}
			</p>
		</NcNoteCard>
		<template v-else-if="activity">
			<PageHeader :title="title" :subtitle="formatDate(activity.performedAt)">
				<template #actions>
					<NcButton
						v-if="can.manageInventory && !editing"
						variant="primary"
						@click="startEdit">
						<template #icon>
							<NcIconSvgWrapper :path="mdiPencilOutline" />
						</template>
						{{ canEditFacts ? t('maintenance_tracker', 'Edit entry') : t('maintenance_tracker', 'Edit notes') }}
					</NcButton>
				</template>
			</PageHeader>

			<NcNoteCard v-if="statusMessage" type="success">
				<p role="status">
					{{ statusMessage }}
				</p>
			</NcNoteCard>

			<NcNoteCard v-if="factEditRestrictionNote" type="info">
				<p>{{ factEditRestrictionNote }}</p>
			</NcNoteCard>

			<div v-if="activity.lastEditedAt || editHistory.length > 0" class="audit-bar">
				<span class="muted">
					{{ t('maintenance_tracker', 'Edited {date} by {user}', { date: formatDate(activity.lastEditedAt ?? editHistory[0]?.editedAt ?? ''), user: activity.lastEditedBy ?? editHistory[0]?.editorUid ?? '' }) }}
				</span>
				<NcButton
					variant="tertiary"
					:aria-expanded="showHistory ? 'true' : 'false'"
					@click="showHistory = !showHistory">
					<template #icon>
						<NcIconSvgWrapper :path="mdiHistory" />
					</template>
					{{ showHistory ? t('maintenance_tracker', 'Hide edit history') : t('maintenance_tracker', 'Show edit history ({count})', { count: editHistory.length }) }}
				</NcButton>
			</div>

			<section v-if="showHistory && editHistory.length > 0" class="history-box">
				<h2>{{ t('maintenance_tracker', 'Edit history') }}</h2>
				<ol class="history-list">
					<li v-for="entry in editHistory" :key="entry.id" class="history-entry">
						<div class="history-entry__head">
							<strong>{{ formatDate(entry.editedAt) }}</strong>
							<span class="muted"> · {{ entry.editorUid }}</span>
						</div>
						<ul class="history-diffs">
							<li v-for="(change, field) in entry.changes" :key="field">
								<code>{{ field }}</code>: {{ formatChangeValue(change.old) }} → {{ formatChangeValue(change.new) }}
							</li>
						</ul>
					</li>
				</ol>
			</section>

			<form v-if="editing" class="edit-form" @submit.prevent="saveEdit">
				<NcNoteCard v-if="saveError" type="error">
					<p role="alert">
						{{ saveError }}
					</p>
				</NcNoteCard>

				<template v-if="canEditFacts">
					<div class="form-row">
						<label class="native-field">
							<span>{{ t('maintenance_tracker', 'Date performed') }}</span>
							<input
								v-model="draft.date"
								type="date"
								required>
						</label>
						<NcTextField
							v-model="draft.summary"
							:label="t('maintenance_tracker', 'Summary')"
							maxlength="255" />
					</div>

					<fieldset class="sub-fieldset">
						<legend>{{ t('maintenance_tracker', 'Meter readings') }}</legend>
						<div v-for="(row, index) in draft.meters" :key="index" class="sub-row">
							<SelectField
								v-model="row.meterUuid"
								:label="t('maintenance_tracker', 'Meter')"
								:options="meterOptions"
								@update:modelValue="onMeterSelected(row)" />
							<NcTextField
								v-model="row.value"
								:label="t('maintenance_tracker', 'Value')"
								inputmode="decimal" />
							<NcTextField
								v-model="row.unit"
								:label="t('maintenance_tracker', 'Unit')" />
							<NcButton
								variant="tertiary"
								:aria-label="t('maintenance_tracker', 'Remove meter reading')"
								@click="removeMeterRow(index)">
								<template #icon>
									<NcIconSvgWrapper :path="mdiDeleteOutline" />
								</template>
							</NcButton>
						</div>
						<NcButton
							v-if="meters.length > 0"
							variant="tertiary"
							@click="addMeterRow">
							<template #icon>
								<NcIconSvgWrapper :path="mdiPlus" />
							</template>
							{{ t('maintenance_tracker', 'Add meter reading') }}
						</NcButton>
					</fieldset>

					<fieldset class="sub-fieldset">
						<legend>{{ t('maintenance_tracker', 'Parts used') }}</legend>
						<div v-for="(row, index) in draft.parts" :key="index" class="sub-row">
							<SelectField
								v-model="row.partUuid"
								:label="t('maintenance_tracker', 'Part')"
								:options="partOptions" />
							<NcTextField
								v-model="row.quantity"
								:label="t('maintenance_tracker', 'Quantity')"
								inputmode="decimal" />
							<SelectField
								v-model="row.unit"
								:label="t('maintenance_tracker', 'Unit')"
								:options="partUnits" />
							<SelectField
								v-if="vendorOptions.length > 0"
								v-model="row.vendorUuid"
								:label="t('maintenance_tracker', 'Vendor (optional)')"
								:options="vendorOptions"
								:emptyLabel="t('maintenance_tracker', 'None')" />
							<NcButton
								variant="tertiary"
								:aria-label="t('maintenance_tracker', 'Remove part')"
								@click="removePartRow(index)">
								<template #icon>
									<NcIconSvgWrapper :path="mdiDeleteOutline" />
								</template>
							</NcButton>
						</div>
						<NcButton
							v-if="partsCatalog.length > 0"
							variant="tertiary"
							@click="addPartRow">
							<template #icon>
								<NcIconSvgWrapper :path="mdiPlus" />
							</template>
							{{ t('maintenance_tracker', 'Add part') }}
						</NcButton>
					</fieldset>

					<fieldset class="sub-fieldset">
						<legend>{{ t('maintenance_tracker', 'Cost (optional)') }}</legend>
						<div class="form-row">
							<NcTextField
								v-model="draft.costAmount"
								:label="t('maintenance_tracker', 'Amount')"
								inputmode="decimal" />
							<NcTextField
								v-model="draft.costCurrency"
								:label="t('maintenance_tracker', 'Currency')"
								maxlength="3" />
							<SelectField
								v-model="draft.costCategory"
								:label="t('maintenance_tracker', 'Category')"
								:options="categoryOptions" />
							<SelectField
								v-if="vendorOptions.length > 0"
								v-model="draft.costVendorUuid"
								:label="t('maintenance_tracker', 'Vendor')"
								:options="vendorOptions"
								:emptyLabel="t('maintenance_tracker', 'None')" />
						</div>
					</fieldset>
				</template>

				<NcTextArea
					v-model="draft.notes"
					:label="t('maintenance_tracker', 'Notes')"
					:rows="4" />

				<div class="form-actions">
					<NcButton :disabled="saving" @click="editing = false">
						{{ t('maintenance_tracker', 'Cancel') }}
					</NcButton>
					<NcButton type="submit" variant="primary" :disabled="saving">
						{{ t('maintenance_tracker', 'Save changes') }}
					</NcButton>
				</div>
			</form>

			<template v-else>
				<section class="detail-section">
					<h2>{{ t('maintenance_tracker', 'Tasks performed') }}</h2>
					<ul class="fact-list">
						<li v-for="item in activity.items" :key="item.uuid">
							<RouterLink
								v-if="item.definitionUuid"
								:to="{ name: 'task-detail', params: { uuid: props.uuid, definitionUuid: item.definitionUuid } }">
								{{ item.title }}
							</RouterLink>
							<span v-else>{{ item.title }}</span>
							<span v-if="item.componentName" class="muted"> · {{ item.componentName }}</span>
						</li>
					</ul>
				</section>

				<section v-if="activity.summary" class="detail-section">
					<h2>{{ t('maintenance_tracker', 'Summary') }}</h2>
					<p class="prewrap-text">
						{{ activity.summary }}
					</p>
				</section>

				<section v-if="activity.meters.length > 0" class="detail-section">
					<h2>{{ t('maintenance_tracker', 'Meter readings') }}</h2>
					<ul class="fact-list">
						<li v-for="meter in activity.meters" :key="meter.uuid">
							{{ t('maintenance_tracker', '{meter}: {value} {unit}', { meter: meter.meterName, value: meter.originalValue, unit: meter.originalUnit }) }}
						</li>
					</ul>
				</section>

				<section v-if="(activity.parts?.length ?? 0) > 0" class="detail-section">
					<h2>{{ t('maintenance_tracker', 'Parts used') }}</h2>
					<ul class="fact-list">
						<li v-for="part in activity.parts ?? []" :key="part.uuid">
							{{ t('maintenance_tracker', '{quantity} {unit} {part}', { quantity: part.quantity, unit: part.unit, part: part.description }) }}
							<span v-if="part.vendorName" class="muted"> · {{ part.vendorName }}</span>
						</li>
					</ul>
				</section>

				<section v-if="linkedCosts.length > 0" class="detail-section">
					<h2>{{ t('maintenance_tracker', 'Costs') }}</h2>
					<ul class="fact-list">
						<li v-for="cost in linkedCosts" :key="cost.uuid">
							<strong>{{ cost.amount }} {{ cost.currency }}</strong>
							<span> · {{ cost.description }}</span>
							<span v-if="cost.vendorName" class="muted"> · {{ cost.vendorName }}</span>
						</li>
					</ul>
				</section>

				<section v-if="activity.notes" class="detail-section">
					<h2>{{ t('maintenance_tracker', 'Notes') }}</h2>
					<p class="prewrap-text">
						{{ activity.notes }}
					</p>
				</section>
			</template>

			<section class="detail-section">
				<h2>{{ t('maintenance_tracker', 'Attachments') }}</h2>
				<EvidencePanel
					:assetUuid="props.uuid"
					targetType="activity"
					:targetUuid="activity.uuid"
					:heading="t('maintenance_tracker', 'Files for this log entry')" />
			</section>
		</template>
	</div>
</template>

<style scoped>
.detail-page {
	max-width: 900px;
}

.back-row {
	margin-bottom: 8px;
}

.audit-bar {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	margin-bottom: 12px;
	font-size: 13px;
}

.history-box {
	margin: 12px 0 20px;
	padding: 12px 14px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	background: var(--color-background-hover);
}

.history-box h2 {
	margin: 0 0 8px;
	font-size: 15px;
}

.history-list {
	display: grid;
	gap: 10px;
	margin: 0;
	padding: 0;
	list-style: none;
}

.history-diffs {
	margin: 4px 0 0;
	padding-inline-start: 18px;
	font-size: 13px;
}

.edit-form {
	display: grid;
	gap: 16px;
	margin-top: 16px;
	padding: 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.form-row {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
	gap: 12px;
}

.sub-fieldset {
	display: grid;
	gap: 10px;
	margin: 0;
	padding: 12px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
}

.sub-row {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 8px;
}

.form-actions {
	display: flex;
	justify-content: flex-end;
	gap: 8px;
}

.detail-section {
	margin-top: 24px;
}

.detail-section h2 {
	margin: 0 0 8px;
	font-size: 16px;
}

.fact-list {
	display: grid;
	gap: 4px;
	margin: 0;
	padding-inline-start: 20px;
}

.prewrap-text {
	margin: 0;
	white-space: pre-wrap;
	overflow-wrap: break-word;
}

.native-field {
	display: grid;
	gap: 4px;
}

.native-field input {
	width: 100%;
	margin: 0;
}

.muted {
	color: var(--color-text-maxcontrast);
}
</style>
