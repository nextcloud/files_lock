<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Tests\Unit\DAV;

use OC\Files\Storage\DAV;
use OCA\FilesLock\DAV\LockPlugin;
use OCA\FilesLock\Service\FileService;
use OCA\FilesLock\Service\LockService;
use OCP\Files\File;
use OCP\Files\Storage\IStorage;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Sabre\DAV\Server;
use Sabre\DAV\Tree;
use Sabre\DAV\Xml\Service;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;

class LockPluginTest extends TestCase {

	/**
	 * @dataProvider fileOwnerProvider
	 */
	public function testLockReadsFileAsLocalUser(string $ownerId, bool $isDavStorage, string $expectedUser): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(fn (string $class): bool => $isDavStorage && $class === DAV::class);

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$file->method('getOwner')->willReturn($this->createConfiguredMock(IUser::class, ['getUID' => $ownerId]));
		$file->method('getStorage')->willReturn($storage);

		$fileService = $this->createMock(FileService::class);
		$fileService->method('getFileFromAbsoluteUri')->willReturn($file);
		$fileService->expects($this->once())->method('getFileFromId')->with($expectedUser)->willReturn($file);

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($this->createConfiguredMock(IUser::class, ['getUID' => 'bob']));

		$server = $this->createMock(Server::class);
		$server->tree = $this->createMock(Tree::class);
		$server->xml = new Service();
		$server->method('getRequestUri')->willReturn('files/bob/file.txt');

		$plugin = new LockPlugin($this->createMock(LockService::class), $fileService, $userSession);
		$plugin->initialize($server);
		$plugin->httpLock(new Request('LOCK', '/', ['X-User-Lock' => '1']), new Response());
	}

	public static function fileOwnerProvider(): array {
		return [
			'local owner' => ['alice', false, 'alice'],
			'federated owner' => ['alice@remote.example', true, 'bob'],
		];
	}
}
