<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\Db\AbsenceMapper;
use OCA\TimeGuardian\Db\VacYear;
use OCA\TimeGuardian\Db\VacYearMapper;
use OCA\TimeGuardian\Domain\Balance;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Holidays;
use OCA\TimeGuardian\Domain\TgException;
use OCA\TimeGuardian\Domain\Tz;
use OCA\TimeGuardian\Domain\Vacation;
use OCP\AppFramework\Utility\ITimeFactory;

/** Annual vacation account of a person (see Domain\Vacation for the rules). */
class VacationService {
	public function __construct(
		private AbsenceMapper $absences,
		private VacYearMapper $years,
		private UserConfService $userConf,
		private ConfigService $config,
		private AuditService $audit,
		private ITimeFactory $time,
	) {
	}

	private function today(): string {
		return Tz::day($this->time->getTime(), $this->config->tz());
	}

	/** @return list<array{fromDay:string,toDay:string,status:string}> */
	private function vacations(string $uid): array {
		$out = [];
		foreach ($this->absences->findAllOfUser($uid) as $a) {
			if ($a->getKind() === 'vacation') {
				$out[] = ['fromDay' => $a->getFromDay(), 'toDay' => $a->getToDay(), 'status' => $a->getStatus()];
			}
		}
		return $out;
	}

	/**
	 * Account of $year (default: the current year) with the carry-over chain of the years before.
	 */
	public function account(string $uid, ?int $year = null): array {
		$today = $this->today();
		$year ??= (int)substr($today, 0, 4);
		if ($year < 2000 || $year > 2100) {
			throw new TgException('validation', ['year']);
		}
		$conf = $this->userConf->get($uid);
		$vac = $this->vacations($uid);
		$first = $year;
		foreach ($vac as $a) {
			$first = min($first, (int)substr($a['fromDay'], 0, 4));
		}
		if ($conf['entryDay'] !== null) {
			$first = max($first, (int)substr($conf['entryDay'], 0, 4));
		}
		$first = max($first, $year - Vacation::MAX_YEARS_BACK);
		$first = min($first, $year);
		$overrides = $this->years->findOfUser($uid);
		$cfg = [];
		$ent = [];
		for ($y = $first; $y <= $year; $y++) {
			$e = Vacation::entitlement($y, $this->config->vacationDays(), $conf['vacDays'], $conf['daysMask'], $conf['entryDay'], $conf['exitDay']);
			$ent[$y] = $e;
			$cfg[$y] = ['entitlement' => $e['days'], 'carryOverride' => isset($overrides[$y]) ? $overrides[$y]->getCarry() : null];
		}
		$state = $this->userConf->stateOf($uid);
		$hol = Holidays::inRange(sprintf('%04d-01-01', $first), sprintf('%04d-12-31', $year), $state);
		$ledger = Vacation::ledger($cfg, $vac, $conf['daysMask'], $hol, $today, $this->config->vacationExpiry());
		$acc = $ledger[$year];
		$defaultFullYear = Vacation::entitlement($year, $this->config->vacationDays(), null, $conf['daysMask'], $conf['entryDay'], $conf['exitDay'])['fullYear'];
		return $acc + [
			'uid' => $uid,
			'fullYear' => $ent[$year]['fullYear'],
			'months' => $ent[$year]['months'],
			'basis' => $ent[$year]['basis'],
			'carryManual' => isset($overrides[$year]) && $overrides[$year]->getCarry() !== null,
			'defaultDays' => $this->config->vacationDays(),
			'defaultFullYear' => $defaultFullYear,
			'workdays' => Balance::workdays($conf['daysMask']),
			'expiry' => $this->config->vacationExpiry(),
			'daysMask' => $conf['daysMask'],
			'state' => $state,
			'holidays' => array_keys(Holidays::inRange(sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year + 1), $state)),
			'entryDay' => $conf['entryDay'],
			'exitDay' => $conf['exitDay'],
		];
	}

	/**
	 * Does a vacation request exceed what is left? Checked per calendar year it touches.
	 * @return array{exceeds:bool,days:int,left:int,year:int}|null null when nothing is exceeded
	 */
	public function check(string $uid, string $fromDay, string $toDay): ?array {
		$conf = $this->userConf->get($uid);
		$state = $this->userConf->stateOf($uid);
		for ($y = (int)substr($fromDay, 0, 4); $y <= (int)substr($toDay, 0, 4); $y++) {
			$f = max($fromDay, sprintf('%04d-01-01', $y));
			$t = min($toDay, sprintf('%04d-12-31', $y));
			$days = Vacation::requestDays($f, $t, $conf['daysMask'], Holidays::inRange($f, $t, $state));
			$acc = $this->account($uid, $y);
			if (Vacation::exceeds($acc, $days)) {
				return ['exceeds' => true, 'days' => $days, 'left' => $acc['remainingAfterPending'], 'year' => $y];
			}
		}
		return null;
	}

	/** manager corrects the carry-over of a year (null = computed again) */
	public function setCarry(string $actor, string $uid, mixed $year, mixed $carry): array {
		if (is_string($year) && ctype_digit($year)) {
			$year = (int)$year;
		}
		if (!is_int($year) || $year < 2000 || $year > 2100) {
			throw new TgException('validation', ['year']);
		}
		if (is_string($carry) && ctype_digit($carry)) {
			$carry = (int)$carry;
		}
		if ($carry === '') {
			$carry = null;
		}
		if ($carry !== null && (!is_int($carry) || $carry < 0 || $carry > Vacation::MAX_DAYS)) {
			throw new TgException('validation', ['carry']);
		}
		$rows = $this->years->findOfUser($uid);
		$before = isset($rows[$year]) ? $rows[$year]->getCarry() : null;
		$r = $rows[$year] ?? null;
		if ($r === null) {
			$r = new VacYear();
			$r->setUid($uid);
			$r->setYear($year);
			$r->setCarry($carry);
			$r->setUpdatedBy($actor);
			$r->setUpdatedAt($this->time->getTime());
			$this->years->insert($r);
		} else {
			$r->setCarry($carry);
			$r->setUpdatedBy($actor);
			$r->setUpdatedAt($this->time->getTime());
			$this->years->update($r);
		}
		$this->audit->log($actor, $uid, 'vacation.carry', 'vacation', $year, ['year' => $year, 'carry' => $before], ['year' => $year, 'carry' => $carry]);
		return $this->account($uid, $year);
	}

	/** compact numbers for lists (team overview, payroll export) */
	public function summary(string $uid, ?int $year = null): array {
		$a = $this->account($uid, $year);
		return ['year' => $a['year'], 'entitlement' => $a['entitlement'], 'carry' => $a['carry'], 'carryExpired' => $a['carryExpired'], 'taken' => $a['taken'],
			'planned' => $a['planned'], 'pending' => $a['pending'], 'remaining' => $a['remaining']];
	}

	public function yearOf(string $day): int {
		return Dates::validDay($day) ? (int)substr($day, 0, 4) : (int)substr($this->today(), 0, 4);
	}
}
