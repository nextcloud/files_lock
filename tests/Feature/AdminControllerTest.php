<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Tests\Feature;

use OC\AppFramework\DependencyInjection\DIContainer;
use OC\AppFramework\Http\Request;
use OC\AppFramework\Middleware\MiddlewareDispatcher;
use OC\AppFramework\Middleware\Security\Exceptions\NotAdminException;
use OC\AppFramework\Utility\ControllerMethodReflector;
use OC\Settings\AuthorizedGroup;
use OC\Settings\AuthorizedGroupMapper;
use OCA\FilesLock\Controller\AdminController;
use OCA\FilesLock\Db\LocksRequest;
use OCA\FilesLock\Model\FileLock;
use OCA\FilesLock\Settings\Admin;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\LockContext;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IRequestId;
use OCP\IUserManager;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

#[Group(name: 'DB')]
class AdminControllerTest extends LockTestCase {
	private const GROUP = 'lock-managers';

	protected function tearDown(): void {
		$groupManager = Server::get(IGroupManager::class);
		$groupManager->get('admin')?->removeUser(Server::get(IUserManager::class)->get(self::USER3));
		$groupManager->get(self::GROUP)?->delete();
		$mapper = Server::get(AuthorizedGroupMapper::class);
		foreach ($mapper->findExistingGroupsForClass(Admin::class) as $authorizedGroup) {
			$mapper->delete($authorizedGroup);
		}
		parent::tearDown();
	}

	private function controller(): AdminController {
		return Server::get(AdminController::class);
	}

	private function storeLock(int $fileId, string $owner = self::USER1, ?int $creation = null): void {
		$lock = new FileLock(-1);
		$lock->import([
			'fileId' => $fileId,
			'userId' => $owner,
			'token' => 'files_lock/test-' . $fileId,
			'creation' => $creation ?? time(),
			'type' => ILock::TYPE_USER,
		]);
		Server::get(LocksRequest::class)->save($lock);
	}

