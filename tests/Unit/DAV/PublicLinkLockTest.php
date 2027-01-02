<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Tests\Unit\DAV;

use OCA\FilesLock\DAV\LockBackend;
use OCA\FilesLock\DAV\LockPlugin;
use OCA\FilesLock\Service\FileService;
use OCA\FilesLock\Service\LockService;
use OCP\Files\Node;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Locks\LockInfo;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;

class PublicLinkLockTest extends TestCase {
	private FileService&MockObject $fileService;
	private LockService&MockObject $lockService;

	#[\Override]
	protected function setUp(): void {
		$this->fileService = $this->createMock(FileService::class);
		$this->lockService = $this->createMock(LockService::class);
	}

	private function userSession(?string $uid): IUserSession&MockObject {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(
			$uid === null ? null : $this->createConfiguredMock(IUser::class, ['getUID' => $uid])
		);
		return $userSession;
	}

	public function testLockWithoutUserIsAcknowledgedWithoutStoring(): void {
		$this->fileService->expects($this->never())->method('getFileFromUri');
		$this->fileService->expects($this->never())->method('getFileFromAbsoluteUri');
		$this->lockService->expects($this->never())->method('lock');

		$backend = new LockBackend($this->fileService, $this->lockService, false, $this->userSession(null));
		$lockInfo = new LockInfo();
		$lockInfo->token = 'token';

		$this->assertTrue($backend->lock('a.txt', $lockInfo));
	}

	public function testLockWithUserStillResolvesTheFile(): void {
		$this->fileService->expects($this->once())->method('getFileFromUri')->with('a.txt')->willReturn($this->createMock(Node::class));
		$this->lockService->expects($this->once())->method('lock')->willThrowException(new \OCP\Files\NotFoundException());

		$backend = new LockBackend($this->fileService, $this->lockService, false, $this->userSession('alice'));
		$lockInfo = new LockInfo();
		$lockInfo->token = 'token';

		$this->assertTrue($backend->lock('a.txt', $lockInfo));
	}

	public function testUnlockWithoutUserDoesNotReleaseLocks(): void {
		$this->lockService->expects($this->never())->method('unlock');
		$this->fileService->expects($this->never())->method('getFileFromAbsoluteUri');

		$plugin = new LockPlugin($this->lockService, $this->fileService, $this->userSession(null));
		$response = new Response();

		$this->assertFalse($plugin->httpUnlock(new Request('UNLOCK', '/', ['Lock-Token' => '<opaquelocktoken:abc>']), $response));
		$this->assertSame(204, $response->getStatus());
	}

	public function testUserLockWithoutUserIsForbidden(): void {
		$this->fileService->expects($this->never())->method('getFileFromAbsoluteUri');
		$this->lockService->expects($this->never())->method('lock');

		$plugin = new LockPlugin($this->lockService, $this->fileService, $this->userSession(null));

		$this->expectException(Forbidden::class);
		$plugin->httpLock(new Request('LOCK', '/', ['X-User-Lock' => '1']), new Response());
	}

	public function testUserUnlockWithoutUserIsForbidden(): void {
		$this->fileService->expects($this->never())->method('getFileFromAbsoluteUri');
		$this->lockService->expects($this->never())->method('unlock');

		$plugin = new LockPlugin($this->lockService, $this->fileService, $this->userSession(null));

		$this->expectException(Forbidden::class);
		$plugin->httpUnlock(new Request('UNLOCK', '/', ['X-User-Lock' => '1']), new Response());
	}

	public function testTokensOfUnstoredLocksAreAcceptedWithoutUser(): void {
		$plugin = new LockPlugin($this->lockService, $this->fileService, $this->userSession(null));
		$conditions = [
			['uri' => 'files/token/a.txt', 'tokens' => [
				['negate' => false, 'token' => 'opaquelocktoken:abc', 'etag' => ''],
			]],
		];

		$plugin->validateTokens(new Request('PUT', '/'), $conditions);

		$this->assertTrue($conditions[0]['tokens'][0]['validToken']);
	}
}
