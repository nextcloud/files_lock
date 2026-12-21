<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FilesLock\Db;

use OCA\FilesLock\ConfigLexicon;
use OCA\FilesLock\Cron\Unlock;
use OCA\FilesLock\Exceptions\LockNotFoundException;
use OCA\FilesLock\Model\FileLock;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Lock\ILock;
use OCP\IDBConnection;
use OCP\Server;

/**
 * Class LocksRequest
 *
 * @package OCA\FilesLock\Db
 */
class LocksRequest {
	public const string TABLE_LOCKS = 'files_lock';

	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly IDBConnection $connection,
	) {
	}

	public function save(FileLock $lock): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert(self::TABLE_LOCKS);
		$qb->setValue('user_id', $qb->createNamedParameter($lock->getOwner()))
			->setValue('file_id', $qb->createNamedParameter($lock->getFileId()))
			->setValue('token', $qb->createNamedParameter($lock->getToken()))
			->setValue('creation', $qb->createNamedParameter($lock->getCreatedAt()))
			->setValue('type', $qb->createNamedParameter($lock->getType()))
			->setValue('ttl', $qb->createNamedParameter($lock->getTTL()))
			->setValue('owner', $qb->createNamedParameter($lock->getDisplayName() ?? ''));

		try {
			$qb->executeStatement();
			$lock->setId($qb->getLastInsertId());
		} catch (Exception $e) {
			if ($e->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return;
			}
			throw $e;
		}
	}

	public function update(FileLock $lock): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->update(self::TABLE_LOCKS);
		$qb->set('token', $qb->createNamedParameter($lock->getToken()))
			->set('ttl', $qb->createNamedParameter($lock->getTTL()))
			->set('user_id', $qb->createNamedParameter($lock->getOwner()))
			->set('owner', $qb->createNamedParameter($lock->getDisplayName() ?? ''))
			->set('scope', $qb->createNamedParameter($lock->getScope()))
			->set('creation', $qb->createNamedParameter($lock->getCreatedAt()))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($lock->getId())));

		$qb->executeStatement();
	}

	public function delete(FileLock $lock): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->delete(self::TABLE_LOCKS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($lock->getId())));

		$qb->executeStatement();
	}

	/**
	 * @param int[] $ids
	 */
	public function removeIds(array $ids): void {
		if (empty($ids)) {
			return;
		}

		$qb = $this->connection->getQueryBuilder();
		$qb->delete(self::TABLE_LOCKS)
			->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));

		$qb->executeStatement();
	}

	/**
	 * @throws LockNotFoundException
	 */
	public function getFromFileId(int $fileId): FileLock {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('id', 'user_id', 'file_id', 'token', 'creation', 'type', 'ttl', 'owner')
			->from(self::TABLE_LOCKS)
			->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId)));

		return $this->getLockFromRequest($qb->executeQuery());
	}

	/**
	 * @param list<int> $fileIds
	 *
	 * @return list<FileLock>
	 * @throws LockNotFoundException
	 */
	public function getFromFileIds(array $fileIds): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('id', 'user_id', 'file_id', 'token', 'creation', 'type', 'ttl', 'owner')
			->from(self::TABLE_LOCKS)
			->where($qb->expr()->in('file_id', $qb->createNamedParameter($fileIds, IQueryBuilder::PARAM_INT_ARRAY)));

		return $this->getLocksFromRequest($qb->executeQuery());
	}

	/**
	 * @return list<FileLock>
	 */
	public function getFromOwner(string $userId): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('id', 'user_id', 'file_id', 'token', 'creation', 'type', 'ttl', 'owner')
			->from(self::TABLE_LOCKS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('type', $qb->createNamedParameter([ILock::TYPE_USER, ILock::TYPE_TOKEN], IQueryBuilder::PARAM_INT_ARRAY)));

		return $this->getLocksFromRequest($qb->executeQuery());
	}

	/**
	 * @return list<FileLock>
	 */
	public function getAll(): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('id', 'user_id', 'file_id', 'token', 'creation', 'type', 'ttl', 'owner')
			->from(self::TABLE_LOCKS);

		return $this->getLocksFromRequest($qb->executeQuery());
	}

	/**
	 * @param int $limit how many locks to retrieve (0 for all, default)
	 *
	 * @return list<FileLock>
	 * @throws Exception
	 */
	public function getExpiredLocks(int $limit = 0): array {
		$timeout = $this->appConfig->getAppValueInt(ConfigLexicon::LOCK_TIMEOUT);
		$now = Server::get(ITimeFactory::class)->getTime();
		// locks older than this timestamp are expired
		$expiredTime = $timeout === FileLock::ETA_INFINITE
			? 0 // no expiry
			: $now - $timeout * 60;
		$qb = $this->connection->getQueryBuilder();
		$qb->select('id', 'user_id', 'file_id', 'token', 'creation', 'type', 'ttl', 'owner')
			->from(self::TABLE_LOCKS)
			->where($qb->expr()->orX(
				$qb->expr()->andX(
					$qb->expr()->eq('ttl', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
					$qb->expr()->lt('creation', $qb->createNamedParameter($expiredTime, IQueryBuilder::PARAM_INT))
				),
				$qb->expr()->andX(
					$qb->expr()->gt('ttl', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)),
					$qb->expr()->lt($qb->func()->add('creation', 'ttl'), $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
				)
			));

		if ($limit !== 0) {
			$qb->setMaxResults($limit);
		}

		return $this->getLocksFromRequest($qb->executeQuery());
	}

	/**
	 * @throws LockNotFoundException
	 */
	protected function getLockFromRequest(IResult $result): FileLock {
		$row = $result->fetch();
		if ($row === false) {
			throw new LockNotFoundException('Lock not found');
		}

		return $this->parseLockSelectSql($row);
	}

	/**
	 * @return list<FileLock>
	 */
	public function getLocksFromRequest(IResult $result): array {
		$locks = [];
		while ($row = $result->fetch()) {
			$locks[] = $this->parseLockSelectSql($row);
		}
		return $locks;
	}

	public function parseLockSelectSql(array $data): FileLock {
		$timeout = $this->appConfig->getAppValueInt(ConfigLexicon::LOCK_TIMEOUT);
		$lock = new FileLock($timeout);
		$lock->importFromDatabase($data);

		return $lock;
	}

	public function uninstall(): void {
		$this->connection->dropTable(self::TABLE_LOCKS);
		$this->removeFromJobs();
		$this->removeFromMigrations();
	}

	public function removeFromMigrations(): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->delete('migrations');
		$qb->where($qb->expr()->eq('app', $qb->createNamedParameter('files_lock')));
		$qb->executeStatement();
	}

	public function removeFromJobs(): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->delete('jobs');
		$qb->where($qb->expr()->eq('class', $qb->createNamedParameter(Unlock::class)));
		$qb->executeStatement();
	}

	/**
	 * Newest locks first, paged by id so every page continues an index walk:
	 * the primary key, or `files_lock_user` when filtered by owner.
	 *
	 * @param int $beforeId only locks with a lower id, 0 for the first page
	 * @param ?int $createdBefore only locks created before this unix time
	 *
	 * @return list<FileLock>
	 */
	public function getPage(int $beforeId, int $limit, ?string $userId = null, ?int $createdBefore = null): array {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('id', 'user_id', 'file_id', 'token', 'creation', 'type', 'ttl', 'owner')
			->from(self::TABLE_LOCKS)
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		if ($beforeId > 0) {
			$qb->andWhere($qb->expr()->lt('id', $qb->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
		}
		if ($userId !== null) {
			$qb->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		}
		if ($createdBefore !== null) {
			// shortcut: creation is not indexed, it grows with the id, so the walk only skips the locks newer than the cutoff
			$qb->andWhere($qb->expr()->lt('creation', $qb->createNamedParameter($createdBefore, IQueryBuilder::PARAM_INT)));
		}

		return $this->getLocksFromRequest($qb->executeQuery());
	}
}
