<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Service;

use Exception;
use OC\Files\Storage\DAV;
use OC\Files\Storage\Wrapper\Wrapper;
use OCA\FilesLock\AppInfo\Application;
use OCA\FilesLock\ConfigLexicon;
use OCA\FilesLock\Db\LocksRequest;
use OCA\FilesLock\Exceptions\LockNotFoundException;
use OCA\FilesLock\Exceptions\UnauthorizedUnlockException;
use OCA\FilesLock\Model\FileLock;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Constants;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Folder;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\LockContext;
use OCP\Files\Lock\OwnerLockedException;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Server;
use Psr\Log\LoggerInterface;

class LockService {
	public const PREFIX = 'files_lock';
	private array $lockCache = [];
	private array $remoteLockCache = [];
	private bool $allowUserOverride = false;

	public function __construct(
		private readonly IL10N $l10n,
		private readonly IUserManager $userManager,
		private readonly LocksRequest $locksRequest,
		private readonly FileService $fileService,
		private readonly IAppConfig $appConfig,
		private readonly IAppManager $appManager,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly IUserSession $userSession,
		private readonly IRequest $request,
		private readonly LoggerInterface $logger,
		private readonly IRootFolder $rootFolder,
	) {
	}

	public function clearCache(): void {
		$this->lockCache = [];
		$this->remoteLockCache = [];
	}

	public function getLockForNodeId(int $nodeId, ?Node $node = null): FileLock|false {
		if (array_key_exists($nodeId, $this->lockCache) && $this->lockCache[$nodeId] !== false) {
			return $this->lockCache[$nodeId];
		}

		if (array_key_exists($nodeId, $this->remoteLockCache)) {
			return $this->remoteLockCache[$nodeId];
		}

		if (!array_key_exists($nodeId, $this->lockCache)) {
			try {
				$this->lockCache[$nodeId] = $this->getLockFromFileId($nodeId);
				return $this->lockCache[$nodeId];
			} catch (LockNotFoundException) {
				$this->lockCache[$nodeId] = false;
			}
		}

		$remoteLock = $this->getRemoteLockFromDav($nodeId, $node);
		$this->remoteLockCache[$nodeId] = $remoteLock ?: false;
		return $this->remoteLockCache[$nodeId];
	}

	/**
	 * @param list<int> $nodeIds
	 *
	 * @return array<int, FileLock|bool>
	 */
	public function getLockForNodeIds(array $nodeIds): array {
		$locks = [];
		$locksToRequest = [];
		foreach ($nodeIds as $nodeId) {
			if (array_key_exists($nodeId, $this->lockCache) && $this->lockCache[$nodeId] instanceof FileLock) {
				$locks[$nodeId] = $this->lockCache[$nodeId];
			} elseif (array_key_exists($nodeId, $this->remoteLockCache)) {
				$locks[$nodeId] = $this->remoteLockCache[$nodeId];
			} else {
				$locksToRequest[] = $nodeId;
			}
		}
		if (count($locksToRequest) === 0) {
			return $locks;
		}

		// pre-fill the cache with negative hits for all requested ids
		// so if no lock is found for the file we store the negative hit
		foreach ($locksToRequest as $fileId) {
			$this->lockCache[$fileId] = false;
		}

		$newLocks = [];
		while ($fileIds = array_splice($locksToRequest, 0, 1000)) {
			$newLocks[] = $this->locksRequest->getFromFileIds($fileIds);
		}
		$newLocks = array_merge(...$newLocks);

		$expiredLocks = [];
		foreach ($newLocks as $lock) {
			if ($lock->getETA() === 0) {
				$expiredLocks[] = $lock;
				$locks[$lock->getFileId()] = false;
				$this->lockCache[$lock->getFileId()] = false;
			} else {
				$locks[$lock->getFileId()] = $lock;
				$this->lockCache[$lock->getFileId()] = $lock;
			}
		}

		$this->removeLocks($expiredLocks);

		return $locks;
	}

