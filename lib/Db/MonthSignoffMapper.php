<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<MonthSignoff> */
class MonthSignoffMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'tg_signoff', MonthSignoff::class);
	}

	public function findOne(string $uid, string $ym): ?MonthSignoff {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('ym', $qb->createNamedParameter($ym)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * @param list<string> $uids
	 * @return array<string,MonthSignoff> uid => row
	 */
	public function findForMonth(array $uids, string $ym): array {
		if ($uids === []) {
			return [];
		}
		$out = [];
		foreach (array_chunk($uids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from($this->getTableName())
				->where($qb->expr()->in('uid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
				->andWhere($qb->expr()->eq('ym', $qb->createNamedParameter($ym)));
			foreach ($this->findEntities($qb) as $r) {
				$out[$r->getUid()] = $r;
			}
		}
		return $out;
	}

	/** @return list<string> approved (locked) months of the user between two months */
	public function lockedMonths(string $uid, string $fromYm, string $toYm): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('ym')->from($this->getTableName())
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->gte('ym', $qb->createNamedParameter($fromYm)))
			->andWhere($qb->expr()->lte('ym', $qb->createNamedParameter($toYm)))
			->andWhere($qb->expr()->isNotNull('approved_at'));
		$res = $qb->executeQuery();
		$out = [];
		while (($v = $res->fetchOne()) !== false) {
			$out[] = (string)$v;
		}
		$res->closeCursor();
		return $out;
	}

	/** @return list<MonthSignoff> */
	public function findAllOfUser(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
			->orderBy('ym', 'ASC');
		return array_values($this->findEntities($qb));
	}

	public function deleteByUid(string $uid): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)));
		return $qb->executeStatement();
	}

	public function deleteOlderThan(string $ym): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())->where($qb->expr()->lt('ym', $qb->createNamedParameter($ym)));
		return $qb->executeStatement();
	}
}
