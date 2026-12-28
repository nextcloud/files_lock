<?php

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use OC\Files\Lock\LockManager;
use OC\Files\View;
use OCA\DAV\Connector\Sabre\File as DavFile;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCA\FilesLock\AppInfo\Application;
use OCA\FilesLock\ConfigLexicon;
use OCA\FilesLock\DAV\LockBackend;
use OCA\FilesLock\DAV\LockPlugin;
use OCA\FilesLock\Exceptions\LockNotFoundException;
use OCA\FilesLock\Model\FileLock;
use OCA\FilesLock\Service\FileService;
use OCA\FilesLock\Service\LockService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ManuallyLockedException;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\DAV\Locks\LockInfo;
use Sabre\DAV\PropFind;
use Test\TestCase;
use Test\Util\User\Dummy;

#[Group(name: 'DB')]
class LockFeatureTest extends TestCase {
	public const TEST_USER1 = 'test-user1';
	public const TEST_USER2 = 'test-user2';

	/**
	 * Every file created by this test class.
	 *
	 * @var list<string>
	 */
	private const array TEST_FILES = [
		'test-file',
		'test-file2',
		'test-file3',
		'test-file-expire',
		'test-file-infinite',
		'test-file-creation-clock',
		'test-file-dav-infinite',
		'test-file-dav-expiring',
		'test-file-dav-refresh',
		'test-file_public',
		'test-file-client',
		'etag_test',
		'test-expired-lock-is-deprecated',
		'test-expired-lock-is-deprecated-2',
		'test-folder-share',
		'test-file-trash',
	];

