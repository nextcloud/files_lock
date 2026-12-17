<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { AdminLock } from '../types.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { forceUnlock, listLocks } from '../api.ts'
import { logger } from '../services/logger.ts'
import { LockType } from '../types.ts'

const DAY = 24 * 60 * 60

const ageOptions = [
	{ label: t('files_lock', 'Any age'), seconds: 0 },
	{ label: t('files_lock', 'Older than 1 day'), seconds: DAY },
	{ label: t('files_lock', 'Older than 7 days'), seconds: 7 * DAY },
	{ label: t('files_lock', 'Older than 30 days'), seconds: 30 * DAY },
]

const typeLabels: Record<LockType, string> = {
	[LockType.User]: t('files_lock', 'Manual'),
	[LockType.App]: t('files_lock', 'App'),
	[LockType.Token]: t('files_lock', 'Client'),
}

const user = ref('')
const age = ref(ageOptions[0]!)
const locks = ref<AdminLock[]>([])
const next = ref<number | null>(null)
// cursors of the pages before the current one, the current page starts at the last one
const cursors = ref<number[]>([0])
const loading = ref(false)

/**
 * Replace the table with the page starting at the last cursor
 */
async function load() {
	loading.value = true
	try {
		const page = await listLocks({
			before: cursors.value.at(-1)!,
			user: user.value.trim(),
			olderThan: age.value.seconds,
		})
		locks.value = page.locks
		next.value = page.next
	} catch (error) {
		logger.error('Failed to load locks', { error })
		showError(t('files_lock', 'Could not load the locked files'))
	} finally {
		loading.value = false
	}
}

/**
 * Start again from the newest lock, after a filter changed
 */
function search() {
	cursors.value = [0]
	load()
}

/**
 * Show the next page
 */
function nextPage() {
	cursors.value.push(next.value!)
	load()
}

/**
 * Show the previous page
 */
function previousPage() {
	cursors.value.pop()
	load()
}

/**
 * Remove a lock and its row
 *
 * @param lock the lock to remove
 */
async function unlock(lock: AdminLock) {
	try {
		await forceUnlock(lock.fileId)
		locks.value = locks.value.filter((item) => item.id !== lock.id)
	} catch (error) {
		logger.error('Failed to unlock file', { error })
		showError(t('files_lock', 'Could not unlock the file'))
	}
}

watch(age, search)
onMounted(load)
</script>

<template>
	<NcSettingsSection
		:name="t('files_lock', 'File locks')"
		:description="t('files_lock', 'Files that are currently locked, newest first. Unlocking a file that is still open in a client or editor may lead to a conflict when it is saved.')">
		<div :class="$style.filters">
			<NcTextField
				v-model="user"
				:label="t('files_lock', 'Lock owner (user ID)')"
				@change="search" />
			<NcSelect
				v-model="age"
				:inputLabel="t('files_lock', 'Lock age')"
				:options="ageOptions"
				:clearable="false" />
		</div>
		<p v-if="!loading && locks.length === 0">
			{{ t('files_lock', 'No files are locked') }}
		</p>
		<table v-else :class="$style.table">
			<thead>
				<tr>
					<th>{{ t('files_lock', 'File') }}</th>
					<th>{{ t('files_lock', 'Locked by') }}</th>
					<th>{{ t('files_lock', 'Type') }}</th>
					<th>{{ t('files_lock', 'Locked') }}</th>
					<th>{{ t('files_lock', 'Expires') }}</th>
					<th><span class="hidden-visually">{{ t('files_lock', 'Actions') }}</span></th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="lock in locks" :key="lock.id">
					<td>{{ lock.path ?? t('files_lock', 'Unknown file (ID {fileId})', { fileId: lock.fileId }) }}</td>
					<td :title="lock.userId">
						{{ lock.displayName || lock.userId }}
					</td>
					<td>{{ typeLabels[lock.type] }}</td>
					<td><NcDateTime :timestamp="lock.creation * 1000" /></td>
					<td>
						<NcDateTime v-if="lock.expiresAt !== null" :timestamp="lock.expiresAt * 1000" />
						<template v-else>
							{{ t('files_lock', 'Never') }}
						</template>
					</td>
					<td>
						<NcButton variant="secondary" @click="unlock(lock)">
							{{ t('files_lock', 'Unlock') }}
						</NcButton>
					</td>
				</tr>
			</tbody>
		</table>
		<div :class="$style.pagination">
			<NcButton v-if="cursors.length > 1" :disabled="loading" @click="previousPage">
				{{ t('files_lock', 'Previous page') }}
			</NcButton>
			<NcButton v-if="next !== null" :disabled="loading" @click="nextPage">
				{{ t('files_lock', 'Next page') }}
			</NcButton>
		</div>
	</NcSettingsSection>
</template>

<style module>
.filters {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: calc(2 * var(--default-grid-baseline));
	max-width: 700px;
	margin-block-end: calc(2 * var(--default-grid-baseline));
}

.filters > * {
	flex: 1 1 250px;
}

.table {
	width: 100%;
	margin-block-end: calc(2 * var(--default-grid-baseline));
}

.table th,
.table td {
	padding: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline));
	text-align: start;
}

.pagination {
	display: flex;
	gap: calc(2 * var(--default-grid-baseline));
}
</style>