	public function lock(LockContext $lockScope): FileLock {
		$this->canLock($lockScope);
		try {
			$known = $this->getLockFromFileId($lockScope->getNode()->getId());

			// Extend lock expiry if matching
			if (
				$known->getType() === $lockScope->getType() && ($known->getOwner() === $lockScope->getOwner() || $known->getToken() === $lockScope->getOwner())
			) {
				$this->logger->notice('extending existing lock', ['fileLock' => $known]);
				$now = Server::get(ITimeFactory::class)->getTime();
				$known->setCreation($now);
				$this->locksRequest->update($known);
				$this->lockCache[$lockScope->getNode()->getId()] = $known;
				$this->injectMetadata($known);
				return $known;
			}

			$this->injectMetadata($known);
			throw new OwnerLockedException($known);
		} catch (LockNotFoundException) {
			$defaultTimeout = $this->appConfig->getAppValueInt(ConfigLexicon::LOCK_TIMEOUT);
			$lock = FileLock::fromLockScope($lockScope, $defaultTimeout);
			$this->generateToken($lock);
			$this->logger->notice('locking file', ['fileLock' => $lock]);
			$this->injectMetadata($lock);
			$this->locksRequest->save($lock);
			$this->propagateEtag($lockScope->getNode());
			return $lock;
		}
	}

	public function update(FileLock $lock): void {
		$this->locksRequest->update($lock);
	}

	public function getAppName(string $appId): ?string {
		$appInfo = $this->appManager->getAppInfo($appId);
		$name = $appInfo['name'] ?? null;
		return is_string($name) ? $name : null;
	}

	/**
	 * @throws InvalidPathException
	 * @throws LockNotFoundException
	 * @throws NotFoundException
	 * @throws UnauthorizedUnlockException
	 */
	public function unlock(LockContext $lock, bool $force = false): FileLock {
		$this->logger->notice('unlocking file', ['fileLock' => $lock]);

		$known = $this->getLockFromFileId($lock->getNode()->getId());
		if (!$force) {
			$this->canUnlock($lock, $known);
		}

		$this->locksRequest->delete($known);
		$this->lockCache[$lock->getNode()->getId()] = false;
		if ($force || ($lock->getOwner() !== $known->getOwner() && $lock->getOwner() !== $known->getToken())) {
			$this->auditRemoval($known, $lock->getNode()->getPath());
		}
		$this->propagateEtag($lock->getNode());
		$this->injectMetadata($known);
		return $known;
	}

	/**
	 * Remove a lock whose file is gone or no longer mounted anywhere
	 *
	 * @throws LockNotFoundException
	 */
	public function removeOrphanedLock(int $fileId): void {
		$lock = $this->getLockFromFileId($fileId);
		$this->removeLocks([$lock]);
		$this->auditRemoval($lock, '');
	}

	private function auditRemoval(FileLock $lock, string $path): void {
		$this->eventDispatcher->dispatchTyped(new CriticalActionPerformedEvent(
			'Lock on "%s" (file id %s) held by %s (%s lock) was removed by someone other than its owner',
			[
				'path' => $path,
				'fileId' => $lock->getFileId(),
				'lockOwner' => $lock->getOwner(),
				'lockType' => match ($lock->getType()) {
					ILock::TYPE_APP => 'app',
					ILock::TYPE_TOKEN => 'token',
					default => 'user',
				},
			],
			false,
			'files_lock.lock.force_removed',
		));
	}

	public function enableUserOverride(): void {
		$this->allowUserOverride = true;
	}

	public function canLock(LockContext $request, ?FileLock $current = null): void {
		if (($request->getNode()->getPermissions() & Constants::PERMISSION_UPDATE) === 0) {
			throw new UnauthorizedUnlockException(
				$this->l10n->t('File can only be locked with update permissions.')
			);
		}
	}

	public function canUnlock(LockContext $request, FileLock $current): void {
		$isSameUser = $current->getOwner() === $this->userSession->getUser()?->getUID();
		$isSameToken = $request->getOwner() === $current->getToken();
		$isSameOwner = $request->getOwner() === $current->getOwner();
		$isSameType = $request->getType() === $current->getType();

		// we need to ignore some filesystem that return current user as file owner
		$ignoreFileOwnership = [
			'OCA\GroupFolders\Mount\MountProvider',
			'OCA\Files_External\Config\ConfigAdapter'
		];

		$isFileOwner = $this->userSession->getUser() !== null
			&& $request->getNode()->getOwner()?->getUID() === $this->userSession->getUser()->getUID()
			&& !in_array($request->getNode()->getMountPoint()->getMountProvider(), $ignoreFileOwnership);

		// Check the token for token based locks
		if ($current->getType() === ILock::TYPE_TOKEN) {
			// token holder can unlock
			if ($isSameToken && ($isSameUser || ($request->getNode()->getPermissions() & Constants::PERMISSION_UPDATE) !== 0)) {
				return;
			}
			// file owner or lock owner can unlock
			if ($this->allowUserOverride && ($isSameUser || $isFileOwner)) {
				return;
			}
			throw new UnauthorizedUnlockException(
				$this->l10n->t('File can only be unlocked by providing a valid owner lock token')
			);
		}

		// Clients may release a user lock with the token type if their local lock state is outdated
		$isUserLockReleasedAsToken = $current->getType() === ILock::TYPE_USER && $request->getType() === ILock::TYPE_TOKEN;

		// Otherwise, we check if the owner (user id OR app id) for a match
		if ($isSameOwner && ($isSameType || $isUserLockReleasedAsToken)) {
			return;
		}

		if ($request->getType() === ILock::TYPE_USER && $isFileOwner) {
			return;
		}

		throw new UnauthorizedUnlockException(
			$this->l10n->t('File can only be unlocked by the owner of the lock')
		);
	}