	public function testListsLocksOfAllUsersWithoutToken(): void {
		$file = $this->loginAndGetUserFolder(self::USER1)->newFile('locked.txt', 'AAA');
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::USER1));
		$other = $this->loginAndGetUserFolder(self::USER2)->newFile('other.txt', 'AAA');
		$this->lockManager->lock(new LockContext($other, ILock::TYPE_USER, self::USER2));

		$data = $this->controller()->index()->getData();

		self::assertNull($data['next']);
		self::assertCount(2, $data['locks']);
		[$second, $first] = $data['locks'];
		self::assertSame($file->getId(), $first['fileId']);
		self::assertSame('/' . self::USER1 . '/files/locked.txt', $first['path']);
		self::assertSame(self::USER1, $first['userId']);
		self::assertSame(ILock::TYPE_USER, $first['type']);
		self::assertArrayNotHasKey('token', $first);
		self::assertSame(self::USER2, $second['userId']);
	}

	public function testExpiryFollowsTheTimeoutSetting(): void {
		$file = $this->loginAndGetUserFolder(self::USER1)->newFile('locked.txt', 'AAA');
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::USER1));

		[$lock] = $this->controller()->index()->getData()['locks'];
		self::assertNull($lock['expiresAt']);

		$this->setLockTimeoutMinutes(30);
		[$lock] = $this->controller()->index()->getData()['locks'];
		self::assertSame($lock['creation'] + 30 * 60, $lock['expiresAt']);

		$stored = $this->storedLock($file->getId());
		$stored->setTTL(600);
		Server::get(LocksRequest::class)->update($stored);
		[$lock] = $this->controller()->index()->getData()['locks'];
		self::assertSame($lock['creation'] + 600, $lock['expiresAt'], 'the ttl of the lock wins');
	}

	public function testPathIsTheOneTheLockOwnerSees(): void {
		$shared = $this->sharedFile('notes.md');
		$folder = $this->loginAndGetUserFolder(self::USER1)->newFolder('folder');
		$nested = $folder->newFile('nested.md', 'AAA');
		$this->shareWith($folder, self::USER1, self::USER2);
		$this->loginAndGetUserFolder(self::USER2)->get('notes.md')->move('/' . self::USER2 . '/files/renamed.md');
		$own = $this->loginAndGetUserFolder(self::USER2)->newFile('notes.md', 'AAA');
		foreach ([$shared, $nested, $own] as $file) {
			$this->storeLock($file->getId(), self::USER2);
		}

		$locks = $this->controller()->index()->getData()['locks'];

		self::assertSame([
			$own->getId() => '/' . self::USER2 . '/files/notes.md',
			$nested->getId() => '/' . self::USER2 . '/files/folder/nested.md',
			$shared->getId() => '/' . self::USER2 . '/files/renamed.md',
		], array_column($locks, 'path', 'fileId'));
	}

	public function testPathFallsBackToTheStoragePath(): void {
		$file = $this->loginAndGetUserFolder(self::USER1)->newFile('app.md', 'AAA');
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_APP, 'text'));
		$private = $this->loginAndGetUserFolder(self::USER1)->newFile('private.md', 'AAA');
		$this->storeLock($private->getId(), self::USER2);

		$locks = $this->controller()->index()->getData()['locks'];

		self::assertSame(['files/private.md', 'files/app.md'], array_column($locks, 'path'));
	}

	public function testPathIsNullForTheRootOfAStorage(): void {
		$root = $this->loginAndGetUserFolder(self::USER1)->getStorage()->getCache()->getId('');
		$this->storeLock($root, 'nobody');

		self::assertSame([null], array_column($this->controller()->index()->getData()['locks'], 'path'));
	}

	public function testPagesFollowTheCursor(): void {
		foreach ([900001, 900002, 900003] as $fileId) {
			$this->storeLock($fileId);
		}

		$page = $this->controller()->index(limit: 2)->getData();
		self::assertSame([900003, 900002], array_column($page['locks'], 'fileId'), 'newest first');
		self::assertNull($page['locks'][0]['path']);
		self::assertSame($page['locks'][1]['id'], $page['next']);

		$page = $this->controller()->index(before: $page['next'], limit: 2)->getData();
		self::assertSame([900001], array_column($page['locks'], 'fileId'));
		self::assertNull($page['next']);
	}

	/**
	 * Locks of two owners, one, three and ten days old, stored oldest first.
	 */
	private function storeAgedLocks(): void {
		$day = 24 * 60 * 60;
		$this->storeLock(920010, self::USER1, time() - 10 * $day);
		$this->storeLock(920020, self::USER2, time() - 10 * $day);
		$this->storeLock(920030, self::USER1, time() - 3 * $day);
		$this->storeLock(920040, self::USER2, time() - 3 * $day);
		$this->storeLock(920050, self::USER1, time() - $day + 60);
		$this->storeLock(920060, self::USER2, time() - $day + 60);
	}

	public static function filters(): array {
		$day = 24 * 60 * 60;
		return [
			'owner' => [self::USER1, 0, [920050, 920030, 920010]],
			'age' => ['', 2 * $day, [920040, 920030, 920020, 920010]],
			'owner and age' => [self::USER2, 2 * $day, [920040, 920020]],
			'unknown owner' => ['nobody', 0, []],
		];
	}

	#[DataProvider('filters')]
	public function testFilters(string $user, int $olderThan, array $expected): void {
		$this->storeAgedLocks();

		$page = $this->controller()->index(user: $user, olderThan: $olderThan)->getData();

		self::assertSame($expected, array_column($page['locks'], 'fileId'));
		self::assertNull($page['next']);
	}

	public function testCursorKeepsTheFilters(): void {
		$this->storeAgedLocks();

		$fileIds = [];
		$before = 0;
		for ($pages = 0; $pages < 3; $pages++) {
			$page = $this->controller()->index(before: $before, limit: 1, user: self::USER1, olderThan: 2 * 24 * 60 * 60)->getData();
			$fileIds = array_merge($fileIds, array_column($page['locks'], 'fileId'));
			if ($page['next'] === null) {
				break;
			}
			self::assertTrue($before === 0 || $page['next'] < $before, 'the cursor moves to older locks');
			$before = $page['next'];
		}

		self::assertSame([920030, 920010], $fileIds);
	}

	public static function pageSizes(): array {
		return [
			'above maximum' => [100000, AdminController::MAX_PAGE_SIZE],
			'zero' => [0, 1],
			'negative' => [-5, 1],
		];
	}

	#[DataProvider('pageSizes')]
	public function testPageSizeIsCapped(int $requested, int $expected): void {
		for ($i = 0; $i <= AdminController::MAX_PAGE_SIZE; $i++) {
			$this->storeLock(910000 + $i);
		}

		$page = $this->controller()->index(limit: $requested)->getData();

		self::assertCount($expected, $page['locks']);
		self::assertNotNull($page['next']);
	}

	public function testUnlockRemovesTheLockOfAnotherUser(): void {
		$file = $this->loginAndGetUserFolder(self::USER1)->newFile('private.txt', 'AAA');
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_TOKEN, self::USER1));
		$this->loginAsUser(self::USER3);

		self::assertSame(Http::STATUS_OK, $this->controller()->unlock($file->getId())->getStatus());
		self::assertSame(0, $this->lockRowCount($file->getId()));

		self::assertSame(Http::STATUS_NOT_FOUND, $this->controller()->unlock($file->getId())->getStatus());
	}

	public function testUnlockOfAnExpiredLockIsNotFound(): void {
		$this->setLockTimeoutMinutes(1);
		$file = $this->loginAndGetUserFolder(self::USER1)->newFile('expired.txt', 'AAA');
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::USER1));
		$this->toTheFuture(120);

		self::assertSame([$file->getId()], array_column($this->controller()->index()->getData()['locks'], 'fileId'));
		self::assertSame(Http::STATUS_NOT_FOUND, $this->controller()->unlock($file->getId())->getStatus());
		self::assertSame(0, $this->lockRowCount($file->getId()));
	}

	public function testUnlockRemovesTheLockOfAMissingFile(): void {
		$this->storeLock(990001);
		$events = [];
		$listener = function (CriticalActionPerformedEvent $event) use (&$events): void {
			$events[] = $event->getParameters();
		};
		$dispatcher = Server::get(IEventDispatcher::class);
		$dispatcher->addListener(CriticalActionPerformedEvent::class, $listener);

		self::assertSame(Http::STATUS_OK, $this->controller()->unlock(990001)->getStatus());
		$dispatcher->removeListener(CriticalActionPerformedEvent::class, $listener);
		self::assertSame(0, $this->lockRowCount(990001));
		self::assertSame([['path' => '', 'fileId' => 990001, 'lockOwner' => self::USER1, 'lockType' => 'user']], $events);
	}

	/**
	 * Runs the app's security middleware, as a request to the route would.
	 */
	private function assertAccess(bool $allowed, string $method): void {
		$container = new DIContainer('files_lock');
		$container->registerService(IRequest::class, fn (): IRequest => new Request(
			['server' => ['HTTP_OCS_APIREQUEST' => 'true']],
			Server::get(IRequestId::class),
			Server::get(IConfig::class),
		));
		$controller = $container->get(AdminController::class);
		$container->get(ControllerMethodReflector::class)->reflect($controller, $method);

		try {
			$container->get(MiddlewareDispatcher::class)->beforeController($controller, $method);
			self::assertTrue($allowed, 'request was allowed');
		} catch (NotAdminException) {
			self::assertFalse($allowed, 'request was rejected');
		}
	}

	/**
	 * The security middleware leaves session and container state behind that
	 * later tests depend on, so this runs in its own process.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testOnlyAdminsAndDelegatedGroupsHaveAccess(): void {
		$this->loginAsUser(self::USER2);
		$this->assertAccess(false, 'index');
		$this->assertAccess(false, 'unlock');

		$groupManager = Server::get(IGroupManager::class);
		$groupManager->get('admin')->addUser(Server::get(IUserManager::class)->get(self::USER3));
		$this->loginAsUser(self::USER3);
		$this->assertAccess(true, 'index');
		$this->assertAccess(true, 'unlock');

		$groupManager->createGroup(self::GROUP)->addUser(Server::get(IUserManager::class)->get(self::USER2));
		$authorizedGroup = new AuthorizedGroup();
		$authorizedGroup->setGroupId(self::GROUP);
		$authorizedGroup->setClass(Admin::class);
		Server::get(AuthorizedGroupMapper::class)->insert($authorizedGroup);
		$this->loginAsUser(self::USER2);
		$this->assertAccess(true, 'index');
		$this->assertAccess(true, 'unlock');
	}
}
