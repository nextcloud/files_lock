/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { User } from '@nextcloud/e2e-test-server'
import { login } from '@nextcloud/e2e-test-server/playwright'
import { expect } from '@playwright/test'
import { test } from '../support/fixtures/random-user.ts'

test('admin can see and remove the lock of another user', async ({ browser, baseURL, request, user }) => {
	const authorization = `Basic ${Buffer.from(`${user.userId}:${user.password}`).toString('base64')}`
	const filename = `locked-${user.userId}.txt`
	const upload = await request.put(`/remote.php/dav/files/${user.userId}/${filename}`, {
		headers: { Authorization: authorization },
		data: 'Test file content',
	})
	expect(upload.ok()).toBeTruthy()
	const lockUrl = `/ocs/v2.php/apps/files_lock/lock/${Number.parseInt(upload.headers()['oc-fileid'] ?? '')}`
	const lock = await request.put(lockUrl, {
		headers: { Authorization: authorization, 'OCS-APIRequest': 'true' },
	})
	expect(lock.ok()).toBeTruthy()

	const page = await browser.newPage({ storageState: undefined, baseURL })
	await login(page.request, new User('admin', 'admin'))
	await page.goto('settings/admin/server')

	const row = page.getByRole('row', { name: filename })
	await expect(row).toBeVisible()
	await expect(row).toContainText(user.userId)
	await expect(row.getByRole('cell').first(), 'the admin stylesheet is loaded').toHaveCSS('padding-inline-start', '8px')

	const owner = page.getByRole('textbox', { name: 'Lock owner (user ID)' })
	await owner.fill(`not-${user.userId}`)
	await owner.press('Enter')
	await expect(page.getByText('No files are locked')).toBeVisible()
	await owner.fill(user.userId)
	await owner.press('Enter')
	await expect(row).toBeVisible()

	await row.getByRole('button', { name: 'Unlock' }).click()
	await expect(row).not.toBeVisible()
	await page.close()

	const unlock = await request.delete(lockUrl, {
		headers: { Authorization: authorization, 'OCS-APIRequest': 'true' },
	})
	expect(unlock.status(), 'the file is no longer locked').toBe(412)
})

test('unlocking a lock that is already gone removes the row', async ({ browser, baseURL, request, user }) => {
	const authorization = `Basic ${Buffer.from(`${user.userId}:${user.password}`).toString('base64')}`
	const filename = `gone-${user.userId}.txt`
	const upload = await request.put(`/remote.php/dav/files/${user.userId}/${filename}`, {
		headers: { Authorization: authorization },
		data: 'Test file content',
	})
	expect(upload.ok()).toBeTruthy()
	const lockUrl = `/ocs/v2.php/apps/files_lock/lock/${Number.parseInt(upload.headers()['oc-fileid'] ?? '')}`
	const headers = { Authorization: authorization, 'OCS-APIRequest': 'true' }
	expect((await request.put(lockUrl, { headers })).ok()).toBeTruthy()

	const page = await browser.newPage({ storageState: undefined, baseURL })
	await login(page.request, new User('admin', 'admin'))
	await page.goto('settings/admin/server')
	const row = page.getByRole('row', { name: filename })
	await expect(row).toBeVisible()

	expect((await request.delete(lockUrl, { headers })).ok()).toBeTruthy()
	await row.getByRole('button', { name: 'Unlock' }).click()

	await expect(row).not.toBeVisible()
	await expect(page.getByText('Could not unlock the file')).not.toBeVisible()
	await page.close()
})
