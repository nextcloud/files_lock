<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Tests\Unit\Service;

use OC\Files\Storage\DAV;
use OCA\FilesLock\Db\LocksRequest;
use OCA\FilesLock\Exceptions\LockNotFoundException;
use OCA\FilesLock\Exceptions\UnauthorizedUnlockException;
use OCA\FilesLock\Model\FileLock;
use OCA\FilesLock\Service\FileService;
use OCA\FilesLock\Service\LockService;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Constants;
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

		$current = new FileLock(-1);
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
	 * @dataProvider lockEtagProvider
	 */
	public function testLockEtagPropagation(bool $isDavStorage, int $expectedEtagUpdates): void {
		$locksRequest = $this->createMock(LocksRequest::class);
		$locksRequest->method('getFromFileId')->willThrowException(new LockNotFoundException());

		$cache = $this->createMock(ICache::class);
		$cache->expects($this->exactly($expectedEtagUpdates))->method('update');
		$updater = $this->createMock(IUpdater::class);
		$updater->expects($this->once())->method('propagate');

		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(fn (string $class): bool => $isDavStorage && $class === DAV::class);
		$storage->method('getCache')->willReturn($cache);
		$storage->method('getUpdater')->willReturn($updater);

		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(42);
		$node->method('getPermissions')->willReturn(Constants::PERMISSION_UPDATE);
		$node->method('getStorage')->willReturn($storage);
		$node->method('getInternalPath')->willReturn('files/Document.docx');

		$service = $this->createLockService(locksRequest: $locksRequest);
		$service->lock(new LockContext($node, ILock::TYPE_USER, 'bob'));
	}

	public static function lockEtagProvider(): array {
		return [
			'local storage gets a new etag' => [false, 1],
			'dav storage keeps the remote etag' => [true, 0],
		];
	}

	/**
	 * @dataProvider sessionUserProvider
	 */
	public function testUnlockWithoutFileOwner(?string $sessionUser): void {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($sessionUser === null ? null : $this->createConfiguredMock(IUser::class, ['getUID' => $sessionUser]));

		$service = $this->createLockService(userSession: $userSession);

		$node = $this->createMock(File::class);
		$node->method('getOwner')->willReturn(null);
		$node->method('getMountPoint')->willReturn($this->createMock(IMountPoint::class));

		$current = new FileLock(-1);
		$current->import(['type' => ILock::TYPE_USER, 'userId' => 'alice']);

		$this->expectException(UnauthorizedUnlockException::class);
		$service->canUnlock(new LockContext($node, ILock::TYPE_USER, 'bob'), $current);
	}

	public static function sessionUserProvider(): array {
		return [
			'logged in' => ['bob'],
			'no session' => [null],
		];
	}

	private function createLockService(?IAppManager $appManager = null, ?IUserSession $userSession = null, ?LocksRequest $locksRequest = null): LockService {
		return new LockService(
			$this->createMock(IL10N::class),
			$this->createMock(IUserManager::class),
			$locksRequest ?? $this->createMock(LocksRequest::class),
			$this->createMock(FileService::class),
			$this->createMock(IAppConfig::class),
			$appManager ?? $this->createMock(IAppManager::class),
			$this->createMock(IEventDispatcher::class),
			$userSession ?? $this->createMock(IUserSession::class),
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IRootFolder::class),
		);
	}
}
