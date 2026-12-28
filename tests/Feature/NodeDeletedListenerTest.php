<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Tests\Feature;

use OC\Files\Node\HookConnector;
use OCA\Files_Trashbin\Trash\ITrashManager;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\LockContext;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\Group;

#[Group(name: 'DB')]
class NodeDeletedListenerTest extends LockTestCase {
	protected function setUp(): void {
		parent::setUp();
		// the server test case clears all hooks after each class, including those that dispatch node events
		\OCP\Server::get(HookConnector::class)->viewToNode();
	}

	public function testLockIsRemovedWhenFileIsMovedToTrash(): void {
		$folder = $this->loginAndGetUserFolder(self::USER1);
		$file = $folder->newFile('trashed.txt', 'AAA');
		$otherFile = $folder->newFile('kept.txt', 'AAA');
		$fileId = $file->getId();
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::USER1));
		$this->lockManager->lock(new LockContext($otherFile, ILock::TYPE_USER, self::USER1));

		$file->delete();

		$user = \OCP\Server::get(IUserManager::class)->get(self::USER1);
		$trashedIds = array_map(
			fn ($item) => $item->getId(),
			\OCP\Server::get(ITrashManager::class)->listTrashRoot($user)
		);
		self::assertContains($fileId, $trashedIds);
		self::assertSame(0, $this->lockRowCount($fileId));
		self::assertSame(1, $this->lockRowCount($otherFile->getId()));
	}

	public function testLockIsKeptWhenRecipientLeavesShare(): void {
		$file = $this->sharedFile('shared.txt');
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::USER1));

		$recipientFolder = $this->loginAndGetUserFolder(self::USER2);
		$recipientFolder->get('shared.txt')->delete();

		self::assertFalse($recipientFolder->nodeExists('shared.txt'));
		self::assertSame(1, $this->lockRowCount($file->getId()));
	}

	public function testLockIsKeptWhenFileMovesToAnotherStorage(): void {
		$target = $this->loginAndGetUserFolder(self::USER2)->newFolder('target');
		$this->shareWith($target, self::USER2, self::USER1, 31);
		$folder = $this->loginAndGetUserFolder(self::USER1);
		$file = $folder->newFile('moved.txt', 'AAA');
		$fileId = $file->getId();
		$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, self::USER1));

		$file->move($folder->getPath() . '/target/moved.txt');

		self::assertSame($fileId, $folder->get('target/moved.txt')->getId());
		self::assertSame(1, $this->lockRowCount($fileId));
	}
}
