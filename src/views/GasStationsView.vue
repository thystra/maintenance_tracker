<!--
  SPDX-FileCopyrightText: 2026 Alan Johnson
  SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { GasStation } from '../fuelTypes.ts'

import { mdiCrosshairsGps, mdiDeleteOutline, mdiGasStationOutline, mdiPencilOutline, mdiPlus } from '@mdi/js'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import ConfirmDialog from '../components/ConfirmDialog.vue'
import PageHeader from '../components/PageHeader.vue'
import { errorMessage, formatDate } from '../format.ts'
import { n, t } from '../l10n.ts'
import { archiveGasStation, createGasStation, getGasStations, updateGasStation } from '../services/fuelApi.ts'
import { can, state } from '../store.ts'

const stations = ref<GasStation[]>([])
const loading = ref(true)
const error = ref('')
const expanded = ref<string | null>(null)
const formOpen = ref(false)
const editing = ref<GasStation | null>(null)
const removing = ref<GasStation | null>(null)
const busy = ref(false)
const formError = ref('')
const locating = ref(false)

const draft = reactive({
	name: '',
	address: '',
	phone: '',
	latitude: '',
	longitude: '',
	notes: '',
})

const isEdit = computed(() => editing.value !== null)

async function load(): Promise<void> {
	loading.value = true
	error.value = ''
	try {
		stations.value = (await getGasStations()).items
	} catch (reason) {
		error.value = errorMessage(reason)
	} finally {
		loading.value = false
	}
}

function openAdd(): void {
	editing.value = null
	Object.assign(draft, { name: '', address: '', phone: '', latitude: '', longitude: '', notes: '' })
	formError.value = ''
	formOpen.value = true
}

function openEdit(station: GasStation): void {
	editing.value = station
	Object.assign(draft, {
		name: station.name,
		address: station.address ?? '',
		phone: station.phone ?? '',
		latitude: station.latitude !== null ? String(station.latitude) : '',
		longitude: station.longitude !== null ? String(station.longitude) : '',
		notes: station.notes ?? '',
	})
	formError.value = ''
	formOpen.value = true
}

function useCurrentLocation(): void {
	if (typeof navigator === 'undefined' || !('geolocation' in navigator)) {
		formError.value = t('maintenance_tracker', 'Geolocation is not available in this browser.')
		return
	}
	if (!window.isSecureContext) {
		formError.value = t('maintenance_tracker', 'Location access requires an HTTPS connection.')
		return
	}
	locating.value = true
	formError.value = ''
	navigator.geolocation.getCurrentPosition(
		(position) => {
			draft.latitude = position.coords.latitude.toFixed(6)
			draft.longitude = position.coords.longitude.toFixed(6)
			locating.value = false
		},
		() => {
			formError.value = t('maintenance_tracker', 'Could not read your current location.')
			locating.value = false
		},
		{ enableHighAccuracy: true, timeout: 10000 },
	)
}

async function save(): Promise<void> {
	if (draft.name.trim() === '') {
		formError.value = t('maintenance_tracker', 'Enter a station name.')
		return
	}
	busy.value = true
	formError.value = ''
	try {
		const payload = {
			name: draft.name.trim(),
			address: draft.address.trim() || null,
			phone: draft.phone.trim() || null,
			latitude: draft.latitude.trim() !== '' ? Number(draft.latitude) : null,
			longitude: draft.longitude.trim() !== '' ? Number(draft.longitude) : null,
			notes: draft.notes.trim() || null,
		}
		if (editing.value !== null) {
			await updateGasStation(editing.value.uuid, editing.value.revision, payload)
		} else {
			await createGasStation({ uuid: crypto.randomUUID(), ...payload })
		}
		formOpen.value = false
		editing.value = null
		await load()
	} catch (reason) {
		formError.value = errorMessage(reason)
	} finally {
		busy.value = false
	}
}

async function remove(): Promise<void> {
	if (removing.value === null) {
		return
	}
	busy.value = true
	try {
		await archiveGasStation(removing.value.uuid, removing.value.revision)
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
		label: isEdit.value ? t('maintenance_tracker', 'Save') : t('maintenance_tracker', 'Add gas station'),
		type: 'submit' as const,
		variant: 'primary' as const,
		disabled: busy.value,
		callback: () => false,
	},
])

function subname(station: GasStation): string {
	const parts: string[] = [
		n('maintenance_tracker', '%n fill-up', '%n fill-ups', station.fillCount),
	]
	if (station.address) {
		parts.push(station.address)
	}
	if (station.latitude !== null && station.longitude !== null) {
		parts.push(`${station.latitude.toFixed(4)}, ${station.longitude.toFixed(4)}`)
	}
	return parts.join(' · ')
}

watch(() => state.generation, load)
onMounted(load)
</script>