	/**
	 * @throws InvalidPathException
	 * @throws LockNotFoundException
	 * @throws NotFoundException
	 * @throws UnauthorizedUnlockException
	 */
	public function unlockFile(int $fileId, ?string $userId, bool $force = false, int $lockType = ILock::TYPE_USER): FileLock {
		$lock = $this->getLockForNodeId($fileId);
		if (!$lock) {
			throw new LockNotFoundException();
		}

		if ($force) {
			$userId = $lock->getOwner();
			$lockType = $lock->getType();
			$node = $this->rootFolder->getFirstNodeById($fileId) ?? throw new NotFoundException();
		} else {
			$node = $this->fileService->getFileFromId($userId, $fileId);
		}

		$lock = new LockContext(
			$node,
			$lockType,
			$userId,
		);
		return $this->unlock($lock, $force);
	}

	/**
	 * @param int $limit how many locks to retrieve (0 for all, default)
	 *
	 * @return FileLock[]
	 */
	public function getDeprecatedLocks(int $limit = 0): array {
		try {
			$locks = $this->locksRequest->getExpiredLocks($limit);
		} catch (Exception $e) {
			$this->logger->warning('Failed to get locks older then timeout', ['exception' => $e]);
			return [];
		}

		return $locks;
	}

	/**
	 * @throws LockNotFoundException
	 */
	public function getLockFromFileId(int $fileId): FileLock {
		$lock = $this->locksRequest->getFromFileId($fileId);
		if ($lock->getETA() === 0) {
			$this->removeLocks([$lock]);
			throw new LockNotFoundException('lock is ignored and deleted as being too old.');
		}

		return $lock;
	}

	public function injectMetadata(FileLock $lock): FileLock {
		$displayName = null;
		if ($lock->getType() === ILock::TYPE_USER) {
			$displayName = $this->userManager->getDisplayName($lock->getOwner());
		}
		if ($lock->getType() === ILock::TYPE_APP) {
			$displayName = $this->getAppName($lock->getOwner()) ?? null;
		}
		if ($lock->getType() === ILock::TYPE_TOKEN) {
			$clientHint = $this->getClientHint();
			$displayName = $lock->getDisplayName() ?: (
				$this->userManager->getDisplayName($lock->getOwner()) . ' '
				. ($clientHint ? ('(' . $clientHint . ')') : '')
			);
		}

		if ($displayName) {
			$lock->setDisplayName($displayName);
		}
		return $lock;
	}

	private function getClientHint(): ?string {
		if ($this->request->isUserAgent([IRequest::USER_AGENT_CLIENT_DESKTOP])) {
			return $this->l10n->t('Desktop client');
		}

		if ($this->request->isUserAgent([IRequest::USER_AGENT_CLIENT_IOS])) {
			return $this->l10n->t('iOS client');
		}

		if ($this->request->isUserAgent([IRequest::USER_AGENT_CLIENT_ANDROID])) {
			return $this->l10n->t('Android client');
		}

		return null;
	}

	public function generateToken(FileLock $lock): void {
		if ($lock->getToken() !== '') {
			return;
		}

		$lock->setToken(self::PREFIX . '/' . uuid_create(UUID_TYPE_RANDOM));
	}

	public function removeLocksOfUser(string $userId): void {
		$userLocks = $this->locksRequest->getFromOwner($userId);
		$this->removeLocks($userLocks);
	}

	public function removeInaccessibleLocksOfUser(string $userId, Node $node): void {
		$userLocks = $this->locksRequest->getFromOwner($userId);
		if ($userLocks === [] || !$this->userManager->userExists($userId)) {
			return;
		}

		$userFolder = $this->rootFolder->getUserFolder($userId);
		$inaccessibleLocks = [];
		foreach ($userLocks as $lock) {
			$fileId = $lock->getFileId();
			$isInNode = $node->getId() === $fileId
				|| ($node instanceof Folder && $node->getFirstNodeById($fileId) !== null);
			if ($isInNode && $userFolder->getFirstNodeById($fileId) === null) {
				$inaccessibleLocks[] = $lock;
			}
		}

		$this->removeLocks($inaccessibleLocks);
	}

