<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup lang="ts">
import type { AdminLock } from '../types.ts'

import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTime from '@nextcloud/vue/components/NcDateTime'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import { forceUnlock, listLocks } from '../api.ts'
import { logger } from '../services/logger.ts'
import { LockType } from '../types.ts'

const locks = ref<AdminLock[]>([])
const next = ref<number | null>(null)
const loading = ref(false)

const typeLabels: Record<LockType, string> = {
	[LockType.User]: t('files_lock', 'Manual'),
	[LockType.App]: t('files_lock', 'App'),
	[LockType.Token]: t('files_lock', 'Client'),
}

/**
 * Load the next page of locks
 */
async function loadMore() {
	loading.value = true
	try {
		const page = await listLocks(next.value ?? 0)
		locks.value.push(...page.locks)
		next.value = page.next
	} catch (error) {
		logger.error('Failed to load locks', { error })
		showError(t('files_lock', 'Could not load the locked files'))
	} finally {
		loading.value = false
	}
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

onMounted(loadMore)
</script>

<template>
	<NcSettingsSection
		:name="t('files_lock', 'File locks')"
		:description="t('files_lock', 'Files that are currently locked. Unlocking a file that is still open in a client or editor may lead to a conflict when it is saved.')">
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
		<NcButton v-if="next !== null" :disabled="loading" @click="loadMore">
			{{ t('files_lock', 'Show more') }}
		</NcButton>
	</NcSettingsSection>
</template>

<style module>
.table {
	width: 100%;
	margin-block-end: calc(2 * var(--default-grid-baseline));
}

.table th,
.table td {
	padding: var(--default-grid-baseline) calc(2 * var(--default-grid-baseline));
	text-align: start;
}
</style>
