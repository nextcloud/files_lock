<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Migration;

use Closure;
use Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Lock\ILock;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version36000Date20261217000000 extends SimpleMigrationStep {

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * Ensure old infite locks also expire once an expiry time is configured.
	 *
	 * @param Closure $schemaClosure The `\Closure` returns a `ISchemaWrapper`
	 *
	 * @throws Exception
	 */
	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('files_lock')
			->set('ttl', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->where(
				$qb->expr()->lt('ttl', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			)
			->andWhere(
				$qb->expr()->neq('type', $qb->createNamedParameter(ILock::TYPE_TOKEN, IQueryBuilder::PARAM_INT))
			);
		$qb->executeStatement();
	}
}