<template>
	<div class="stations-page">
		<PageHeader
			:title="t('maintenance_tracker', 'Gas stations')"
			:subtitle="t('maintenance_tracker', 'Stations used for fill-ups, GPS auto-matching, and fuel economy comparisons.')">
			<template #actions>
				<NcButton v-if="can.log" variant="primary" @click="openAdd">
					<template #icon>
						<NcIconSvgWrapper :path="mdiPlus" />
					</template>
					{{ t('maintenance_tracker', 'Add gas station') }}
				</NcButton>
			</template>
		</PageHeader>

		<NcLoadingIcon v-if="loading" :size="32" />
		<NcNoteCard v-else-if="error" type="error">
			<p role="alert">
				{{ error }}
			</p>
		</NcNoteCard>
		<p v-else-if="stations.length === 0" class="muted">
			{{ t('maintenance_tracker', 'No gas stations yet. Add one here, or type a station name when logging a fill-up.') }}
		</p>
		<ul v-else class="list">
			<li v-for="station in stations" :key="station.uuid">
				<NcListItem
					:name="station.name"
					:active="expanded === station.uuid"
					:forceDisplayActions="true"
					@click.prevent="expanded = expanded === station.uuid ? null : station.uuid">
					<template #icon>
						<NcIconSvgWrapper :path="mdiGasStationOutline" />
					</template>
					<template #subname>
						{{ subname(station) }}
					</template>
					<template v-if="station.lastFilledAt" #details>
						{{ formatDate(station.lastFilledAt) }}
					</template>
					<template v-if="can.manageInventory" #actions>
						<NcActionButton @click="openEdit(station)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiPencilOutline" />
							</template>
							{{ t('maintenance_tracker', 'Edit') }}
						</NcActionButton>
						<NcActionButton @click="removing = station">
							<template #icon>
								<NcIconSvgWrapper :path="mdiDeleteOutline" />
							</template>
							{{ t('maintenance_tracker', 'Delete') }}
						</NcActionButton>
					</template>
				</NcListItem>
				<div v-if="expanded === station.uuid" class="station-details">
					<p v-if="station.address">
						<strong>{{ t('maintenance_tracker', 'Address:') }}</strong> {{ station.address }}
					</p>
					<p v-if="station.phone">
						<strong>{{ t('maintenance_tracker', 'Phone:') }}</strong> {{ station.phone }}
					</p>
					<p v-if="station.latitude !== null && station.longitude !== null">
						<strong>{{ t('maintenance_tracker', 'Coordinates:') }}</strong> {{ station.latitude }}, {{ station.longitude }}
					</p>
					<p v-if="station.notes" class="prewrap-text">
						{{ station.notes }}
					</p>
				</div>
			</li>
		</ul>

		<NcDialog
			:open="formOpen"
			:name="isEdit ? t('maintenance_tracker', 'Edit gas station') : t('maintenance_tracker', 'Add gas station')"
			:buttons="buttons"
			isForm
			size="normal"
			@submit="save"
			@update:open="formOpen = $event">
			<div class="form-stack">
				<NcNoteCard v-if="formError" type="error">
					<p role="alert">
						{{ formError }}
					</p>
				</NcNoteCard>
				<NcTextField
					v-model="draft.name"
					:label="t('maintenance_tracker', 'Station name')"
					maxlength="255"
					required />
				<NcTextField
					v-model="draft.address"
					:label="t('maintenance_tracker', 'Address (optional)')"
					maxlength="500" />
				<NcTextField
					v-model="draft.phone"
					:label="t('maintenance_tracker', 'Phone (optional)')"
					maxlength="64" />
				<div class="form-row">
					<NcTextField
						v-model="draft.latitude"
						:label="t('maintenance_tracker', 'Latitude (optional)')"
						inputmode="decimal" />
					<NcTextField
						v-model="draft.longitude"
						:label="t('maintenance_tracker', 'Longitude (optional)')"
						inputmode="decimal" />
					<NcButton
						variant="tertiary"
						:disabled="locating"
						@click="useCurrentLocation">
						<template #icon>
							<NcIconSvgWrapper :path="mdiCrosshairsGps" />
						</template>
						{{ locating ? t('maintenance_tracker', 'Locating…') : t('maintenance_tracker', 'Use my location') }}
					</NcButton>
				</div>
				<NcTextArea
					v-model="draft.notes"
					:label="t('maintenance_tracker', 'Notes (optional)')"
					:rows="3" />
			</div>
		</NcDialog>

		<ConfirmDialog
			:open="removing !== null"
			:name="t('maintenance_tracker', 'Delete gas station')"
			:message="removing ? t('maintenance_tracker', 'Delete “{name}”? Existing fill-up records keep the station name.', { name: removing.name }) : ''"
			:confirmLabel="t('maintenance_tracker', 'Delete')"
			:busy="busy"
			@update:open="$event ? undefined : (removing = null)"
			@confirm="remove" />
	</div>
</template>

<style scoped>
.stations-page {
	max-width: 900px;
}

.list {
	margin: 0;
	padding: 0;
	list-style: none;
}

.station-details {
	margin: 0 0 12px;
	padding: 8px 16px;
	border-inline-start: 2px solid var(--color-border);
	font-size: 13px;
}

.station-details p {
	margin: 4px 0;
}

.prewrap-text {
	white-space: pre-wrap;
	overflow-wrap: break-word;
}

.form-stack {
	display: grid;
	gap: 12px;
	padding-bottom: 8px;
}

.form-row {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
	gap: 10px;
	align-items: end;
}

.muted {
	color: var(--color-text-maxcontrast);
}
</style>
