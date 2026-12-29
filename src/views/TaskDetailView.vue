<!--
  SPDX-FileCopyrightText: 2026 Alan Johnson
  SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { Activity, Asset, Component, MaintenanceForecastItem, Meter, WorkDefinition, WorkGroup } from '../types.ts'

import { mdiArrowLeft, mdiPaperclip, mdiPencilOutline, mdiWrenchOutline } from '@mdi/js'
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import EvidencePanel from '../components/EvidencePanel.vue'
import LogMaintenanceDialog from '../components/LogMaintenanceDialog.vue'
import PageHeader from '../components/PageHeader.vue'
import StateBadge from '../components/StateBadge.vue'
import TaskFormDialog from '../components/TaskFormDialog.vue'
import { errorMessage, forecastLabel, formatDate, scheduleLabel } from '../format.ts'
import { n, t } from '../l10n.ts'
import {
	getActivities,
	getComponents,
	getMaintenanceForecast,
	getMeters,
	getWorkDefinition,
	getWorkGroups,
} from '../services/api.ts'
import { can, loadAssets, state } from '../store.ts'

const props = defineProps<{ uuid: string, definitionUuid: string }>()
const router = useRouter()

const asset = ref<Asset | null>(null)
const definition = ref<WorkDefinition | null>(null)
const forecastItem = ref<MaintenanceForecastItem | null>(null)
const completions = ref<Activity[]>([])
const meters = ref<Meter[]>([])
const components = ref<Component[]>([])
const groups = ref<WorkGroup[]>([])
const loading = ref(true)
const error = ref('')
const editOpen = ref(false)
const logOpen = ref(false)

const componentName = computed(() => components.value.find((c) => c.uuid === definition.value?.componentUuid)?.name ?? '')
const groupName = computed(() => groups.value.find((g) => g.uuid === definition.value?.groupUuid)?.name ?? '')

async function load(): Promise<void> {
	loading.value = true
	error.value = ''
	try {
		if (!state.assetsLoaded) {
			await loadAssets()
		}
		asset.value = state.assets.find((item) => item.uuid === props.uuid) ?? null
		const [def, forecast, activityList, meterList, componentList, groupList] = await Promise.all([
			getWorkDefinition(props.definitionUuid),
			getMaintenanceForecast(props.uuid),
			getActivities(props.uuid),
			getMeters(props.uuid),
			getComponents(props.uuid),
			getWorkGroups(props.uuid),
		])
		definition.value = def
		state.pageTitle = def.title
		forecastItem.value = forecast.items.find((entry) => entry.definition.uuid === def.uuid) ?? null
		completions.value = activityList.items
			.filter((activity) => activity.items.some((item) => item.definitionUuid === def.uuid))
			.sort((left, right) => right.performedAt.localeCompare(left.performedAt))
		meters.value = meterList.items
		components.value = componentList.items
		groups.value = groupList.items
	} catch (reason) {
		error.value = errorMessage(reason)
	} finally {
		loading.value = false
	}
}

watch(() => [props.uuid, props.definitionUuid, state.generation], load)
onMounted(load)
</script>

