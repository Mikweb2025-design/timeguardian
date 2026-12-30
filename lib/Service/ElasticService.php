<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\Db\AbsenceMapper;
use OCA\TimeGuardian\Db\EntryMapper;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Elastic;
use OCA\TimeGuardian\Domain\Holidays;
use OCA\TimeGuardian\Domain\Messages;
use OCA\TimeGuardian\Domain\PunchMachine;
use OCA\TimeGuardian\Domain\TgException;
use OCA\TimeGuardian\Domain\Tz;
use OCP\AppFramework\Utility\ITimeFactory;

/** Elastic week of the caller. Read only, nothing about the wishes is stored or sent anywhere. */
class ElasticService {
	public function __construct(
		private EntryMapper $entries,
		private AbsenceMapper $absences,
		private UserConfService $userConf,
		private ConfigService $config,
		private StatusService $status,
		private ReportService $reports,
		private ITimeFactory $time,
	) {
	}

	/** @param mixed $week 0 = this week ... Elastic::MAX_WEEKS; empty = this week, or the next one on a free weekend */
	public function week(string $uid, mixed $week = null): array {
		$tz = $this->config->tz();
		$now = $this->time->getTime();
		$today = Tz::day($now, $tz);
		$conf = $this->userConf->get($uid);
		if ($week === null || $week === '') {
			// on Saturday or Sunday with no working day left there is nothing to bend any more
			$week = Dates::dow($today) >= 5 && !($conf['daysMask'] >> Dates::dow($today) & 1) ? 1 : 0;
		}
		if (!is_scalar($week) || !ctype_digit((string)$week) || (int)$week > Elastic::MAX_WEEKS) {
			throw new TgException('validation', ['range']);
		}
		$offset = (int)$week;
		$monday = Dates::add(Dates::monday($today), 7 * $offset);
		$sunday = Dates::add($monday, 6);

		$rows = [];
		foreach ($this->entries->findRange($uid, Dates::add($today, -Elastic::HISTORY_DAYS), $sunday) as $e) {
			$day = (string)$e->getDay();
			$rows[] = [
				'day' => $day,
				'startMin' => Tz::offsetMin((int)$e->getStartTs(), $day, $tz),
				'endMin' => $e->getEndTs() === null ? null : Tz::offsetMin((int)$e->getEndTs(), $day, $tz),
				'pauseMin' => $e->getPauseMin(),
			];
		}
		$abs = [];
		foreach ($this->absences->findOverlapping([$uid], $monday, $sunday) as $a) {
			$abs[] = ['kind' => (string)$a->getKind(), 'fromDay' => (string)$a->getFromDay(), 'toDay' => (string)$a->getToDay(), 'status' => (string)$a->getStatus(), 'minutes' => $a->getFlexMin()];
		}
		$state = $this->status->state($uid);
		$pauseSince = $state['state'] === PunchMachine::ON_PAUSE && $state['pauseSince'] !== null
			? Tz::offsetMin((int)Dates::parseIso($state['pauseSince']), $today, $tz) : null;
		$nowMin = Tz::offsetMin($now, $today, $tz);

		$out = Elastic::week([
			'monday' => $monday,
			'today' => $today,
			'nowMin' => $nowMin,
			'weeklyMin' => $conf['weeklyMin'],
			'mask' => $conf['daysMask'],
			'entryDay' => $conf['entryDay'] ?? null,
			'exitDay' => $conf['exitDay'] ?? null,
			'pauseSinceMin' => $pauseSince,
			'rows' => $rows,
			'holidays' => Holidays::inRange($monday, $sunday, $this->userConf->stateOf($uid)),
			'absences' => $abs,
		]);
		$lang = $this->userConf->langOf($uid);
		foreach ($out['days'] as &$d) {
			if ($d['kind'] === 'holiday') {
				$d['label'] = Messages::holiday((string)$d['label'], $lang);
			}
		}
		unset($d);
		return [
			'week' => $offset,
			'maxWeek' => Elastic::MAX_WEEKS,
			'monday' => $monday,
			'today' => $today,
			'nowMin' => $nowMin,
			'balanceMin' => (int)$this->reports->account($uid)['balanceMin'],
		] + $out;
	}
}
