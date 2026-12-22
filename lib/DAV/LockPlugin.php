<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\DAV;

use OC\Files\Storage\DAV;
use OCA\DAV\Connector\Sabre\CachingTree;
use OCA\DAV\Connector\Sabre\Directory;
use OCA\DAV\Connector\Sabre\FakeLockerPlugin;
use OCA\DAV\Connector\Sabre\File;
use OCA\DAV\Connector\Sabre\FilesPlugin;
use OCA\DAV\Connector\Sabre\ObjectTree;
use OCA\FilesLock\AppInfo\Application;
use OCA\FilesLock\Exceptions\LockNotFoundException;
use OCA\FilesLock\Exceptions\UnauthorizedUnlockException;
use OCA\FilesLock\Model\FileLock;
use OCA\FilesLock\Service\FileService;
use OCA\FilesLock\Service\LockService;
use OCP\AppFramework\Http;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\LockContext;
use OCP\Files\Lock\OwnerLockedException;
use OCP\Files\Node;
use OCP\IUserSession;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\LockTokenMatchesRequestUri;
use Sabre\DAV\INode;
use Sabre\DAV\Locks\Plugin as SabreLockPlugin;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

class LockPlugin extends SabreLockPlugin {
	public function __construct(
		private readonly LockService $lockService,
		private readonly FileService $fileService,
		private readonly IUserSession $userSession,
	) {
	}

	#[\Override]
	public function initialize(Server $server): void {
		$fakePlugin = $server->getPlugins()[FakeLockerPlugin::class] ?? null;
		if ($fakePlugin) {
			$server->removeListener('method:LOCK', [$fakePlugin, 'fakeLockProvider']);
			$server->removeListener('method:UNLOCK', [$fakePlugin, 'fakeUnlockProvider']);
			$server->removeListener('propFind', [$fakePlugin, 'propFind']);
			$server->removeListener('validateTokens', [$fakePlugin, 'validateTokens']);
		}

		$absolute = false;
		switch ($server->tree::class) {
			case ObjectTree::class:
				$absolute = false;
				break;

			case CachingTree::class:
				$absolute = true;
				break;
		}
		$this->locksBackend = new LockBackend($this->fileService, $this->lockService, $absolute, $this->userSession);
		$server->on('propFind', $this->customProperties(...));
		parent::initialize($server);
	}

	private function cacheDirectory(Directory $directory): void {
		$children = $directory->getChildren();

		$ids = [];
		foreach ($children as $child) {
			if (!($child instanceof File || $child instanceof Directory)) {
				continue;
			}

			$id = $child->getId();
			if ($id === null) {
				continue;
			}

			$ids[] = (string)$id;
		}

		$ids[] = (string)$directory->getId();
		// the lock service will take care of the caching
		$this->lockService->getLockForNodeIds($ids);
	}

	public function customProperties(PropFind $propFind, INode $node): void {
		if (!($node instanceof File) && !($node instanceof Directory)) {
			return;
		}
		if ($node instanceof Directory
			&& $propFind->getDepth() !== 0
			&& !is_null($propFind->getStatus(Application::DAV_PROPERTY_LOCK))
		) {
			$this->cacheDirectory($node);
			return;
		}

		$nodeId = $node->getId();

		$propFind->handle(Application::DAV_PROPERTY_LOCK, function () use ($nodeId, $node): bool {
			$lock = $this->lockService->getLockForNodeId($nodeId, $node->getNode());
			return $lock instanceof FileLock;
		});

		$propFind->handle(Application::DAV_PROPERTY_LOCK_OWNER, function () use ($nodeId, $node): ?string {
			$lock = $this->lockService->getLockForNodeId($nodeId, $node->getNode());

			if ($lock === false) {
				return null;
			}

			if ($lock->getType() === ILock::TYPE_APP) {
				return null;
			}

			return $lock->getOwner();
		});

		$propFind->handle(Application::DAV_PROPERTY_LOCK_TIME, function () use ($nodeId, $node): ?int {
			$lock = $this->lockService->getLockForNodeId($nodeId, $node->getNode());

			if ($lock === false) {
				return null;
			}

			return $lock->getCreatedAt();
		});

		$propFind->handle(Application::DAV_PROPERTY_LOCK_TIMEOUT, function () use ($nodeId, $node): ?int {
			$lock = $this->lockService->getLockForNodeId($nodeId, $node->getNode());

			if ($lock === false) {
				return null;
			}

			return $this->davTimeout($lock);
		});

		$propFind->handle(Application::DAV_PROPERTY_LOCK_OWNER_DISPLAYNAME, function () use ($nodeId, $node): ?string {
			$lock = $this->lockService->getLockForNodeId($nodeId, $node->getNode());

			if ($lock === false) {
				return null;
			}

			$this->lockService->injectMetadata($lock);

			return $lock->getDisplayName();
		});

		$propFind->handle(Application::DAV_PROPERTY_LOCK_OWNER_TYPE, function () use ($nodeId, $node): ?int {
			$lock = $this->lockService->getLockForNodeId($nodeId, $node->getNode());

			if ($lock === false) {
				return null;
			}

			return $lock->getType();
		});

		$propFind->handle(Application::DAV_PROPERTY_LOCK_EDITOR, function () use ($nodeId, $node): ?string {
			$lock = $this->lockService->getLockForNodeId($nodeId, $node->getNode());
			if ($lock === false || $lock->getType() !== ILock::TYPE_APP) {
				return null;
			}

			return $lock->getOwner();
		});

		$propFind->handle(Application::DAV_PROPERTY_LOCK_TOKEN, function () use ($nodeId, $node): ?string {
			$lock = $this->lockService->getLockForNodeId($nodeId, $node->getNode());
			if ($lock === false) {
				return null;
			}

			return $lock->getToken();
		});
	}

