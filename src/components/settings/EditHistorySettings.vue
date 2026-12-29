<!--
  SPDX-FileCopyrightText: 2026 Alan Johnson
  SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { EditPolicy, EditPolicyMode } from '../../types.ts'

import { onMounted, reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import SelectField from '../SelectField.vue'
import { errorMessage } from '../../format.ts'
import { t } from '../../l10n.ts'
import { getEditPolicy, updateEditPolicy } from '../../services/api.ts'
import { can } from '../../store.ts'

const policy = ref<EditPolicy | null>(null)
const draft = reactive<{ mode: EditPolicyMode, windowDays: string }>({
	mode: 'always',
	windowDays: '30',
})
const busy = ref(false)
const error = ref('')
const status = ref('')

const modeOptions = [
	{ value: 'always', label: t('maintenance_tracker', 'Always allow editing past entries') },
	{ value: 'within_days', label: t('maintenance_tracker', 'Allow full edits within a number of days') },
	{ value: 'never', label: t('maintenance_tracker', 'Never allow full edits after creation (notes and attachments only)') },
]

function apply(value: EditPolicy): void {
	policy.value = value
	draft.mode = value.mode
	draft.windowDays = String(value.windowDays)
}

async function save(): Promise<void> {
	busy.value = true
	error.value = ''
	status.value = ''
	try {
		const days = Number.parseInt(draft.windowDays, 10)
		const payload: { mode: EditPolicyMode, windowDays?: number } = { mode: draft.mode }
		if (draft.mode === 'within_days' || (Number.isInteger(days) && days >= 1)) {
			payload.windowDays = days
		}
		apply(await updateEditPolicy(policy.value?.revision ?? 0, payload))
		status.value = t('maintenance_tracker', 'Saved.')
	} catch (reason) {
		error.value = errorMessage(reason)
	} finally {
		busy.value = false
	}
}

onMounted(async () => {
	try {
		apply(await getEditPolicy())
	} catch (reason) {
		error.value = errorMessage(reason)
	}
})
</script>

<template>
	<div class="mt-section">
		<NcNoteCard v-if="error" type="error">
			<p role="alert">
				{{ error }}
			</p>
		</NcNoteCard>
		<NcNoteCard v-if="status" type="success">
			<p role="status">
				{{ status }}
			</p>
		</NcNoteCard>
		<p class="muted">
			{{ t('maintenance_tracker', 'Controls whether owners and managers can edit dates, meter readings, parts, and costs on past log entries. Notes and attachments remain editable, and every edit is recorded in the entry’s audit history.') }}
		</p>
		<form v-if="policy" class="inline-form" @submit.prevent="save">
			<SelectField
				v-model="draft.mode"
				:label="t('maintenance_tracker', 'Editing past entries')"
				:options="modeOptions"
				:disabled="!can.manageInventory" />
			<NcTextField
				v-if="draft.mode === 'within_days'"
				v-model="draft.windowDays"
				:label="t('maintenance_tracker', 'Days after creation when full edits are allowed')"
				inputmode="numeric"
				:disabled="!can.manageInventory"
				required />
			<p v-if="!can.manageInventory" class="muted">
				{{ t('maintenance_tracker', 'Only workspace owners and managers can change this setting.') }}
			</p>
			<NcButton
				v-if="can.manageInventory"
				type="submit"
				variant="primary"
				:disabled="busy">
				{{ t('maintenance_tracker', 'Save') }}
			</NcButton>
		</form>
	</div>
</template>
