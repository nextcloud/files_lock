<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Tests\Unit\Service;

use OCA\FilesLock\Db\LocksRequest;
use OCA\FilesLock\Exceptions\UnauthorizedUnlockException;
use OCA\FilesLock\Model\FileLock;
use OCA\FilesLock\Service\ConfigService;
use OCA\FilesLock\Service\FileService;
use OCA\FilesLock\Service\LockService;
use OCP\App\IAppManager;
use OCP\Constants;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\LockContext;
use OCP\Files\Mount\IMountPoint;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class LockServiceTest extends TestCase {

	/**
	 * @dataProvider tokenUnlockPermissionProvider
	 */
	public function testTokenUnlockPermissions(int $permissions, string $sessionUser, bool $allowed): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($sessionUser);
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$service = new LockService(
			$this->createMock(IL10N::class),
			$this->createMock(IUserManager::class),
			$this->createMock(LocksRequest::class),
			$this->createMock(FileService::class),
			$this->createMock(ConfigService::class),
			$this->createMock(IAppManager::class),
			$this->createMock(IEventDispatcher::class),
			$userSession,
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
		);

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
}