	protected LockManager $lockManager;
	protected IRootFolder $rootFolder;
	protected ITimeFactory&MockObject $timeFactory;
	protected IShareManager $shareManager;
	protected ?int $time = null;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$backend = new Dummy();
		$backend->createUser(self::TEST_USER1, self::TEST_USER1);
		$backend->createUser(self::TEST_USER2, self::TEST_USER2);
		\OCP\Server::get(IUserManager::class)->registerBackend($backend);
	}

	public function setUp(): void {
		parent::setUp();
		$this->time = null;
		\OCP\Server::get(IConfig::class)->deleteAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT);
		$this->lockManager = \OCP\Server::get(ILockManager::class);
		$this->rootFolder = \OCP\Server::get(IRootFolder::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->timeFactory->expects(self::any())
			->method('getTime')
			->willReturnCallback(function (): int {
				if ($this->time) {
					return $this->time;
				}
				return time();
			});

		// switch to user2 to clear stale cache
		$this->loginAndGetUserFolder(self::TEST_USER2);

		$folder = $this->loginAndGetUserFolder(self::TEST_USER1);
		$this->deleteTestFiles($folder);

		\OC_Hook::$thrownExceptions = [];
		$this->overwriteService(ITimeFactory::class, $this->timeFactory);
		$this->toTheFuture(0);
	}

	public function testLockUser(): void {
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('test-file', 'AAA');
		$this->shareFileWithUser($file, self::TEST_USER1, self::TEST_USER2);
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
		$file->putContent('BBB');

		/** @var File */
		$file = $this->loginAndGetUserFolder(self::TEST_USER2)
			->get('test-file');
		try {
			$file->putContent('CCC');
			$this->fail('Expected to throw a ManuallyLockedException');
		} catch (ManuallyLockedException $e) {
			self::assertInstanceOf(ManuallyLockedException::class, $e);
			self::assertEquals('BBB', $file->getContent());
		}

		/** @var File */
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->get('test-file');
		$file->putContent('DDD');
		self::assertEquals('DDD', $file->getContent());

		$this->lockManager->unlock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
		/** @var File */
		$file = $this->loginAndGetUserFolder(self::TEST_USER2)
			->get('test-file');
		$file->putContent('EEE');
		self::assertEquals('EEE', $file->getContent());
	}

	public function testLockUserSharedFromSubfolder(): void {
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFolder('test-folder-share')
			->newFile('test-file-subfolder', 'AAA');
		$this->shareFileWithUser($file, self::TEST_USER1, self::TEST_USER2);
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));

		$this->expectException(ManuallyLockedException::class);
		$this->loginAndGetUserFolder(self::TEST_USER2)
			->get('test-file-subfolder')
			->putContent('BBB');
	}

	public function testLockUserTrashedFileCanBeRemoved(): void {
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('test-file-trash', 'AAA');
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
		$file->delete();
		self::logout();

		$user = \OCP\Server::get(IUserManager::class)->get(self::TEST_USER1);
		$trashManager = \OCP\Server::get(ITrashManager::class);
		foreach ($trashManager->listTrashRoot($user) as $item) {
			$trashManager->removeItem($item);
		}

		self::assertSame([], $trashManager->listTrashRoot($user));
	}

	public function testLockEtag(): void {
		$this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('etag_test', 'etag_test');

		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->get('etag_test');
		$oldEtag = $file->getEtag();
		$oldRootEtag = $this->loginAndGetUserFolder(self::TEST_USER1)->getEtag();

		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));

		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->get('etag_test');
		$newRootEtag = $this->loginAndGetUserFolder(self::TEST_USER1)->getEtag();

		self::assertNotEquals($oldRootEtag, $newRootEtag);
		self::assertNotEquals($oldEtag, $file->getEtag());
	}

	public function testUnlockEtag(): void {
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('etag_test', 'etag_test');
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));

		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->get('etag_test');
		$oldEtag = $file->getEtag();
		$oldRootEtag = $this->loginAndGetUserFolder(self::TEST_USER1)->getEtag();

		$this->lockManager->unlock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));

		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->get('etag_test');
		$newRootEtag = $this->loginAndGetUserFolder(self::TEST_USER1)->getEtag();

		self::assertNotEquals($oldRootEtag, $newRootEtag);
		self::assertNotEquals($oldEtag, $file->getEtag());
	}

	public function testLockEtagShare(): void {
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('etag_test', 'etag_test');
		$this->shareFileWithUser($file, self::TEST_USER1, self::TEST_USER2);

		$file = $this->loginAndGetUserFolder(self::TEST_USER2)
			->get('etag_test');
		$oldEtag = $file->getEtag();
		$oldRootEtag = $this->loginAndGetUserFolder(self::TEST_USER2)->getEtag();

		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));

		$file = $this->loginAndGetUserFolder(self::TEST_USER2)
			->get('etag_test');
		$newRootEtag = $this->loginAndGetUserFolder(self::TEST_USER2)->getEtag();

		self::assertNotEquals($oldRootEtag, $newRootEtag);
		self::assertNotEquals($oldEtag, $file->getEtag());
	}

	/**
	 * Every way a lock can be dropped for having expired.
	 *
	 * @return array<string, list<\Closure(LockService, int): void>>
	 */
	public static function expiryTriggers(): array {
		return [
			'the cleanup job' => [static function (LockService $service, int $fileId): void {
				$service->removeLocks($service->getDeprecatedLocks());
			}],
			'a single read' => [static function (LockService $service, int $fileId): void {
				try {
					$service->getLockFromFileId($fileId);
				} catch (LockNotFoundException) {
				}
			}],
			'the bulk read behind a directory PROPFIND' => [static function (LockService $service, int $fileId): void {
				$service->getLockForNodeIds([$fileId]);
			}],
		];
	}

	/**
	 * A lock that expires has to move the etag the way an explicit unlock does.
	 * Sync clients only re-read a file's lock properties when its etag changed,
	 * so without this the desktop keeps showing an expired lock and keeps the
	 * local file read-only until someone locks and unlocks it by hand.
	 *
	 * @param \Closure(LockService, int): void $expire
	 */
	#[DataProvider('expiryTriggers')]
	public function testExpiredLockPropagatesEtag(\Closure $expire): void {
		\OCP\Server::get(IConfig::class)->setAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT, 30);
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)->newFile('etag_test', 'etag_test');
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));

		$file = $this->loginAndGetUserFolder(self::TEST_USER1)->get('etag_test');
		$fileId = $file->getId();
		$lockedEtag = $file->getEtag();
		$lockedRootEtag = $this->loginAndGetUserFolder(self::TEST_USER1)->getEtag();

		$this->toTheFuture(30 * 60 + 1);
		$service = \OCP\Server::get(LockService::class);
		$service->clearCache();
		$expire($service, $fileId);

		$file = $this->loginAndGetUserFolder(self::TEST_USER1)->get('etag_test');
		$newRootEtag = $this->loginAndGetUserFolder(self::TEST_USER1)->getEtag();

		self::assertNotEquals($lockedEtag, $file->getEtag(), 'the file etag must change when the lock expires');
		self::assertNotEquals($lockedRootEtag, $newRootEtag, 'and the change must propagate up the tree');
	}

	/**
	 * An app lock is owned by an app id, not by an account, so the file cannot be
	 * resolved through an owner's folder and has to come from the mount cache.
	 */
	public function testExpiredAppLockPropagatesEtag(): void {
		\OCP\Server::get(IConfig::class)->setAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT, 30);
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)->newFile('etag_test', 'etag_test');
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_APP, 'collaborative_app'));

		$file = $this->loginAndGetUserFolder(self::TEST_USER1)->get('etag_test');
		$lockedEtag = $file->getEtag();

		$this->toTheFuture(30 * 60 + 1);
		$service = \OCP\Server::get(LockService::class);
		$service->clearCache();
		$service->removeLocks($service->getDeprecatedLocks());

		$file = $this->loginAndGetUserFolder(self::TEST_USER1)->get('etag_test');
		self::assertNotEquals($lockedEtag, $file->getEtag(), 'an app owned lock has no account to resolve through');
	}

	public function testUnlockEtagShare(): void {
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('etag_test', 'etag_test');
		$this->shareFileWithUser($file, self::TEST_USER1, self::TEST_USER2);

		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));

		$file = $this->loginAndGetUserFolder(self::TEST_USER2)
			->get('etag_test');
		$oldEtag = $file->getEtag();
		$oldRootEtag = $this->loginAndGetUserFolder(self::TEST_USER2)->getEtag();

		$this->lockManager->unlock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));

		$file = $this->loginAndGetUserFolder(self::TEST_USER2)
			->get('etag_test');
		$newRootEtag = $this->loginAndGetUserFolder(self::TEST_USER2)->getEtag();

		self::assertNotEquals($oldRootEtag, $newRootEtag);
		self::assertNotEquals($oldEtag, $file->getEtag());
	}

	public function testLockUserExpire(): void {
		\OCP\Server::get(IConfig::class)->setAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT, 30);
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('test-file-expire', 'AAA');
		$this->shareFileWithUser($file, self::TEST_USER1, self::TEST_USER2);
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
		$file->putContent('BBB');

		/** @var File */
		$file = $this->loginAndGetUserFolder(self::TEST_USER2)
			->get('test-file-expire');
		try {
			$file->putContent('CCC');
			$this->fail('Expected to throw a ManuallyLockedException');
		} catch (ManuallyLockedException $e) {
			self::assertInstanceOf(ManuallyLockedException::class, $e);
			self::assertEquals('BBB', $file->getContent());
		}

		$this->toTheFuture(3600);
		$file->putContent('CCC');
		self::assertEquals('CCC', $file->getContent());
	}

	public static function expiryProvider(): array {
		return [
			// config, lock ttl, time passed, expired
			[ -1, 0, 31, false],
			[ 30, 0, 29, false],
			[ 30, 0, 31, true],
			[ 30, -1, 31, false],
			[ 20, 30 * 60, 29, false],
			[ 40, 30 * 60, 31, true],
			[ -1, -1, 31, false],
			[ -1, 30 * 60, 29, false],
			[ -1, 30 * 60, 31, true],
		];
	}

	#[DataProvider('expiryProvider')]
	public function testTTLdeterminesExpiryWhenSet(int $configTimeout, int $ttl, int $time, bool $expected): void {
		$service = \OCP\Server::get(LockService::class);
		\OCP\Server::get(IConfig::class)->setAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT, $configTimeout);
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('test-lock-expiry', 'AAA');
		$lock = $this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
		if ($ttl !== 0) {
			$lock->setTTL($ttl);
			$service->update($lock);
		}
		$this->toTheFuture($time * 60);
		$mapToIds = fn (ILock $deprecatedLock): int => $deprecatedLock->getId();
		$deprecated = array_map($mapToIds, $service->getDeprecatedLocks());
		if ($expected) {
			self::assertContains($lock->getId(), $deprecated);
		} else {
			self::assertNotContains($lock->getId(), $deprecated);
		}
	}

	public function testChangedTimeoutAppliesToExistingLocks(): void {
		$service = \OCP\Server::get(LockService::class);
		\OCP\Server::get(IConfig::class)->setAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT, 30);
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('test-expired-lock', 'AAA');
		$lock = $this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
		// Travel past the 30m timeout window.
		$this->toTheFuture(30 * 60 + 1);
		$mapToIds = fn (ILock $deprecatedLock): int => $deprecatedLock->getId();
		\OCP\Server::get(IConfig::class)->setAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT, 40);
		$deprecated = array_map($mapToIds, $service->getDeprecatedLocks());
		self::assertNotContains(
			$lock->getId(),
			$deprecated,
			'The extended expiry timeout should prevent the lock from being returned as deprecated.',
		);
	}

	public function testRenewedLocksAreNotDeprecated(): void {
		$service = \OCP\Server::get(LockService::class);
		\OCP\Server::get(IConfig::class)->setAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT, 30);
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('test-expired-lock', 'AAA');
		$lock = $this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
		// Travel 15m to expand the timeout window.
		$this->toTheFuture(15 * 60);
		$lock = $this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
		// Travel past the original 30m timeout window.
		$this->toTheFuture(15 * 60 + 1);
		$mapToIds = fn (ILock $deprecatedLock): int => $deprecatedLock->getId();
		$deprecated = array_map($mapToIds, $service->getDeprecatedLocks());
		self::assertNotContains(
			$lock->getId(),
			$deprecated,
			'The renewed lock should not be returned as deprecated.',
		);
	}

	public function testValidLocksDoNotSaturateDeprecatedQuery(): void {
		$service = \OCP\Server::get(LockService::class);
		\OCP\Server::get(IConfig::class)->setAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT, 30);
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('test-expired-lock', 'AAA');
		$expired = $this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
		$renew = [];
		for ($i = 0; $i < 10; $i++) {
			$file = $this->loginAndGetUserFolder(self::TEST_USER1)
				->newFile('test-expired-lock-' . $i, 'AAA');
			$renewed = $this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
			$renew[] = $file;
		}
		// Travel 15m to expand the timeout window.
		$this->toTheFuture(15 * 60);
		foreach ($renew as $file) {
			$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
		}
		// Travel past the original 30m timeout window.
		$this->toTheFuture(15 * 60 + 1);
		$mapToIds = fn (ILock $deprecatedLock): int => $deprecatedLock->getId();
		$deprecated = array_map($mapToIds, $service->getDeprecatedLocks(10));
		self::assertContains(
			$expired->getId(),
			$deprecated,
			'The exired lock should not be returned as deprecated despite the renewed locks.',
		);
		self::assertNotContains(
			$renewed->getId(),
			$deprecated,
			'The exired lock should not be returned as deprecated despite the renewed locks.',
		);
	}

	public function testRemoveLocks(): void {
		$service = \OCP\Server::get(LockService::class);
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('test-file-remove-lock', 'AAA');
		$lock = $this->lockManager->lock(
			new LockContext($file, ILock::TYPE_USER, self::TEST_USER1)
		);

		self::assertGreaterThan(0, $lock->getId());

		$service->removeLocks([$lock]);

		self::assertCount(0, $this->lockManager->getLocks($file->getId()));
	}

	/**
	 * Reading the wall clock here instead would race the clock tests mock in.
	 */
	public function testLockCreationUsesTheInjectedClock(): void {
		$this->time = strtotime('2000-01-01T00:00:00+00:00');
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)->newFile('test-file-creation-clock', 'AAA');
		$lock = $this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));

		self::assertSame($this->time, $lock->getCreatedAt());
	}

	// Use expired locks to model the cron cleanup workflow:
	// getDeprecatedLocks() selects stale locks and removeLocks() deletes them.
	public function testRemoveDeprecatedLocks(): void {
		$service = \OCP\Server::get(LockService::class);
		\OCP\Server::get(IConfig::class)->setAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT, 30);
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)->newFile('test-expired-lock-remove-1', 'AAA');
		$lock1 = $this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
		$file2 = $this->loginAndGetUserFolder(self::TEST_USER1)->newFile('test-expired-lock-remove-2', 'AAA');
		$lock2 = $this->lockManager->lock(new LockContext($file2, ILock::TYPE_USER, self::TEST_USER1));
		$this->toTheFuture(30 * 60 + 1);
		$mapToIds = fn (ILock $lock): int => $lock->getId();
		$deprecated = array_map($mapToIds, $service->getDeprecatedLocks());

		self::assertContains($lock1->getId(), $deprecated);
		self::assertContains($lock2->getId(), $deprecated);

		$service->removeLocks([$lock1, $lock2]);
		$deprecated = array_map($mapToIds, $service->getDeprecatedLocks());

		self::assertNotContains($lock1->getId(), $deprecated);
		self::assertNotContains($lock2->getId(), $deprecated);
	}

	public function testLockUserInfinite(): void {
		\OCP\Server::get(IConfig::class)->setAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT, 0);
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('test-file-infinite', 'AAA');
		$this->shareFileWithUser($file, self::TEST_USER1, self::TEST_USER2);
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
		$file->putContent('BBB');

		/** @var File */
		$file = $this->loginAndGetUserFolder(self::TEST_USER2)
			->get('test-file-infinite');
		try {
			$file->putContent('CCC');
			$this->fail('Expected to throw a ManuallyLockedException');
		} catch (ManuallyLockedException $e) {
			self::assertInstanceOf(ManuallyLockedException::class, $e);
			self::assertEquals('BBB', $file->getContent());
		}

		$this->toTheFuture(3600);
		/** @var File */
		$file = $this->loginAndGetUserFolder(self::TEST_USER2)
			->get('test-file-infinite');
		try {
			$file->putContent('DDD');
			$this->fail('Expected to throw a ManuallyLockedException');
		} catch (ManuallyLockedException $e) {
			self::assertInstanceOf(ManuallyLockedException::class, $e);
			self::assertEquals('BBB', $file->getContent());
		}
	}

	/**
	 * Clients read the remaining lifetime from the WebDAV property and treat 0 as
	 * "no expiry". Under the default configuration the internal lifetime is
	 * negative, and sending that raw put the expiry date in the past.
	 */
	public function testInfiniteLockReportsNoExpiryOverWebdav(): void {
		$folder = $this->loginAndGetUserFolder(self::TEST_USER1);

		$infinite = $folder->newFile('test-file-dav-infinite', 'AAA');
		$this->lockManager->lock(new LockContext($infinite, ILock::TYPE_USER, self::TEST_USER1));
		self::assertSame(0, $this->davLockTimeout($infinite));

		\OCP\Server::get(IConfig::class)->setAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT, '30');
		$expiring = $folder->newFile('test-file-dav-expiring', 'AAA');
		$this->lockManager->lock(new LockContext($expiring, ILock::TYPE_USER, self::TEST_USER1));
		self::assertSame(30 * 60, $this->davLockTimeout($expiring));
	}

	/**
	 * A WebDAV client keeps refreshing its lock while the file is open, each
	 * time asking for the same Timeout. The expiry has to move out from the
	 * refresh, otherwise the lock dies at the first Timeout and every later
	 * save fails although the client refreshed on schedule.
	 */
	public function testWebdavLockRefreshExtendsExpiry(): void {
		$this->loginAndGetUserFolder(self::TEST_USER1)->newFile('test-file-dav-refresh', 'AAA');
		$backend = new LockBackend(
			\OCP\Server::get(FileService::class),
			\OCP\Server::get(LockService::class),
			false,
			\OCP\Server::get(IUserSession::class),
		);
		$lockInfo = new LockInfo();
		$lockInfo->token = 'test-file-dav-refresh-token';
		$lockInfo->timeout = 3600;
		$lockInfo->owner = self::TEST_USER1;
		$lockInfo->scope = LockInfo::EXCLUSIVE;

		self::assertTrue($backend->lock('test-file-dav-refresh', $lockInfo));
		$this->toTheFuture(1800);
		self::assertTrue($backend->lock('test-file-dav-refresh', $lockInfo));

		$this->toTheFuture(1800 + 60);
		self::assertCount(1, $backend->getLocks('test-file-dav-refresh', false));
	}

	/**
	 * The standard {DAV:}timeout property has its own sentinel for a lock that
	 * never expires (RFC4918 renders it as "Infinite", which Sabre only emits
	 * for a timeout of exactly -1). Sending the raw negative internal lifetime
	 * there produced the invalid "Second--60"; -60 and 0 are what
	 * LockService::lock() actually stores for the two "never expires" configs.
	 */
	public function testInfiniteLockReportsStandardWebdavTimeoutAsInfinite(): void {
		self::assertSame(LockInfo::TIMEOUT_INFINITE, (new FileLock(-60))->toLockInfo()->timeout);
		self::assertSame(LockInfo::TIMEOUT_INFINITE, (new FileLock(0))->toLockInfo()->timeout);
		self::assertSame(30 * 60, (new FileLock(30))->toLockInfo()->timeout);
	}

	public function testLockApp(): void {
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('test-file2', 'AAA');
		$this->shareFileWithUser($file, self::TEST_USER1, self::TEST_USER2);
		$scope = new LockContext($file, ILock::TYPE_APP, 'collaborative_app');
		$this->lockManager->lock($scope);
		try {
			$file->putContent('BBB');
			$this->fail('Expected to throw a ManuallyLockedException');
		} catch (ManuallyLockedException $e) {
			self::assertInstanceOf(ManuallyLockedException::class, $e);
			self::assertEquals('AAA', $file->getContent());
		}

		$this->lockManager->runInScope($scope, function () use ($file): void {
			self::assertEquals('collaborative_app', $this->lockManager->getLockInScope()->getOwner());
			$file->putContent('EEE');
			self::assertEquals('EEE', $file->getContent());
		});

		/** @var File $sharedFile */
		$sharedFile = $this->loginAndGetUserFolder(self::TEST_USER2)
			->get('test-file2');
		$this->lockManager->runInScope($scope, function () use ($sharedFile): void {
			self::assertEquals('collaborative_app', $this->lockManager->getLockInScope()->getOwner());
			$sharedFile->putContent('FFF');
			self::assertEquals('FFF', $sharedFile->getContent());
		});
	}

	public function testLockDifferentApps(): void {
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('test-file3', 'AAA');
		$scope = new LockContext($file, ILock::TYPE_APP, 'collaborative_app');
		$this->lockManager->lock($scope);

		$this->lockManager->runInScope($scope, function () use ($file): void {
			self::assertEquals('collaborative_app', $this->lockManager->getLockInScope()->getOwner());
			$file->putContent('EEE');
			self::assertEquals('EEE', $file->getContent());
		});

		$otherAppScope = new LockContext($file, ILock::TYPE_APP, 'other_app');
		$this->lockManager->runInScope($otherAppScope, function () use ($file): void {
			self::assertEquals('other_app', $this->lockManager->getLockInScope()->getOwner());
			try {
				$file->putContent('BBB');
				$this->fail('Expected to throw a ManuallyLockedException');
			} catch (ManuallyLockedException $e) {
				self::assertInstanceOf(ManuallyLockedException::class, $e);
				self::assertEquals('EEE', $file->getContent());
			}
		});
	}

	public function testLockDifferentAppsPublic(): void {
		self::logout();
		$file = $this->rootFolder->getUserFolder(self::TEST_USER1)
			->newFile('test-file_public', 'AAA');
		$scope = new LockContext($file, ILock::TYPE_APP, 'collaborative_app');
		$this->lockManager->lock($scope);

		$this->lockManager->runInScope($scope, function () use ($file): void {
			self::assertEquals('collaborative_app', $this->lockManager->getLockInScope()->getOwner());
			$file->putContent('EEE');
			self::assertEquals('EEE', $file->getContent());
		});

		$otherAppScope = new LockContext($file, ILock::TYPE_APP, 'other_app');
		$this->lockManager->runInScope($otherAppScope, function () use ($file): void {
			self::assertEquals('other_app', $this->lockManager->getLockInScope()->getOwner());
			try {
				$file->putContent('BBB');
				$this->fail('Expected to throw a ManuallyLockedException');
			} catch (ManuallyLockedException $e) {
				self::assertInstanceOf(ManuallyLockedException::class, $e);
				self::assertEquals('EEE', $file->getContent());
			}
		});
	}

	/**
	 * Ensure that a lock can be extended and the same lock is kept
	 */
	public function testExtendLock(): void {
		\OCP\Server::get(IConfig::class)->setAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT, 15);

		// Create a file and lock it
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)->newFile('test-file-extend', 'AAA');
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
		$locks = $this->lockManager->getLocks($file->getId());

		// We should have one lock for that file with 15 minutes ETA
		$this->assertCount(1, $locks);
		$this->assertEquals(0, $locks[0]->getTtl(), 'Lock does not have a ttl set.');
		$this->assertEquals(15 * 60, $locks[0]->getTimeout(), 'Lock has the default timeout.');
		$this->assertEqualsWithDelta(15 * 60, $locks[0]->getEta(), 2, 'Initial lock ETA should be approximately 15 minutes');

		// going to the future we see the ETA to be 5 minutes
		$this->toTheFuture(10 * 60);
		$locks = $this->lockManager->getLocks($file->getId());
		$this->assertCount(1, $locks);
		$this->assertEqualsWithDelta(5 * 60, $locks[0]->getEta(), 2, 'After 10 minutes, ETA should be approximately 5 minutes');
		$id = $locks[0]->getId();

		// Extend the lock (lock again)
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));

		// The lock should only be extended, so same ID but fresh ETA
		$locks = $this->lockManager->getLocks($file->getId());
		$this->assertCount(1, $locks);
		$this->assertEqualsWithDelta(15 * 60, $locks[0]->getEta(), 2, 'Extended lock ETA should be approximately 15 minutes');
		$this->assertEquals($id, $locks[0]->getId());
	}

	/**
	 * Regression test for https://github.com/nextcloud/files_lock/issues/130
	 */
	public function testExtendInfiniteLock(): void {
		\OCP\Server::get(IConfig::class)->setAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT, '0');

		// Create a file and lock it
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)->newFile('test-file-extend-infinite', 'AAA');
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));
		$locks = $this->lockManager->getLocks($file->getId());

		// We should have one lock for that file with infinite ETA
		$this->assertCount(1, $locks);
		$this->assertEquals(FileLock::ETA_INFINITE, $locks[0]->getEta());
		$id = $locks[0]->getId();

		// Extend the lock (lock again)
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));

		// The lock should only be extended, and keep the infinite ETA
		$locks = $this->lockManager->getLocks($file->getId());
		$this->assertCount(1, $locks);
		$this->assertEquals(FileLock::ETA_INFINITE, $locks[0]->getEta());
		$this->assertEquals($id, $locks[0]->getId());
	}

	public function testTokenIsPersisted(): void {
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)
			->newFile('test-file-token', 'AAA');
		$lock = $this->lockManager->lock(
			new LockContext($file, ILock::TYPE_TOKEN, self::TEST_USER1)
		);

		$locks = $this->lockManager->getLocks($file->getId());

		self::assertCount(1, $locks);
		self::assertNotSame('', $lock->getToken());
		self::assertSame($lock->getToken(), $locks[0]->getToken());
	}

	public function testUnlockStaleClientLock(): void {
		\OCP\Server::get(IConfig::class)->setAppValue(Application::APP_ID, ConfigLexicon::LOCK_TIMEOUT, '0');

		// Create a file and lock it as the desktop client would
		$file = $this->loginAndGetUserFolder(self::TEST_USER1)->newFile('test-file-client', 'AAA');
		$this->shareFileWithUser($file, self::TEST_USER1, self::TEST_USER2);

		$this->lockManager->lock(new LockContext($file, ILock::TYPE_TOKEN, self::TEST_USER1));
		$locks = $this->lockManager->getLocks($file->getId());
		$this->assertCount(1, $locks);

		// Other users cannot unlock
		try {
			$this->lockManager->unlock(new LockContext($file, ILock::TYPE_TOKEN, self::TEST_USER2));
			$locks = [];
		} catch (\OCP\PreConditionNotMetException) {
			$locks = $this->lockManager->getLocks($file->getId());
		}
		$this->assertCount(1, $locks);

		// The owner can stil force unlock it as done through the OCS controller
		\OCP\Server::get(\OCA\FilesLock\Service\LockService::class)->enableUserOverride();
		$this->lockManager->unlock(new LockContext($file, ILock::TYPE_USER, self::TEST_USER1));

		$locks = $this->lockManager->getLocks($file->getId());
		$this->assertCount(0, $locks);
	}

	/**
	 * The display name of a federated lock comes from the remote as free text.
	 * It is not a local user id and must not be treated as one.
	 */
	public function testRemoteLockKeepsTheRemoteDisplayName(): void {
		$this->loginAsUser(self::TEST_USER1);

		$storage = $this->createMock(\OCA\Files_Sharing\External\Storage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(
			static fn (string $class): bool => $class === \OC\Files\Storage\DAV::class
		);
		$storage->method('getPropfindPropertyValue')->willReturnCallback(
			static fn (string $path, string $property): mixed => match ($property) {
				Application::DAV_PROPERTY_LOCK => '1',
				Application::DAV_PROPERTY_LOCK_OWNER_DISPLAYNAME => 'Alice Remote',
				Application::DAV_PROPERTY_LOCK_OWNER_TYPE => (string)ILock::TYPE_USER,
				default => null,
			}
		);
		$storage->method('getRemote')->willReturn('https://cloud.example.org/remote.php/dav');

		$node = $this->createMock(\OCP\Files\Node::class);
		$node->method('getStorage')->willReturn($storage);
		$node->method('getInternalPath')->willReturn('files/remote-locked.txt');

		$service = \OCP\Server::get(LockService::class);
		$lock = $service->getRemoteLockFromDav(424242, $node);

		$this->assertNotNull($lock);
		$this->assertSame('Alice Remote@cloud.example.org', $lock->getDisplayName());
		$this->assertSame('', $lock->getOwner(), 'a remote display name is not a local user id');
		$this->assertSame(
			'Alice Remote@cloud.example.org',
			$service->injectMetadata($lock)->getDisplayName(),
			'the propfind path runs every lock through injectMetadata'
		);
	}

	/**
	 * A plain WebDAV mount (e.g. external storage) has no federated remote,
	 * so the lock is shown without a host suffix.
	 */
	public function testRemoteLockOnPlainDavStorage(): void {
		$this->loginAsUser(self::TEST_USER1);

		$storage = $this->createMock(\OC\Files\Storage\DAV::class);
		$storage->method('instanceOfStorage')->willReturnCallback(
			static fn (string $class): bool => $class === \OC\Files\Storage\DAV::class
		);
		$storage->method('getPropfindPropertyValue')->willReturnCallback(
			static fn (string $path, string $property): mixed => match ($property) {
				Application::DAV_PROPERTY_LOCK => '1',
				Application::DAV_PROPERTY_LOCK_OWNER_DISPLAYNAME => 'Alice Remote',
				default => null,
			}
		);

		$node = $this->createMock(\OCP\Files\Node::class);
		$node->method('getStorage')->willReturn($storage);
		$node->method('getInternalPath')->willReturn('files/remote-locked.txt');

		$lock = \OCP\Server::get(LockService::class)->getRemoteLockFromDav(424242, $node);

		$this->assertNotNull($lock);
		$this->assertSame('Alice Remote', $lock->getDisplayName());
	}

	private function davLockTimeout(File $file): ?int {
		$view = new View('/' . self::TEST_USER1 . '/files');
		$propFind = new PropFind($file->getName(), [Application::DAV_PROPERTY_LOCK_TIMEOUT]);
		\OCP\Server::get(LockPlugin::class)->customProperties($propFind, new DavFile($view, $file));

		return $propFind->get(Application::DAV_PROPERTY_LOCK_TIMEOUT);
	}

	private function loginAndGetUserFolder(string $userId) {
		$this->loginAsUser($userId);
		return $this->rootFolder->getUserFolder($userId);
	}

	private function shareFileWithUser(\OCP\Files\File $file, string $owner, string $user): void {
		$this->shareManager = \OCP\Server::get(IShareManager::class);
		$share1 = $this->shareManager->newShare();
		$share1->setNode($file)
			->setSharedBy($owner)
			->setSharedWith($user)
			->setShareType(IShare::TYPE_USER)
			->setPermissions(19);
		$share1 = $this->shareManager->createShare($share1);
		$share1->setStatus(IShare::STATUS_ACCEPTED);
		$this->shareManager->updateShare($share1);
	}

	private function toTheFuture(int $seconds): void {
		$this->time ??= time();
		$this->time += $seconds;
	}

	private function deleteTestFiles(\OCP\Files\Folder $folder): void {
		foreach (self::TEST_FILES as $filename) {
			$folder->delete($filename);
		}
	}

	public function tearDown(): void {
		// Adjust if new fixtures ever create files for TEST_USER2 too
		$folder = $this->rootFolder->getUserFolder(self::TEST_USER1);
		$this->deleteTestFiles($folder);
		parent::tearDown();
	}
}
