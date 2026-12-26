<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\Db\EntryMapper;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\LifeClock;
use OCA\TimeGuardian\Domain\Tz;
use OCP\AppFramework\Utility\ITimeFactory;

/** Life clock of the caller: own bookings of the last year. Read only. */
class LifeClockService {
	public function __construct(
		private EntryMapper $entries,
		private ConfigService $config,
		private ITimeFactory $time,
	) {
	}

	public function days(string $uid): array {
		$tz = $this->config->tz();
		$today = Tz::day($this->time->getTime(), $tz);
		$from = Dates::add($today, -LifeClock::DAYS);
		$rows = [];
		foreach ($this->entries->findRange($uid, $from, Dates::add($today, -1)) as $e) {
			$day = (string)$e->getDay();
			$rows[] = [
				'day' => $day,
				// wall clock, so that 17:00 stays 17:00 on the days the clocks change
				'startMin' => self::wallMin((int)$e->getStartTs(), $day, $tz),
				'endMin' => $e->getEndTs() === null ? null : self::wallMin((int)$e->getEndTs(), $day, $tz),
			];
		}
		return ['today' => $today, 'from' => $from] + LifeClock::days($rows, $today);
	}

	private static function wallMin(int $ts, string $day, \DateTimeZone $tz): int {
		$local = Tz::day($ts, $tz);
		$days = (int)(new \DateTimeImmutable($day))->diff(new \DateTimeImmutable($local))->format('%r%a');
		[$h, $m] = explode(':', Tz::hm($ts, $tz));
		return max(0, $days * 1440 + (int)$h * 60 + (int)$m);
	}
}
