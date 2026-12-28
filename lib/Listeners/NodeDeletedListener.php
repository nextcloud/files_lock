<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Listeners;

use OCA\FilesLock\Exceptions\LockNotFoundException;
use OCA\FilesLock\Service\LockService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException;
use Override;

/**
 * A file keeps its id in the trash bin, so its lock has to be removed explicitly.
 *
 * CacheEntryRemovedEvent is no replacement: it is also dispatched when a file
 * moves to another storage and keeps its id.
 *
 * @template-implements IEventListener<NodeDeletedEvent>
 */
class NodeDeletedListener implements IEventListener {
	public function __construct(
		private readonly LockService $lockService,
	) {
	}

	#[Override]
	public function handle(Event $event): void {
		if (!$event instanceof NodeDeletedEvent) {
			return;
		}

		try {
			$lock = $this->lockService->getLockFromFileId($event->getNode()->getId());
		} catch (LockNotFoundException|NotFoundException|InvalidPathException) {
			return;
		}

		$this->lockService->removeLocks([$lock]);
	}
}