<template>
	<div class="detail-page">
		<div class="back-row">
			<NcButton
				variant="tertiary"
				@click="router.push({ name: 'item', params: { uuid: props.uuid, tab: 'tasks' } })">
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
		<template v-else-if="definition">
			<PageHeader
				:title="definition.title"
				:subtitle="[scheduleLabel(definition.schedule), componentName, groupName].filter(Boolean).join(' · ')">
				<template #actions>
					<NcButton
						v-if="can.log"
						variant="primary"
						@click="logOpen = true">
						<template #icon>
							<NcIconSvgWrapper :path="mdiWrenchOutline" />
						</template>
						{{ t('maintenance_tracker', 'Log completion') }}
					</NcButton>
					<NcButton
						v-if="can.manageInventory"
						@click="editOpen = true">
						<template #icon>
							<NcIconSvgWrapper :path="mdiPencilOutline" />
						</template>
						{{ t('maintenance_tracker', 'Edit task') }}
					</NcButton>
				</template>
			</PageHeader>

			<div v-if="forecastItem" class="status-row">
				<StateBadge :state="forecastItem.forecast.state" :label="forecastLabel(forecastItem.forecast.state)" />
			</div>

			<section v-if="definition.instructions" class="detail-section">
				<h2>{{ t('maintenance_tracker', 'Instructions') }}</h2>
				<p class="prewrap-text">
					{{ definition.instructions }}
				</p>
			</section>

			<section v-if="definition.notes" class="detail-section">
				<h2>{{ t('maintenance_tracker', 'Notes') }}</h2>
				<p class="prewrap-text">
					{{ definition.notes }}
				</p>
			</section>

			<section class="detail-section">
				<h2>{{ t('maintenance_tracker', 'Manuals and files') }}</h2>
				<EvidencePanel
					:assetUuid="props.uuid"
					targetType="work_definition"
					:targetUuid="definition.uuid"
					:heading="t('maintenance_tracker', 'Manuals and files for this task')" />
			</section>

			<section class="detail-section">
				<h2>{{ t('maintenance_tracker', 'Completion history') }}</h2>
				<p v-if="completions.length === 0" class="muted">
					{{ t('maintenance_tracker', 'This task has not been logged yet.') }}
				</p>
				<ol v-else class="completion-list">
					<li v-for="activity in completions" :key="activity.uuid" class="completion-item">
						<RouterLink
							class="completion-link"
							:to="{ name: 'log-detail', params: { uuid: props.uuid, activityUuid: activity.uuid } }">
							<div class="completion-head">
								<strong>{{ formatDate(activity.performedAt) }}</strong>
								<span v-if="activity.summary" class="muted"> · {{ activity.summary }}</span>
								<span
									v-if="(activity.evidenceCount ?? 0) > 0"
									class="attachment-indicator"
									role="img"
									:aria-label="n('maintenance_tracker', '%n attachment', '%n attachments', activity.evidenceCount ?? 0)">
									<NcIconSvgWrapper :path="mdiPaperclip" :size="16" />
									<span aria-hidden="true">{{ activity.evidenceCount }}</span>
								</span>
							</div>
							<div v-if="activity.meters.length > 0 || (activity.parts?.length ?? 0) > 0" class="completion-facts muted">
								<span v-for="meter in activity.meters" :key="meter.uuid">
									{{ t('maintenance_tracker', '{meter}: {value} {unit}', { meter: meter.meterName, value: meter.originalValue, unit: meter.originalUnit }) }}
								</span>
								<span v-for="part in activity.parts ?? []" :key="part.uuid">
									{{ t('maintenance_tracker', '{quantity} {unit} {part}', { quantity: part.quantity, unit: part.unit, part: part.description }) }}
								</span>
							</div>
							<p v-if="activity.lastEditedAt" class="edited-meta muted">
								{{ t('maintenance_tracker', 'Edited {date} by {user}', { date: formatDate(activity.lastEditedAt), user: activity.lastEditedBy ?? '' }) }}
							</p>
						</RouterLink>
					</li>
				</ol>
			</section>

			<TaskFormDialog
				v-if="editOpen"
				:open="editOpen"
				:assetUuid="props.uuid"
				:definition="definition"
				:meters="meters"
				:components="components"
				:groups="groups"
				@close="editOpen = false"
				@saved="load" />

			<LogMaintenanceDialog
				v-if="logOpen && asset"
				:open="logOpen"
				:assets="[asset]"
				:initialAssetUuid="props.uuid"
				:initialDefinitionUuid="definition.uuid"
				@close="logOpen = false"
				@saved="load" />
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

.status-row {
	margin-bottom: 16px;
}

.detail-section {
	margin-top: 24px;
}

.detail-section h2 {
	margin: 0 0 8px;
	font-size: 16px;
}

.prewrap-text {
	margin: 0;
	white-space: pre-wrap;
	overflow-wrap: break-word;
}

.completion-list {
	display: grid;
	gap: 8px;
	margin: 0;
	padding: 0;
	list-style: none;
}

.completion-item {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.completion-link {
	display: block;
	padding: 12px 14px;
	color: inherit;
	text-decoration: none;
}

.completion-link:hover,
.completion-link:focus-visible {
	background: var(--color-background-hover);
}

.completion-head {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px;
}

.completion-facts {
	display: flex;
	flex-wrap: wrap;
	gap: 12px;
	margin-top: 4px;
	font-size: 13px;
}

.edited-meta {
	margin: 4px 0 0;
	font-size: 12px;
}

.attachment-indicator {
	display: inline-flex;
	align-items: center;
	gap: 2px;
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.muted {
	color: var(--color-text-maxcontrast);
}
</style>