	/**
	 * @param mixed $conditions
	 */
	#[\Override]
	public function validateTokens(RequestInterface $request, &$conditions): void {
		if ($this->userSession->getUser() === null) {
			// Locks acknowledged for public link requests are not stored, so their
			// tokens cannot be looked up. Accept them like FakeLockerPlugin does.
			foreach ($conditions as &$condition) {
				foreach ($condition['tokens'] as &$token) {
					if (str_starts_with((string)$token['token'], 'opaquelocktoken:')) {
						$token['validToken'] = true;
					}
				}
			}
			return;
		}

		parent::validateTokens($request, $conditions);
	}

	#[\Override]
	public function httpLock(RequestInterface $request, ResponseInterface $response) {
		if ($request->getHeader('X-User-Lock')) {
			/** @var ILock::TYPE_* $lockType */
			$lockType = (int)($request->getHeader('X-User-Lock-Type') ?? ILock::TYPE_USER);
			$response->setHeader('Content-Type', 'application/xml; charset=utf-8');

			if ($this->userSession->getUser() === null) {
				throw new Forbidden('An authenticated user is required');
			}

			$file = $this->fileService->getFileFromAbsoluteUri($this->server->getRequestUri());

			$user = $this->userSession->getUser();

			try {
				$lockInfo = $this->lockService->lock(new LockContext(
					$file, $lockType, $user->getUID()
				));
				$response->setStatus(200);
				$response->setBody(
					$this->server->xml->write(
						'{DAV:}prop',
						$this->getLockProperties($lockInfo, $file)
					)
				);
			} catch (OwnerLockedException $e) {
				$response->setStatus(423);
				$response->setBody(
					$this->server->xml->write(
						'{DAV:}prop',
						$this->getLockProperties($e->getLock(), $file)
					)
				);
			}

			return false;
		}

		return parent::httpLock($request, $response);
	}

	#[\Override]
	public function httpUnlock(RequestInterface $request, ResponseInterface $response) {
		if ($request->getHeader('X-User-Lock')) {
			/** @var ILock::TYPE_* $lockType */
			$lockType = (int)($request->getHeader('X-User-Lock-Type') ?? ILock::TYPE_USER);
			$response->setHeader('Content-Type', 'application/xml; charset=utf-8');

			if ($this->userSession->getUser() === null) {
				throw new Forbidden('An authenticated user is required');
			}

			$file = $this->fileService->getFileFromAbsoluteUri($this->server->getRequestUri());

			try {
				$this->lockService->enableUserOverride();
				$this->lockService->unlock(new LockContext(
					$file, $lockType, $this->userSession->getUser()->getUID()
				));
				$response->setStatus(200);
				$response->setBody(
					$this->server->xml->write(
						'{DAV:}prop',
						$this->getLockProperties(null, $file)
					)
				);
			} catch (LockNotFoundException) {
				$response->setStatus(Http::STATUS_PRECONDITION_FAILED);
				$response->setBody(
					$this->server->xml->write(
						'{DAV:}prop',
						$this->getLockProperties(null, $file)
					)
				);
			} catch (UnauthorizedUnlockException) {
				$lock = $this->lockService->getLockFromFileId($file->getId());
				$response->setStatus(Http::STATUS_LOCKED);
				$response->setBody(
					$this->server->xml->write(
						'{DAV:}prop',
						$this->getLockProperties($lock, $file)
					)
				);
			}

			return false;
		}

		if ($this->userSession->getUser() === null) {
			// Nothing was stored by the matching LOCK, and locks of other users
			// must not be released by public link requests.
			$response->setStatus(Http::STATUS_NO_CONTENT);
			$response->setHeader('Content-Length', '0');
			return false;
		}

		try {
			return parent::httpUnlock($request, $response);
		} catch (LockTokenMatchesRequestUri) {
			// Skip logging with wrong lock token
			return false;
		}
	}

	private function getLockProperties(?FileLock $lock, Node $file): array {
		// We need to fetch the node again to get the proper new Etag
		$actingUser = $file->getStorage()->instanceOfStorage(DAV::class)
			? $this->userSession->getUser()->getUID()
			: $file->getOwner()?->getUID() ?? $this->userSession->getUser()->getUID();
		$file = $this->fileService->getFileFromId($actingUser, $file->getId());
		return [
			FilesPlugin::GETETAG_PROPERTYNAME => $file->getEtag(),
			Application::DAV_PROPERTY_LOCK => $lock !== null,
			Application::DAV_PROPERTY_LOCK_OWNER_TYPE => $lock ? $lock->getType() : null,
			Application::DAV_PROPERTY_LOCK_OWNER => $lock ? $lock->getOwner() : null,
			Application::DAV_PROPERTY_LOCK_OWNER_DISPLAYNAME => $lock ? $lock->getDisplayName() : null,
			Application::DAV_PROPERTY_LOCK_EDITOR => $lock?->getType() === ILock::TYPE_APP
				? $lock->getOwner()
				: null,
			Application::DAV_PROPERTY_LOCK_TIME => $lock ? $lock->getCreatedAt() : null,
			Application::DAV_PROPERTY_LOCK_TIMEOUT => $lock ? $this->davTimeout($lock) : null,
			Application::DAV_PROPERTY_LOCK_TOKEN => $lock ? $lock->getToken() : null,
		];
	}

	/**
	 * Lifetime as clients read it: 0 means the lock never expires. A lock that
	 * never expires has a negative lifetime internally, and sending that raw put
	 * the expiry date in the past.
	 */
	private function davTimeout(FileLock $lock): int {
		return max(0, $lock->getTimeout());
	}
}
