<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\Db\AbsenceMapper;
use OCA\TimeGuardian\Db\EntryMapper;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Headroom;
use OCA\TimeGuardian\Domain\Holidays;
use OCA\TimeGuardian\Domain\Messages;
use OCA\TimeGuardian\Domain\Tz;
use OCP\AppFramework\Utility\ITimeFactory;

/** Headroom of the caller, and the team line for managers. Read only, nothing is stored. */
class HeadroomService {
	private const MAX_PEOPLE = 200;
	private const CHUNK = 20;

	public function __construct(
		private EntryMapper $entries,
		private AbsenceMapper $absences,
		private UserConfService $userConf,
		private ConfigService $config,
		private StatusService $status,
		private AccessService $access,
		private ITimeFactory $time,
	) {
	}

	public function own(string $uid): array {
		$out = $this->models([$uid], Headroom::READ_DAYS)[$uid];
		$lang = $this->userConf->langOf($uid);
		foreach (['recent', 'days'] as $k) {
			foreach ($out[$k] as &$d) {
				if ($d['label'] !== null && ($d['kind'] === 'holiday' || $d['kind'] === 'sunday') && !in_array($d['label'], ['vacation', 'sick', 'trip'], true)) {
					$d['label'] = Messages::holiday((string)$d['label'], $lang);
				}
			}
			unset($d);
		}
		return $out;
	}

	/** everyone the manager may see, without order: the page groups by need and sorts by name */
	public function team(string $chef): array {
		$policy = $this->access->policy();
		$uids = array_values(array_filter($this->access->memberUids(), static fn (string $u): bool => $policy->canView($chef, $u)));
		$truncated = count($uids) > self::MAX_PEOPLE;
		$people = [];
		foreach (array_chunk(array_slice($uids, 0, self::MAX_PEOPLE), self::CHUNK) as $part) {
			foreach ($this->models($part, Headroom::READ_DAYS) as $uid => $m) {
				$people[] = ['uid' => (string)$uid, 'name' => $this->access->displayName((string)$uid)] + Headroom::summary($m);
			}
		}
		return ['truncated' => $truncated, 'people' => $people];
	}

	/** @param list<string> $uids @return array<string,array> */
	private function models(array $uids, int $back): array {
		$tz = $this->config->tz();
		$now = $this->time->getTime();
		$today = Tz::day($now, $tz);
		$from = Dates::add($today, -$back);
		$to = Dates::add($today, Headroom::AHEAD + 7);
		$rows = array_fill_keys($uids, []);
		foreach ($this->entries->findRangeForUsers($uids, $from, $today) as $e) {
			$rows[(string)$e->getUid()][] = ['day' => (string)$e->getDay(), 'startTs' => (int)$e->getStartTs(), 'endTs' => $e->getEndTs(), 'pauseMin' => $e->getPauseMin()];
		}
		$abs = array_fill_keys($uids, []);
		foreach ($this->absences->findOverlapping($uids, $from, $to) as $a) {
			$abs[(string)$a->getUid()][] = ['id' => (int)$a->getId(), 'kind' => (string)$a->getKind(), 'fromDay' => (string)$a->getFromDay(), 'toDay' => (string)$a->getToDay(), 'status' => (string)$a->getStatus(), 'minutes' => $a->getFlexMin()];
		}
		$conf = $this->userConf->getMany($uids);
		$holidays = [];
		$out = [];
		foreach ($uids as $uid) {
			$c = $conf[$uid];
			$land = $c['state'] ?? $this->config->state();
			$holidays[$land] ??= Holidays::inRange($from, $to, $land);
			$st = $this->status->state($uid);
			$out[$uid] = Headroom::model([
				'nowTs' => $now,
				'tz' => $tz,
				'weeklyMin' => $c['weeklyMin'],
				'mask' => $c['daysMask'],
				'entryDay' => $c['entryDay'] ?? null,
				'exitDay' => $c['exitDay'] ?? null,
				'state' => $st['state'],
				'sinceTs' => $st['since'] === null ? null : Dates::parseIso($st['since']),
				'pauseSinceTs' => $st['pauseSince'] === null ? null : Dates::parseIso($st['pauseSince']),
				'entries' => $rows[$uid],
				'holidays' => $holidays[$land],
				'absences' => $abs[$uid],
			]);
		}
		return $out;
	}
}
