<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Tests\Unit\Service;

use OCA\FilesLock\AuditLog\Operation;
use OCA\FilesLock\Db\LocksRequest;
use OCA\FilesLock\Exceptions\UnauthorizedUnlockException;
use OCA\FilesLock\Model\FileLock;
use OCA\FilesLock\Service\FileService;
use OCA\FilesLock\Service\LockService;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Constants;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\IUpdater;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\LockContext;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\IStorage;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class LockServiceTest extends TestCase {

	/**
	 * @dataProvider appInfoProvider
	 */
	public function testGetAppName(?array $appInfo, ?string $expected): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppInfo')->with('richdocuments')->willReturn($appInfo);

		$service = $this->createLockService(appManager: $appManager);

		$this->assertSame($expected, $service->getAppName('richdocuments'));
	}

	public static function appInfoProvider(): array {
		return [
			'name' => [['name' => 'Nextcloud Office'], 'Nextcloud Office'],
			'missing app' => [null, null],
			'no name' => [[], null],
			'untranslated name' => [['name' => [['@value' => 'Nextcloud Office']]], null],
		];
	}

	/**
	 * @dataProvider tokenUnlockPermissionProvider
	 */
	public function testTokenUnlockPermissions(int $permissions, string $sessionUser, bool $allowed): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($sessionUser);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$service = $this->createLockService(userSession: $userSession);

		$node = $this->createMock(File::class);
		$node->method('getPermissions')->willReturn($permissions);
		$node->method('getOwner')->willReturn($this->createMock(IUser::class));
		$node->method('getMountPoint')->willReturn($this->createMock(IMountPoint::class));

		$current = new FileLock();
		$current->import(['type' => ILock::TYPE_TOKEN, 'token' => 'lock-token', 'userId' => 'locker']);

		if (!$allowed) {
			$this->expectException(UnauthorizedUnlockException::class);
		}

		$service->canUnlock(new LockContext($node, ILock::TYPE_TOKEN, 'lock-token'), $current);
		$this->addToAssertionCount(1);
	}

	public static function tokenUnlockPermissionProvider(): array {
		return [
			'read only' => [Constants::PERMISSION_READ, 'reader', false],
			'update' => [Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE, 'editor', true],
			'read only lock owner' => [Constants::PERMISSION_READ, 'locker', true],
		];
	}

	/**
	 * @dataProvider unlockAuditProvider
	 */
	public function testUnlockAuditLogsOnlyOverrides(string $sessionUser, string $requestOwner, bool $force, bool $logged): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($sessionUser);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$current = new FileLock();
		$current->import(['type' => ILock::TYPE_USER, 'userId' => 'bob', 'fileId' => 42]);
		$locksRequest = $this->createMock(LocksRequest::class);
		$locksRequest->method('getFromFileId')->with(42)->willReturn($current);
		$locksRequest->expects($this->once())->method('delete')->with($current);

		$events = [];
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->method('dispatchTyped')->willReturnCallback(static function (Event $event) use (&$events): void {
			$events[] = $event;
		});

		$fileOwner = $this->createMock(IUser::class);
		$fileOwner->method('getUID')->willReturn('alice');
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getOwner')->willReturn($fileOwner);
		$node->method('getMountPoint')->willReturn($this->createMock(IMountPoint::class));
		$storage = $this->createMock(IStorage::class);
		$storage->method('getCache')->willReturn($this->createMock(ICache::class));
		$storage->method('getUpdater')->willReturn($this->createMock(IUpdater::class));
		$node->method('getStorage')->willReturn($storage);
		$node->method('getInternalPath')->willReturn('files/doc.md');
		$node->method('getMTime')->willReturn(0);

		$service = $this->createLockService(userSession: $userSession, locksRequest: $locksRequest, eventDispatcher: $eventDispatcher);
		$service->unlock(new LockContext($node, ILock::TYPE_USER, $requestOwner), $force);

		if (!$logged) {
			$this->assertSame([], $events);
			return;
		}
		$this->assertCount(1, $events);
		$this->assertInstanceOf(CriticalActionPerformedEvent::class, $events[0]);
		$this->assertSame('Lock on file %s held by %s (type %s) was removed by someone other than its owner', $events[0]->getLogMessage());
		$this->assertSame(['fileId' => 42, 'lockOwner' => 'bob', 'lockType' => ILock::TYPE_USER], $events[0]->getParameters());
		$this->assertSame(Operation::LockForceRemoved->value, $events[0]->getOperation());
	}

	public static function unlockAuditProvider(): array {
		return [
			'lock owner' => ['bob', 'bob', false, false],
			'file owner overrides' => ['alice', 'alice', false, true],
			'forced' => ['admin', 'bob', true, true],
		];
	}

	private function createLockService(
		?IAppManager $appManager = null,
		?IUserSession $userSession = null,
		?LocksRequest $locksRequest = null,
		?IEventDispatcher $eventDispatcher = null,
	): LockService {
		return new LockService(
			$this->createMock(IL10N::class),
			$this->createMock(IUserManager::class),
			$locksRequest ?? $this->createMock(LocksRequest::class),
			$this->createMock(FileService::class),
			$this->createMock(IAppConfig::class),
			$appManager ?? $this->createMock(IAppManager::class),
			$eventDispatcher ?? $this->createMock(IEventDispatcher::class),
			$userSession ?? $this->createMock(IUserSession::class),
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IRootFolder::class),
		);
	}
}
