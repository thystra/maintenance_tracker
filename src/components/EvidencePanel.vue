<!--
  SPDX-FileCopyrightText: 2026 Alan Johnson
  SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { Evidence, EvidenceKind, EvidenceTargetType } from '../evidenceTypes.ts'

import { mdiCloudUploadOutline, mdiFolderOutline } from '@mdi/js'
import { getFilePickerBuilder } from '@nextcloud/dialogs'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import SelectField from './SelectField.vue'
import { formatDate } from '../format.ts'
import { volumeUnitLabel } from '../fuelFormat.ts'
import { t } from '../l10n.ts'
import { getActivities, getWorkDefinitions } from '../services/api.ts'
import { getAssetCosts } from '../services/catalogApi.ts'
import { archiveEvidence, attachEvidence, getUploadTarget, linkEvidence, listEvidence, unlinkEvidence, updateEvidence, uploadToFiles } from '../services/evidenceApi.ts'
import { getFuelTickets } from '../services/fuelApi.ts'
import { can } from '../store.ts'

import '@nextcloud/dialogs/style.css'

const props = defineProps<{ targetType: EvidenceTargetType, targetUuid: string, compact?: boolean, assetUuid?: string }>()
const emit = defineEmits<{ (event: 'changed'): void }>()

const kinds: EvidenceKind[] = ['photo', 'receipt', 'invoice', 'document', 'video', 'other']
const items = ref<Evidence[]>([])
const kind = ref<string | null>('receipt')
const kindLabels: Record<EvidenceKind, string> = {
	photo: t('maintenance_tracker', 'Photo'),
	receipt: t('maintenance_tracker', 'Receipt'),
	invoice: t('maintenance_tracker', 'Invoice'),
	document: t('maintenance_tracker', 'Document'),
	video: t('maintenance_tracker', 'Video'),
	other: t('maintenance_tracker', 'Other'),
}
const kindOptions = computed(() => kinds.map((value) => ({ value, label: kindLabels[value] })))
const selectedKind = (): EvidenceKind => (kinds as string[]).includes(kind.value ?? '') ? kind.value as EvidenceKind : 'other'
const error = ref('')
const failures = ref<string[]>([])
const progress = ref('')
const busy = ref(false)
const fileInput = ref<HTMLInputElement | null>(null)
/** Optional memo applied to every file in the next upload or attach. */
const newMemo = ref('')

const availabilityText: Record<Evidence['availability'], string> = {
	available: '',
	not_shared: t('maintenance_tracker', 'Not shared with you in Files'),
	missing: t('maintenance_tracker', 'File was deleted or is no longer reachable'),
}

const targetLabels: Record<EvidenceTargetType, string> = {
	asset: t('maintenance_tracker', 'This item'),
	activity: t('maintenance_tracker', 'Maintenance record'),
	fuel: t('maintenance_tracker', 'Fill-up'),
	cost: t('maintenance_tracker', 'Cost'),
	work_definition: t('maintenance_tracker', 'Task'),
}
const linkTypeOptions = (['activity', 'fuel', 'cost', 'work_definition', 'asset'] as EvidenceTargetType[]).map((value) => ({ value, label: targetLabels[value] }))

/** The item whose records an attachment can be linked to. */
const assetUuid = computed(() => props.assetUuid ?? (props.targetType === 'asset' ? props.targetUuid : null))

/**
 * @param reason Thrown value.
 */
function readableError(reason: unknown): string {
	const status = (reason as { response?: { status?: number } })?.response?.status
	if (status === 507) {
		return t('maintenance_tracker', 'Not enough storage: uploads to the workspace folder count against the workspace owner\'s quota.')
	}
	if (status === 403) {
		return t('maintenance_tracker', 'You do not have permission to add files to the workspace folder.')
	}
	const message = (reason as { response?: { data?: { ocs?: { meta?: { message?: string } } } } })?.response?.data?.ocs?.meta?.message
	if (typeof message === 'string' && message !== '') {
		return message
	}
	return reason instanceof Error && reason.message !== '' ? reason.message : t('maintenance_tracker', 'The request could not be completed.')
}

/**
 * Only same-origin relative URLs from the server are bound to href/src.
 *
 * @param url Server-provided URL.
 */
function safeUrl(url: string | null | undefined): string | undefined {
	return typeof url === 'string' && url.startsWith('/') && !url.startsWith('//') ? url : undefined
}

/**
 * @param bytes Size in bytes.
 */
