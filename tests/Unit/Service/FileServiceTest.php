<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Tests\Unit\Service;

use ErrorException;
use OCA\FilesLock\Service\FileService;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Node;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FileServiceTest extends TestCase {

	#[DataProvider('absoluteUriProvider')]
	public function testGetFileFromAbsoluteUri(string $uri, string $expectedPath): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$node = $this->createMock(Node::class);
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->expects($this->once())->method('get')->with($expectedPath)->willReturn($node);
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);

		set_error_handler(static function (int $errno, string $errstr): never {
			throw new ErrorException($errstr, 0, $errno);
		});
		try {
			$result = (new FileService($userSession, $rootFolder))->getFileFromAbsoluteUri($uri);
		} finally {
			restore_error_handler();
		}

		$this->assertSame($node, $result);
	}

	public static function absoluteUriProvider(): array {
		return [
			'single segment' => ['files', '/'],
			'single segment with slashes' => ['/files/', '/'],
			'user root' => ['files/alice', '/'],
			'file' => ['files/alice/dir/file.txt', '/dir/file.txt/'],
		];
	}
}
