<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Index the lock owner, with the id so a filtered list can be paged in id order.
 */
class Version36000Date20261214000000 extends SimpleMigrationStep {
	public const INDEX_USER = 'files_lock_user';

	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('files_lock');
		if ($table->hasIndex(self::INDEX_USER)) {
			return null;
		}

		$table->addIndex(['user_id', 'id'], self::INDEX_USER);
		return $schema;
	}
}
