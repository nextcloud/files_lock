<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Tests\Unit\AuditLog;

use OCA\FilesLock\AuditLog\Operation;
use PHPUnit\Framework\TestCase;

class OperationTest extends TestCase {
	public function testOperationIdsMatchServerFormat(): void {
		foreach (Operation::cases() as $operation) {
			$this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
		}
	}

	public function testEventCarriesMessageParametersAndOperation(): void {
		$event = Operation::LockForceRemoved->event('Lock on file %s held by %s', ['fileId' => 42, 'lockOwner' => 'alice']);

		$this->assertSame('Lock on file %s held by %s', $event->getLogMessage());
		$this->assertSame(['fileId' => 42, 'lockOwner' => 'alice'], $event->getParameters());
		$this->assertSame('files_lock.lock.force_removed', $event->getOperation());
	}

	public function testNullParameterBecomesEmptyString(): void {
		$event = Operation::LockForceRemoved->event('Lock held by %s', ['lockOwner' => null]);

		$this->assertSame(['lockOwner' => ''], $event->getParameters());
	}
}
