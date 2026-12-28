<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Controller;

use OCA\FilesLock\AppInfo\Application;
use OCA\FilesLock\Db\LocksRequest;
use OCA\FilesLock\Exceptions\LockNotFoundException;
use OCA\FilesLock\Model\FileLock;
use OCA\FilesLock\Service\LockService;
use OCA\FilesLock\Settings\Admin;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IFileAccess;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\Lock\ILock;
use OCP\Files\NotFoundException;
use OCP\IRequest;

class AdminController extends OCSController {
	public const int MAX_PAGE_SIZE = 200;

	public function __construct(
		IRequest $request,
		private readonly LocksRequest $locksRequest,
		private readonly LockService $lockService,
		private readonly IFileAccess $fileAccess,
		private readonly IUserMountCache $userMountCache,
		private readonly ITimeFactory $timeFactory,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * List current locks, newest first
	 *
	 * @param int $before Return locks with an id below this one, pass `next` of the previous page
	 * @param int $limit Page size, capped at MAX_PAGE_SIZE
	 * @param string $user Only locks of this owner (user id, or app id for app locks)
	 * @param int $olderThan Only locks created more than this many seconds ago
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	public function index(int $before = 0, int $limit = 50, string $user = '', int $olderThan = 0): DataResponse {
		$limit = max(1, min($limit, self::MAX_PAGE_SIZE));
		$locks = $this->locksRequest->getPage(
			$before,
			$limit + 1,
			$user !== '' ? $user : null,
			$olderThan > 0 ? $this->timeFactory->getTime() - $olderThan : null,
		);
		$hasMore = count($locks) > $limit;
		$locks = array_slice($locks, 0, $limit);

		$files = $this->fileAccess->getByFileIds(array_map(static fn (FileLock $lock): int => $lock->getFileId(), $locks));

		return new DataResponse([
			'locks' => array_map(fn (FileLock $lock): array => [
				'id' => $lock->getId(),
				'fileId' => $lock->getFileId(),
				'path' => isset($files[$lock->getFileId()]) ? $this->getDisplayPath($lock, $files[$lock->getFileId()]) : null,
				'userId' => $lock->getOwner(),
				'displayName' => $lock->getDisplayName(),
				'type' => $lock->getType(),
				'creation' => $lock->getCreatedAt(),
				'expiresAt' => $lock->getTimeout() > 0 ? $lock->getCreatedAt() + $lock->getTimeout() : null,
			], $locks),
			'next' => $hasMore ? $locks[array_key_last($locks)]->getId() : null,
		]);
	}

	/**
	 * The path as the lock owner sees it, because the path inside the storage is
	 * the same for equally named files in different homes or team folders.
	 * App locks have no user to resolve it for.
	 */
	private function getDisplayPath(FileLock $lock, ICacheEntry $file): ?string {
		if ($lock->getType() !== ILock::TYPE_APP) {
			$mounts = $this->userMountCache->getMountsForFileId($lock->getFileId(), $lock->getOwner());
			if ($mounts !== []) {
				// the mount point of a single shared file ends with a slash
				return rtrim($mounts[0]->getPath(), '/');
			}
		}
		// empty for the root of a storage, like a single file from a federated share
		return $file->getPath() ?: null;
	}

	/**
	 * Remove the lock of a file, whoever holds it
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	public function unlock(int $fileId): DataResponse {
		try {
			try {
				$this->lockService->unlockFile($fileId, '', true);
			} catch (NotFoundException) {
				// the locked file is gone, drop the leftover lock row
				$this->lockService->removeLocks([$this->lockService->getLockFromFileId($fileId)]);
			}
		} catch (LockNotFoundException) {
			return new DataResponse([], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse([]);
	}
}