function size(bytes: number): string {
	return bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`
}

async function load(): Promise<void> {
	try {
		items.value = await listEvidence(props.targetType, props.targetUuid)
	} catch (reason) {
		error.value = readableError(reason)
	}
}

async function run(operation: () => Promise<unknown>): Promise<boolean> {
	busy.value = true
	error.value = ''
	failures.value = []
	let ok = true
	try {
		await operation()
	} catch (reason) {
		ok = false
		error.value = readableError(reason)
	}
	await load()
	busy.value = false
	emit('changed')
	return ok
}

/**
 * Attach several files one after another. A file that fails is reported by
 * name and the others are still attached.
 *
 * @param files Files to attach, each with a name for error messages.
 */
async function attachEach(files: { name: string, attach: () => Promise<unknown> }[]): Promise<void> {
	busy.value = true
	error.value = ''
	failures.value = []
	const failed: string[] = []
	let index = 0
	for (const file of files) {
		index++
		progress.value = files.length > 1
			? t('maintenance_tracker', 'Adding file {current} of {total}…', { current: String(index), total: String(files.length) })
			: t('maintenance_tracker', 'Adding file…')
		try {
			await file.attach()
		} catch (reason) {
			failed.push(t('maintenance_tracker', '{file}: {reason}', { file: file.name, reason: readableError(reason) }))
		}
	}
	progress.value = ''
	failures.value = failed
	if (failed.length < files.length) {
		newMemo.value = ''
	}
	await load()
	busy.value = false
	emit('changed')
}

function memo(): string | undefined {
	const text = newMemo.value.trim()
	return text === '' ? undefined : text
}

async function pickFromFiles(): Promise<void> {
	let paths: string[]
	try {
		paths = await getFilePickerBuilder(t('maintenance_tracker', 'Attach evidence from Files'))
			.setMultiSelect(true)
			.allowDirectories(false)
			.addButton({ label: t('maintenance_tracker', 'Attach'), variant: 'primary', callback: () => {} })
			.build()
			.pick()
	} catch {
		return
	}
	const notes = memo()
	await attachEach(paths.map((path) => ({
		name: path.split('/').filter(Boolean).pop() ?? path,
		attach: () => attachEvidence({ uuid: crypto.randomUUID(), kind: selectedKind(), notes, path, targetType: props.targetType, targetUuid: props.targetUuid }),
	})))
}

async function upload(event: Event): Promise<void> {
	const files = Array.from((event.target as HTMLInputElement).files ?? [])
	if (files.length === 0) {
		return
	}
	const notes = memo()
	await attachEach(files.map((file) => ({
		name: file.name,
		attach: async () => {
			const target = await getUploadTarget(props.targetType, props.targetUuid, file.name)
			if (!target.available || target.uploadPath === null) {
				throw new Error(target.reason ?? t('maintenance_tracker', 'The workspace evidence folder is not available to you.'))
			}
			if (!target.writable) {
				throw new Error(t('maintenance_tracker', 'Your role can view but not add files in the workspace folder.'))
			}
			if (target.quotaLimited && target.freeBytes !== null && file.size > target.freeBytes) {
				throw new Error(t('maintenance_tracker', 'Not enough storage left in the workspace owner\'s quota for this file.'))
			}
			const path = await uploadToFiles(target.uploadPath, file)
			await attachEvidence({ uuid: crypto.randomUUID(), kind: selectedKind(), title: file.name, notes, path, targetType: props.targetType, targetUuid: props.targetUuid })
		},
	})))
	if (fileInput.value) {
		fileInput.value.value = ''
	}
}

// Memo editing on existing attachments.
const linksFor = ref<string | null>(null)
const memoEdit = ref<string | null>(null)
const memoDraft = ref('')

function startMemoEdit(item: Evidence): void {
	memoEdit.value = item.uuid
	memoDraft.value = item.notes ?? ''
	linksFor.value = null
}

async function saveMemo(item: Evidence): Promise<void> {
	const text = memoDraft.value.trim()
	const ok = await run(() => updateEvidence(item.uuid, item.revision, { notes: text === '' ? null : text }))
	if (ok) {
		memoEdit.value = null
	}
}

// Linking an attachment to other records of the same item.
const linkType = ref<string | null>('activity')
const linkTarget = ref<string | null>(null)
const candidates = ref<Record<string, { value: string, label: string }[]>>({})
const labels = ref<Record<string, string>>({})
const candidatesLoaded = ref(false)
const candidatesError = ref('')

async function loadCandidates(): Promise<void> {
	const asset = assetUuid.value
	if (asset === null || candidatesLoaded.value) {
		return
	}
	candidatesError.value = ''
	const found: Record<string, string> = {}
	const next: Record<string, { value: string, label: string }[]> = {}
	const results = await Promise.allSettled([getActivities(asset), getFuelTickets(asset), getAssetCosts(asset), getWorkDefinitions(asset)])
	const [activities, fuel, costs, definitions] = results
	if (activities.status === 'fulfilled') {
		next.activity = activities.value.items.map((activity) => {
			const label = [activity.items.map((item) => item.title).join(', ') || activity.summary || t('maintenance_tracker', 'Maintenance record'), formatDate(activity.performedAt)].filter(Boolean).join(' · ')
			found[`activity:${activity.uuid}`] = label
			return { value: activity.uuid, label }
		})
	}
	if (fuel.status === 'fulfilled') {
		next.fuel = fuel.value.items.map((ticket) => {
			const label = [formatDate(ticket.filledAt), t('maintenance_tracker', '{volume} {volumeUnit}', { volume: ticket.volume, volumeUnit: volumeUnitLabel(ticket.volumeUnit) }), ticket.station].filter(Boolean).join(' · ')
			found[`fuel:${ticket.uuid}`] = label
			return { value: ticket.uuid, label }
		})
	}
	if (costs.status === 'fulfilled') {
		next.cost = costs.value.items.map((entry) => {
			const label = [entry.description, formatDate(entry.incurredOn)].filter(Boolean).join(' · ')
			found[`cost:${entry.uuid}`] = label
			return { value: entry.uuid, label }
		})
	}
	if (definitions.status === 'fulfilled') {
		next.work_definition = definitions.value.items.map((definition) => {
			found[`work_definition:${definition.uuid}`] = definition.title
			return { value: definition.uuid, label: definition.title }
		})
	}
	next.asset = [{ value: asset, label: t('maintenance_tracker', 'This item') }]
	found[`asset:${asset}`] = t('maintenance_tracker', 'This item')
	if (results.some((result) => result.status === 'rejected')) {
		candidatesError.value = t('maintenance_tracker', 'Some records could not be loaded.')
	}
	candidates.value = next
	labels.value = found
	candidatesLoaded.value = results.every((result) => result.status === 'fulfilled')
}

async function toggleLinks(item: Evidence): Promise<void> {
	memoEdit.value = null
	linkTarget.value = null
	linksFor.value = linksFor.value === item.uuid ? null : item.uuid
	if (linksFor.value !== null) {
		await loadCandidates()
	}
}

function linkLabel(link: { targetType: EvidenceTargetType, targetUuid: string }): string {
	if (link.targetType === props.targetType && link.targetUuid === props.targetUuid) {
		return t('maintenance_tracker', '{type} (shown here)', { type: targetLabels[link.targetType] ?? link.targetType })
	}
	const label = labels.value[`${link.targetType}:${link.targetUuid}`]
	return label === undefined ? (targetLabels[link.targetType] ?? link.targetType) : `${targetLabels[link.targetType] ?? link.targetType}: ${label}`
}

const linkTargetOptions = computed(() => {
	const item = items.value.find((candidate) => candidate.uuid === linksFor.value)
	const type = linkType.value ?? ''
	return (candidates.value[type] ?? []).filter((option) => !(item?.links ?? []).some((link) => link.targetType === type && link.targetUuid === option.value))
})

async function addLink(item: Evidence): Promise<void> {
	const type = linkType.value as EvidenceTargetType | null
	const target = linkTarget.value
	if (type === null || target === null) {
		return
	}
	const ok = await run(() => linkEvidence(item.uuid, type, target))
	if (ok) {
		linkTarget.value = null
	}
}

async function removeLink(item: Evidence, link: { targetType: EvidenceTargetType, targetUuid: string }): Promise<void> {
	await run(() => unlinkEvidence(item.uuid, link.targetType, link.targetUuid))
}

onMounted(load)
</script>

<template>
	<section class="evidence-panel" :class="{ compact }">
		<p v-if="!compact" class="muted">
			{{ t('maintenance_tracker', 'Photos, receipts and manuals. Files stay in Nextcloud Files; this only links them.') }}
		</p>
		<NcNoteCard v-if="error" type="error">
			<p role="alert">
				{{ error }}
			</p>
		</NcNoteCard>
		<NcNoteCard v-if="failures.length > 0" type="error">
			<div role="alert">
				<p>{{ t('maintenance_tracker', 'Some files could not be added. The others were attached.') }}</p>
				<ul class="evidence-failures">
					<li v-for="failure in failures" :key="failure">
						{{ failure }}
					</li>
				</ul>
			</div>
		</NcNoteCard>
		<p v-if="progress" class="muted" role="status">
			{{ progress }}
		</p>
		<p v-if="items.length === 0 && !compact" class="muted">
			{{ t('maintenance_tracker', 'No files attached yet.') }}
		</p>
		<ul v-if="items.length > 0" class="evidence-list">
			<li v-for="item in items" :key="item.uuid">
				<img
					v-if="safeUrl(item.file?.previewUrl)"
					:src="safeUrl(item.file?.previewUrl)"
					alt=""
					class="evidence-thumb"
					loading="lazy">
				<span class="evidence-text">
					<a
						v-if="item.file && safeUrl(item.file.filesUrl)"
						:href="safeUrl(item.file.filesUrl)"
						target="_blank"
						rel="noopener noreferrer">{{ item.title }}</a>
					<strong v-else>{{ item.title }}</strong>
					<span class="muted"> · {{ kindLabels[item.kind] ?? item.kind }} · {{ size(item.size) }}<template v-if="item.storage === 'workspace'"> {{ t('maintenance_tracker', '· workspace folder') }}</template></span>
					<em v-if="item.availability !== 'available'"> · {{ availabilityText[item.availability] }}</em>
					<em v-else-if="item.file?.changed"> {{ t('maintenance_tracker', '· file changed since it was attached') }}</em>
					<span v-if="item.notes && memoEdit !== item.uuid" class="evidence-memo">{{ item.notes }}</span>
				</span>
				<span class="evidence-buttons">
					<NcButton
						v-if="item.canChange"
						variant="tertiary"
						:disabled="busy"
						@click="startMemoEdit(item)">
						{{ item.notes ? t('maintenance_tracker', 'Edit memo') : t('maintenance_tracker', 'Add memo') }}
					</NcButton>
					<NcButton
						v-if="assetUuid !== null"
						variant="tertiary"
						:disabled="busy"
						:aria-expanded="linksFor === item.uuid ? 'true' : 'false'"
						@click="toggleLinks(item)">
						{{ t('maintenance_tracker', 'Links') }}
					</NcButton>
					<NcButton
						v-if="item.canChange"
						variant="tertiary"
						:disabled="busy"
						:title="t('maintenance_tracker', 'Removes the link; the file stays in Files')"
						@click="run(() => archiveEvidence(item.uuid, item.revision))">
						{{ t('maintenance_tracker', 'Remove') }}
					</NcButton>
				</span>
				<div v-if="memoEdit === item.uuid" class="evidence-editor">
					<NcTextArea
						v-model="memoDraft"
						:label="t('maintenance_tracker', 'Memo: what this file is for')"
						:maxlength="2000"
						resize="vertical" />
					<div class="evidence-editor__actions">
						<NcButton variant="primary" :disabled="busy" @click="saveMemo(item)">
							{{ t('maintenance_tracker', 'Save memo') }}
						</NcButton>
						<NcButton :disabled="busy" @click="memoEdit = null">
							{{ t('maintenance_tracker', 'Cancel') }}
						</NcButton>
					</div>
				</div>
				<div v-if="linksFor === item.uuid" class="evidence-editor">
					<p class="evidence-editor__title">
						{{ t('maintenance_tracker', 'Linked to') }}
					</p>
					<ul class="evidence-links">
						<li v-for="link in item.links" :key="`${link.targetType}:${link.targetUuid}`">
							<span class="evidence-link-label">{{ linkLabel(link) }}</span>
							<NcButton
								v-if="item.canChange && item.links.length > 1"
								variant="tertiary"
								:disabled="busy"
								@click="removeLink(item, link)">
								{{ t('maintenance_tracker', 'Unlink') }}
							</NcButton>
						</li>
					</ul>
					<p v-if="candidatesError" class="muted">
						{{ candidatesError }}
					</p>
					<div v-if="can.log" class="evidence-link-add">
						<SelectField
							v-model="linkType"
							:options="linkTypeOptions"
							:label="t('maintenance_tracker', 'Link to')"
							@update:modelValue="linkTarget = null" />
						<SelectField
							v-model="linkTarget"
							:options="linkTargetOptions"
							:label="t('maintenance_tracker', 'Record')"
							wrapLabels />
						<NcButton variant="primary" :disabled="busy || linkTarget === null" @click="addLink(item)">
							{{ t('maintenance_tracker', 'Add link') }}
						</NcButton>
					</div>
				</div>
			</li>
		</ul>
		<div class="evidence-actions">
			<div class="evidence-kind">
				<SelectField v-model="kind" :options="kindOptions" :label="t('maintenance_tracker', 'File type')" />
			</div>
			<NcButton :disabled="busy" @click="pickFromFiles">
				<template #icon>
					<NcIconSvgWrapper :path="mdiFolderOutline" />
				</template>
				{{ t('maintenance_tracker', 'Attach from Files') }}
			</NcButton>
			<NcButton :disabled="busy" @click="fileInput?.click()">
				<template #icon>
					<NcIconSvgWrapper :path="mdiCloudUploadOutline" />
				</template>
				{{ t('maintenance_tracker', 'Upload') }}
			</NcButton>
			<input
				ref="fileInput"
				class="hidden-visually"
				type="file"
				multiple
				tabindex="-1"
				:aria-label="t('maintenance_tracker', 'Upload files')"
				:disabled="busy"
				@change="upload">
		</div>
		<div class="evidence-new-memo">
			<NcTextArea
				v-model="newMemo"
				:label="t('maintenance_tracker', 'Memo for the next files (optional)')"
				:maxlength="2000"
				:disabled="busy"
				resize="vertical" />
		</div>
	</section>
</template>

<style scoped>
.evidence-panel {
	display: grid;
	gap: 8px;
}

.evidence-list {
	display: grid;
	gap: 6px;
	margin: 0;
	padding: 0;
	list-style: none;
}

.evidence-list li {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 6px 10px;
	min-width: 0;
}

.evidence-thumb {
	flex: 0 0 auto;
	width: 48px;
	height: 48px;
	border-radius: var(--border-radius);
	object-fit: cover;
}

.evidence-text {
	flex: 1 1 12rem;
	min-width: min(100%, 12rem);
	overflow-wrap: break-word;
}

.evidence-memo {
	display: block;
	margin-top: 2px;
	white-space: pre-wrap;
	overflow-wrap: break-word;
}

.evidence-buttons {
	display: flex;
	flex: 0 0 auto;
	flex-wrap: wrap;
	gap: 4px;
}

.evidence-editor {
	display: grid;
	flex-basis: 100%;
	gap: 8px;
	min-width: 0;
	padding: 8px 10px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.evidence-editor__title {
	margin: 0;
	font-weight: bold;
}

.evidence-editor__actions,
.evidence-link-add {
	display: flex;
	flex-wrap: wrap;
	align-items: end;
	gap: 8px;
}

.evidence-link-add > * {
	flex: 1 1 12rem;
	min-width: 0;
}

.evidence-link-add > :last-child {
	flex: 0 0 auto;
}

.evidence-links,
.evidence-failures {
	display: grid;
	gap: 4px;
	margin: 0;
	padding: 0;
	list-style: none;
}

.evidence-links li {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 4px 8px;
}

.evidence-link-label {
	flex: 1 1 12rem;
	min-width: 0;
	overflow-wrap: break-word;
}

.evidence-failures {
	padding-inline-start: 18px;
	list-style: disc;
	overflow-wrap: break-word;
}

/* Narrow screens: keep the thumbnail and the full filename on one line and
   move the buttons onto their own line underneath, so the text is never
   squeezed into a narrow column. */
@media (max-width: 640px) {
	.evidence-list li {
		align-items: flex-start;
	}

	.evidence-text {
		flex: 1 1 0;
		min-width: 0;
		padding-top: 2px;
	}

	.evidence-buttons {
		flex-basis: 100%;
		margin-inline-start: 0;
	}

	.evidence-link-add > :last-child {
		flex-basis: 100%;
	}
}

.evidence-text a {
	color: var(--color-primary-element);
	text-decoration: underline;
}

.evidence-actions {
	display: flex;
	flex-wrap: wrap;
	align-items: end;
	gap: 8px;
}

.evidence-kind {
	min-width: 180px;
}

.evidence-new-memo {
	max-width: 40rem;
}

.muted {
	color: var(--color-text-maxcontrast);
}
</style>