	/**
	 * @param FileLock[] $locks
	 */
	public function removeLocks(array $locks): void {
		if (empty($locks)) {
			return;
		}

		$ids = array_map(
			fn (FileLock $lock): int => $lock->getId(), $locks
		);

		$this->logger->notice('removing locks', ['ids' => $ids]);

		$this->locksRequest->removeIds($ids);
		foreach ($locks as $lock) {
			$this->lockCache[$lock->getFileId()] = false;
			$this->propagateEtagForLock($lock);
		}
	}

	public function getRemoteLockFromDav(int $nodeId, ?Node $node = null): ?FileLock {
		try {
			$user = $this->userSession->getUser();
			if (!$user) {
				return null;
			}

			if (!$node) {
				$userFolder = $this->rootFolder->getUserFolder($user->getUID());
				$node = $userFolder->getFirstNodeById($nodeId);
			}
			if (empty($node)) {
				return null;
			}

			$storage = $node->getStorage();

			while ($storage->instanceOfStorage(Wrapper::class)) {
				$storage = $storage->getWrapperStorage();
			}

			if (!$storage->instanceOfStorage(DAV::class)) {
				return null;
			}

			$path = $node->getInternalPath();
			$storage->getMetaData($path);

			if (!method_exists($storage, 'getPropfindPropertyValue')) {
				return null;
			}

			$isLocked = $storage->getPropfindPropertyValue($path, Application::DAV_PROPERTY_LOCK);
			if (!$isLocked) {
				return null;
			}

			$defaultTimeout = $this->appConfig->getAppValueInt(ConfigLexicon::LOCK_TIMEOUT);
			$fileLock = new FileLock($defaultTimeout);
			$fileLock->import([
				'fileId' => $nodeId,
				'displayName' => (string)($storage->getPropfindPropertyValue($path, Application::DAV_PROPERTY_LOCK_OWNER_DISPLAYNAME) ?? ''),
				'type' => (int)($storage->getPropfindPropertyValue($path, Application::DAV_PROPERTY_LOCK_OWNER_TYPE) ?? 0),
				'creation' => (int)($storage->getPropfindPropertyValue($path, Application::DAV_PROPERTY_LOCK_TIME) ?? 0),
				'ttl' => (int)($storage->getPropfindPropertyValue($path, Application::DAV_PROPERTY_LOCK_TIMEOUT) ?? 0),
				'token' => (string)($storage->getPropfindPropertyValue($path, Application::DAV_PROPERTY_LOCK_TOKEN) ?? ''),
			]);

			if (method_exists($storage, 'getRemote')) {
				$remoteHost = parse_url($storage->getRemote(), PHP_URL_HOST);
				$fileLock->setDisplayName($fileLock->getDisplayName() . '@' . $remoteHost);
			}

			return $fileLock;
		} catch (\Exception $e) {
			$this->logger->error('Failed to get remote lock from DAV: ' . $e->getMessage(), ['exception' => $e]);
			return null;
		}
	}

	/**
	 * A lock that goes away on its own has to move the etag the way an explicit
	 * unlock does, because sync clients only re-read the lock properties of a
	 * file whose etag changed.
	 *
	 * Runs without a session, for the cleanup job: the owner's folder gives a
	 * scoped lookup for a user lock, and the root falls back on the mount cache
	 * for an app owned lock, whose owner is an app id rather than an account.
	 */
	private function propagateEtagForLock(FileLock $lock): void {
		try {
			$node = null;
			if ($this->userManager->userExists($lock->getOwner())) {
				$node = $this->rootFolder->getUserFolder($lock->getOwner())->getFirstNodeById($lock->getFileId());
			}
			$node ??= $this->rootFolder->getFirstNodeById($lock->getFileId());
			if ($node !== null) {
				$this->propagateEtag($node);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to propagate the etag of an expired lock', ['exception' => $e]);
		}
	}

	private function propagateEtag(Node $node): void {
		if ($node->getStorage()->instanceOfStorage(DAV::class)) {
			$node->getStorage()->getUpdater()->propagate($node->getInternalPath(), $node->getMTime());
			return;
		}
		$node->getStorage()->getCache()->update($node->getId(), [
			'etag' => uniqid(),
		]);
		$node->getStorage()->getUpdater()->propagate($node->getInternalPath(), $node->getMTime());
	}
}
