/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Node } from '@nextcloud/files'
import type { AdminLock } from './types.ts'

import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { logger } from './services/logger.ts'

/**
 *
 * @param node Node
 */
export async function lockFile(node: Node) {
	const result = await axios.put(generateOcsUrl(`/apps/files_lock/lock/${node.fileid}`))
	logger.debug('lock result', result)
	return result?.data?.ocs?.data
}

/**
 *
 * @param node Node
 */
export async function unlockFile(node: Node) {
	const result = await axios.delete(generateOcsUrl(`/apps/files_lock/lock/${node.fileid}`))
	logger.debug('lock result', result)
	return result?.data?.ocs?.data
}

/**
 * One page of all current locks, for admins
 *
 * @param after id of the last lock of the previous page
 */
export async function listLocks(after = 0): Promise<{ locks: AdminLock[], next: number | null }> {
	const result = await axios.get(generateOcsUrl('/apps/files_lock/admin/locks'), { params: { after } })
	return result.data.ocs.data
}

/**
 * Remove the lock of a file whoever holds it, for admins.
 * A file that is no longer locked (404) counts as success.
 *
 * @param fileId id of the locked file
 */
export async function forceUnlock(fileId: number) {
	await axios.delete(generateOcsUrl(`/apps/files_lock/admin/locks/${fileId}`), {
		validateStatus: (status) => (status >= 200 && status < 300) || status === 404,
	})
}
