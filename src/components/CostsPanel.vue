<!--
  SPDX-FileCopyrightText: 2026 Alan Johnson
  SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
// What an item has cost: totals per currency, the entries, and a dialog
// to add or edit one. Workspace-wide currency and tax options live in Settings.
import type { CostCategory, CostEntry, CostSettings, CostTotal, Vendor } from '../catalogTypes.ts'

import { mdiDeleteOutline, mdiPaperclip, mdiPencilOutline, mdiPlus } from '@mdi/js'
import { computed, onMounted, reactive, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import ConfirmDialog from './ConfirmDialog.vue'
import EvidencePanel from './EvidencePanel.vue'
import SelectField from './SelectField.vue'
import { errorMessage, formatDate, today } from '../format.ts'
import { n, t } from '../l10n.ts'
import { archiveCost, createCost, getAssetCosts, getVendors, updateCost } from '../services/catalogApi.ts'
import { can } from '../store.ts'

const props = defineProps<{ assetUuid: string }>()

const items = ref<CostEntry[]>([])
const totals = ref<CostTotal[]>([])
const settings = ref<CostSettings | null>(null)
const vendors = ref<Vendor[]>([])
const error = ref('')
const formError = ref('')
const busy = ref(false)
const formOpen = ref(false)
const editing = ref<CostEntry | null>(null)
const filesFor = ref<string | null>(null)
const removing = ref<CostEntry | null>(null)
const draft = reactive({ incurredOn: today(), description: '', amount: '', currency: '', lineType: 'charge' as string | null, category: 'parts' as string | null, vendorUuid: null as string | null, notes: '' })

const categoryLabels: Record<CostCategory, string> = {
	parts: t('maintenance_tracker', 'Parts'),
	labor: t('maintenance_tracker', 'Labor'),
	fluids: t('maintenance_tracker', 'Fluids'),
	consumables: t('maintenance_tracker', 'Consumables'),
	fuel: t('maintenance_tracker', 'Fuel'),
	service: t('maintenance_tracker', 'Service'),
	fees: t('maintenance_tracker', 'Fees'),
	tax: t('maintenance_tracker', 'Tax'),
	other: t('maintenance_tracker', 'Other'),
}
const categoryOptions = (['parts', 'labor', 'fluids', 'consumables', 'fuel', 'service', 'fees', 'other'] as CostCategory[]).map((value) => ({ value, label: categoryLabels[value] }))
const lineOptions = [
	{ value: 'charge', label: t('maintenance_tracker', 'Charge') },
	{ value: 'tax', label: t('maintenance_tracker', 'Tax') },
]
const vendorOptions = computed(() => vendors.value.map((vendor) => ({ value: vendor.uuid, label: vendor.name })))
const isEdit = computed(() => editing.value !== null)

async function load(): Promise<void> {
	try {
		const list = await getAssetCosts(props.assetUuid)
		items.value = list.items
		totals.value = list.totals
		settings.value = list.settings
	} catch (reason) {
		error.value = errorMessage(reason)
	}
}

async function ensureVendors(): Promise<void> {
	try {
		vendors.value = (await getVendors()).items
	} catch {
		vendors.value = []
	}
}

async function openAdd(): Promise<void> {
	editing.value = null
	Object.assign(draft, { incurredOn: today(), description: '', amount: '', currency: settings.value?.defaultCurrency ?? '', lineType: 'charge', category: 'parts', vendorUuid: null, notes: '' })
	formError.value = ''
	formOpen.value = true
	await ensureVendors()
}

async function openEdit(entry: CostEntry): Promise<void> {
	if (!can.manageInventory) {
		filesFor.value = filesFor.value === entry.uuid ? null : entry.uuid
		return
	}
	editing.value = entry
	Object.assign(draft, {
		incurredOn: entry.incurredOn,
		description: entry.description,
		amount: entry.amount,
		currency: entry.currency,
		lineType: entry.lineType,
		category: entry.category === 'tax' ? 'other' : entry.category,
		vendorUuid: entry.vendorUuid,
		notes: entry.notes ?? '',
	})
	formError.value = ''
	formOpen.value = true
	await ensureVendors()
}

/**
 * NcListItem without a `to` still renders an interactive control that can
 * navigate the hash router to the dashboard; open the entry instead.
 *
 * @param entry The cost row that was activated.
 * @param event The original click/keyboard activation.
 */
function activateRow(entry: CostEntry, event?: Event): void {
	event?.preventDefault()
	event?.stopPropagation()
	void openEdit(entry)
}

async function save(): Promise<false | void> {
	if (draft.description.trim() === '' || !/^\d+(\.\d+)?$/.test(draft.amount.trim())) {
		formError.value = t('maintenance_tracker', 'Enter a description and an amount such as 12.50.')
		return false
	}
	busy.value = true
	formError.value = ''
	try {
		const tax = draft.lineType === 'tax'
		const payload = {
			incurredOn: draft.incurredOn,
			description: draft.description.trim(),
			amount: draft.amount.trim(),
			currency: settings.value?.multiCurrency && draft.currency.trim() !== '' ? draft.currency.trim().toUpperCase() : undefined,
			category: (tax ? 'tax' : (draft.category ?? 'other')) as CostCategory,
			vendorUuid: draft.vendorUuid,
			notes: draft.notes.trim() || null,
		}
		if (editing.value !== null) {
			await updateCost(editing.value.uuid, editing.value.revision, payload)
		} else {
			await createCost(props.assetUuid, {
				uuid: crypto.randomUUID(),
				...payload,
				lineType: tax ? 'tax' : 'charge',
			})
		}
		formOpen.value = false
		editing.value = null
		await load()
	} catch (reason) {
		formError.value = errorMessage(reason)
		return false
	} finally {
		busy.value = false
	}
}

async function remove(): Promise<void> {
	const entry = removing.value
	if (entry === null) {
		return
	}
	busy.value = true
	try {
		await archiveCost(entry.uuid, entry.revision)
		removing.value = null
		await load()
	} catch (reason) {
		removing.value = null
		error.value = errorMessage(reason)
	} finally {
		busy.value = false
	}
}

const buttons = computed(() => [
	{ label: t('maintenance_tracker', 'Cancel'), callback: () => {
		formOpen.value = false
		editing.value = null
		return false
	} },
	{
		label: isEdit.value ? t('maintenance_tracker', 'Save') : t('maintenance_tracker', 'Add cost'),
		type: 'submit' as const,
		variant: 'primary' as const,
		disabled: busy.value,
		callback: () => false,
	},
])

onMounted(load)
</script>

<template>
	<div>
		<div class="panel-bar">
			<ul v-if="totals.length > 0" class="totals" :aria-label="t('maintenance_tracker', 'Totals')">
				<li v-for="total in totals" :key="total.currency">
					<strong>{{ total.total }} {{ total.currency }}</strong>
					<span v-if="total.taxMinor > 0" class="muted"> {{ t('maintenance_tracker', '({charges} + {tax} tax)', { charges: total.charges, tax: total.tax }) }}</span>
					<span class="muted"> · {{ n('maintenance_tracker', '%n entry', '%n entries', total.count) }}</span>
				</li>
			</ul>
			<p v-else class="muted">
				{{ t('maintenance_tracker', 'No costs recorded yet.') }}
			</p>
			<NcButton v-if="can.addCosts" @click="openAdd">
				<template #icon>
					<NcIconSvgWrapper :path="mdiPlus" />
				</template>
				{{ t('maintenance_tracker', 'Add cost') }}
			</NcButton>
		</div>
		<p v-if="can.addCosts" class="muted panel-hint">
			{{ t('maintenance_tracker', 'Record any cost here, including ones that are not part of a task, such as fuses or wiper fluid. An amount of 0 is fine.') }}
		</p>
		<NcNoteCard v-if="error" type="error">
			<p role="alert">
				{{ error }}
			</p>
		</NcNoteCard>
		<ul class="list">
			<template v-for="entry in items" :key="entry.uuid">
				<NcListItem
					:name="entry.description"
					:forceDisplayActions="true"
					data-test="cost-row"
					@click.prevent="activateRow(entry, $event)">
					<template #subname>
						{{ [formatDate(entry.incurredOn), categoryLabels[entry.category], entry.vendorName].filter(Boolean).join(' · ') }}
						<span
							v-if="(entry.evidenceCount ?? 0) > 0 && filesFor !== entry.uuid"
							class="attachment-indicator"
							role="img"
							:aria-label="n('maintenance_tracker', '%n attachment', '%n attachments', entry.evidenceCount ?? 0)"
							:title="n('maintenance_tracker', '%n attachment', '%n attachments', entry.evidenceCount ?? 0)">
							<NcIconSvgWrapper :path="mdiPaperclip" :size="16" />
							<span aria-hidden="true">{{ entry.evidenceCount }}</span>
						</span>
					</template>
					<template #details>
						<strong>{{ entry.amount }} {{ entry.currency }}</strong>
					</template>
					<template #actions>
						<NcActionButton
							v-if="can.manageInventory"
							closeAfterClick
							data-test="cost-edit"
							@click="openEdit(entry)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiPencilOutline" />
							</template>
							{{ t('maintenance_tracker', 'Edit') }}
						</NcActionButton>
						<NcActionButton closeAfterClick @click="filesFor = filesFor === entry.uuid ? null : entry.uuid">
							<template #icon>
								<NcIconSvgWrapper :path="mdiPaperclip" />
							</template>
							{{ t('maintenance_tracker', 'Receipts and files') }}
						</NcActionButton>
						<NcActionButton v-if="can.manageInventory" closeAfterClick @click="removing = entry">
							<template #icon>
								<NcIconSvgWrapper :path="mdiDeleteOutline" />
							</template>
							{{ t('maintenance_tracker', 'Delete') }}
						</NcActionButton>
					</template>
				</NcListItem>
				<li v-if="filesFor === entry.uuid" class="files">
					<EvidencePanel
						targetType="cost"
						:targetUuid="entry.uuid"
						:assetUuid="assetUuid"
						compact
						@changed="load" />
				</li>
			</template>
		</ul>
		<p v-if="settings" class="muted hint">
			{{ t('maintenance_tracker', 'Currency and tax options are in Settings.') }}
		</p>

		<NcDialog
			:open="formOpen"
			:name="isEdit ? t('maintenance_tracker', 'Edit cost') : t('maintenance_tracker', 'Add cost')"
			:buttons="buttons"
			size="normal"
			@update:open="(open) => { formOpen = open; if (!open) editing = null }"
			@submit="save">
			<NcNoteCard v-if="formError" type="error">
				<p role="alert">
					{{ formError }}
				</p>
			</NcNoteCard>
			<form class="form" @submit.prevent="save">
				<div class="form-row">
					<label class="field">
						<span>{{ t('maintenance_tracker', 'Date') }}</span>
						<input v-model="draft.incurredOn" type="date" required>
					</label>
					<NcTextField
						v-model="draft.amount"
						:label="t('maintenance_tracker', 'Amount')"
						required />
					<NcTextField
						v-if="settings?.multiCurrency"
						v-model="draft.currency"
						:label="t('maintenance_tracker', 'Currency')"
						:placeholder="settings.defaultCurrency" />
				</div>
				<NcTextField v-model="draft.description" :label="t('maintenance_tracker', 'Description')" required />
				<SelectField
					v-if="settings?.taxEnabled && !isEdit"
					v-model="draft.lineType"
					:options="lineOptions"
					:label="t('maintenance_tracker', 'Line type')" />
				<SelectField
					v-if="draft.lineType !== 'tax'"
					v-model="draft.category"
					:options="categoryOptions"
					:label="t('maintenance_tracker', 'Category')" />
				<SelectField
					v-model="draft.vendorUuid"
					:options="vendorOptions"
					:label="t('maintenance_tracker', 'Vendor')"
					:placeholder="t('maintenance_tracker', 'None')"
					clearable />
				<NcTextField v-model="draft.notes" :label="t('maintenance_tracker', 'Notes')" />
			</form>
		</NcDialog>

		<ConfirmDialog
			:open="removing !== null"
			:name="t('maintenance_tracker', 'Delete cost?')"
			:message="t('maintenance_tracker', 'Delete the cost “{description}”?', { description: removing?.description ?? '' })"
			:confirmLabel="t('maintenance_tracker', 'Delete')"
			:busy="busy"
			@update:open="(open) => { if (!open) removing = null }"
			@confirm="remove" />
	</div>
</template>

<style scoped>
.panel-bar {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	margin-bottom: 8px;
}

.totals {
	margin: 0;
	padding: 0;
	list-style: none;
}

.panel-hint,
.hint {
	margin: 0 0 12px;
}

.list {
	margin: 0;
	padding: 0;
	list-style: none;
}

.files {
	margin: 0 0 8px 12px;
	padding: 0;
	list-style: none;
}

@media (max-width: 640px) {
	.files {
		margin-inline-start: 0;
	}
}

.form {
	display: grid;
	gap: 12px;
}

.form-row {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
	gap: 12px;
}

.field {
	display: grid;
	gap: 4px;
}

.field input {
	width: 100%;
}

.muted {
	color: var(--color-text-maxcontrast);
}

.attachment-indicator {
	display: inline-flex;
	align-items: center;
	gap: 2px;
	margin-inline-start: 6px;
	color: var(--color-text-maxcontrast);
	vertical-align: middle;
	white-space: nowrap;
}
</style>
