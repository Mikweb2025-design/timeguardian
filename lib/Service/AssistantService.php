<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\Db\AbsenceMapper;
use OCA\TimeGuardian\Db\CorrectionMapper;
use OCA\TimeGuardian\Db\EntryMapper;
use OCA\TimeGuardian\Domain\Anomalies;
use OCA\TimeGuardian\Domain\Balance;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Holidays;
use OCA\TimeGuardian\Domain\Tz;
use OCP\AppFramework\Utility\ITimeFactory;

/** Smart Fix: suggestions for one person's own bookings (forgotten clock-out, missing break, double scan, missing day). */
class AssistantService {
	/** weeks of history used for the usual start and end times */
	private const HISTORY_DAYS = 56;

	public function __construct(
		private EntryMapper $entries,
		private AbsenceMapper $absences,
		private CorrectionMapper $corrections,
		private UserConfService $userConf,
		private ConfigService $config,
		private ITimeFactory $time,
	) {
	}

	/** @return array{suggestions:list<array>,typical:array{startHM:?string,endHM:?string},asOf:string} */
	public function suggestions(string $uid): array {
		$now = $this->time->getTime();
		$tz = $this->config->tz();
		$today = Tz::day($now, $tz);
		$from = Dates::add($today, -self::HISTORY_DAYS);
		$rows = array_map(fn ($e) => $e->toRow(), $this->entries->findRange($uid, $from, $today));
		$abs = [];
		foreach ($this->absences->findOverlapping([$uid], $from, $today) as $a) {
			if ($a->getFlexMin() === null && in_array($a->getStatus(), ['approved', 'pending'], true)) {
				$abs[] = ['id' => (int)$a->getId(), 'kind' => (string)$a->getKind(), 'fromDay' => (string)$a->getFromDay(), 'toDay' => (string)$a->getToDay()];
			}
		}
		$absByDay = array_map(static fn ($x) => $x['kind'], Balance::expandAbsences($abs, $from, $today));
		$list = Anomalies::detect($rows, [
			'today' => $today,
			'now' => $now,
			'tz' => $tz,
			'conf' => $this->userConf->get($uid),
			'holidays' => Holidays::inRange($from, $today, $this->userConf->stateOf($uid)),
			'absences' => $absByDay,
			'firstDay' => $this->entries->firstDay($uid),
		]);
		// an entry with a correction request waiting for the manager is already being fixed
		$pending = [];
		foreach ($this->corrections->findPending([$uid]) as $c) {
			$pending[(int)$c->getEntryId()] = true;
		}
		$list = array_values(array_filter($list, static fn ($x) => $x['entryId'] === null || !isset($pending[$x['entryId']])));
		$typ = Anomalies::typical($rows, $tz);
		return [
			'suggestions' => $list,
			'typical' => ['startHM' => $typ['startMin'] === null ? null : Dates::hm($typ['startMin']), 'endHM' => $typ['endMin'] === null ? null : Dates::hm($typ['endMin'])],
			'asOf' => Dates::iso($now),
		];
	}
}
