<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\DAV;

use Exception;
use OCA\FilesLock\Exceptions\UnauthorizedUnlockException;
use OCA\FilesLock\Service\FileService;
use OCA\FilesLock\Service\LockService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\LockContext;
use OCP\Files\Lock\OwnerLockedException;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IUserSession;
use OCP\Server;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Locks\Backend\BackendInterface;
use Sabre\DAV\Locks\LockInfo;

class LockBackend implements BackendInterface {
	public function __construct(
		private FileService $fileService,
		private LockService $lockService,
		private bool $absolute,
		private IUserSession $userSession,
	) {
	}

	/**
	 * @param string $uri
	 * @param bool $returnChildLocks
	 *
	 * @return LockInfo[]
	 */
	public function getLocks($uri, $returnChildLocks): array {
		$locks = [];
		try {
			// TODO: check parent
			$file = $this->getFileFromUri($uri);
			$lock = $this->lockService->getLockFromFileId($file->getId());

			if ($lock->getType() === ILock::TYPE_USER && $lock->getOwner() === $this->userSession->getUser()?->getUID()) {
				return [];
			}

			$lock->setUri($uri);

			return [$lock->toLockInfo()];
		} catch (Exception $e) {
			return $locks;
		}
	}

	/**
	 * Locks a uri
	 *
	 * @param string $uri
	 * @param LockInfo $lockInfo
	 *
	 * @return bool
	 */
	public function lock($uri, LockInfo $lockInfo): bool {
		try {
			$file = $this->getFileFromUri($uri);
			$lock = $this->lockService->lock(new LockContext(
				$file,
				ILock::TYPE_TOKEN,
				$lockInfo->token
			));

			$user = $this->userSession->getUser();
			if ($user === null) {
				return false;
			}

			$timeout = $lockInfo->timeout ?? 0;
			if ($timeout > 0) {
				// The lifetime counts from creation, which an update leaves untouched,
				// so a refresh has to add the time that has already elapsed.
				$timeout += Server::get(ITimeFactory::class)->getTime() - $lock->getCreatedAt();
			}

			$lock->setUserId($user->getUID());
			$lock->setTimeout($timeout);
			$lock->setToken($lockInfo->token);
			$lock->setDisplayName($lockInfo->owner);
			$lock->setScope($lockInfo->scope);
			$this->lockService->update($lock);
			return true;
		} catch (NotFoundException $e) {
			return true;
		} catch (OwnerLockedException $e) {
			return false;
		}
	}

	/**
	 * Removes a lock from a uri
	 *
	 * @param string $uri
	 * @param LockInfo $lockInfo
	 *
	 * @return bool
	 */
	public function unlock($uri, LockInfo $lockInfo): bool {
		try {
			$file = $this->getFileFromUri($uri);
		} catch (NotFoundException $e) {
			return true;
		}
		try {
			$this->lockService->unlock(new LockContext(
				$file,
				ILock::TYPE_TOKEN,
				$lockInfo->token
			));
		} catch (UnauthorizedUnlockException $e) {
			throw new Forbidden($e->getMessage(), 0, $e);
		}
		return true;
	}

	/**
	 * @throws NotFoundException
	 */
	private function getFileFromUri(string $uri): Node {
		if ($this->absolute) {
			return $this->fileService->getFileFromAbsoluteUri($uri);
		}

		return $this->fileService->getFileFromUri($uri);
	}
}
