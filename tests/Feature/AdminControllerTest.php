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
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\LockContext;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IRequestId;
use OCP\IUserManager;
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

	private function storeLock(int $fileId, string $owner = self::USER1): void {
		$lock = new FileLock();
		$lock->import([
			'fileId' => $fileId,
			'userId' => $owner,
			'token' => 'files_lock/test-' . $fileId,
			'creation' => time(),
			'type' => ILock::TYPE_USER,
		]);
		Server::get(LocksRequest::class)->save($lock);
	}

	public function testListsLocksOfAllUsersWithoutToken(): void {
		$file = $this->loginAndGetUserFolder(self::USER1)->newFile('locked.txt', 'AAA');
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::USER1));
		$this->setLockTimeoutMinutes(30);
		$expiring = $this->loginAndGetUserFolder(self::USER2)->newFile('expiring.txt', 'AAA');
		$this->lockManager->lock(new LockContext($expiring, ILock::TYPE_USER, self::USER2));

		$data = $this->controller()->index()->getData();

		self::assertNull($data['next']);
		self::assertCount(2, $data['locks']);
		[$first, $second] = $data['locks'];
		self::assertSame($file->getId(), $first['fileId']);
		self::assertSame('files/locked.txt', $first['path']);
		self::assertSame(self::USER1, $first['userId']);
		self::assertSame(ILock::TYPE_USER, $first['type']);
		self::assertNull($first['expiresAt']);
		self::assertArrayNotHasKey('token', $first);
		self::assertSame(self::USER2, $second['userId']);
		self::assertSame($second['creation'] + 30 * 60, $second['expiresAt']);
	}

	public function testPagesFollowTheCursor(): void {
		foreach ([900001, 900002, 900003] as $fileId) {
			$this->storeLock($fileId);
		}

		$page = $this->controller()->index(0, 2)->getData();
		self::assertSame([900001, 900002], array_column($page['locks'], 'fileId'));
		self::assertNull($page['locks'][0]['path']);
		self::assertSame($page['locks'][1]['id'], $page['next']);

		$page = $this->controller()->index($page['next'], 2)->getData();
		self::assertSame([900003], array_column($page['locks'], 'fileId'));
		self::assertNull($page['next']);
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

		$page = $this->controller()->index(0, $requested)->getData();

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

		self::assertSame(Http::STATUS_OK, $this->controller()->unlock(990001)->getStatus());
		self::assertSame(0, $this->lockRowCount(990001));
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
