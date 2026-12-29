<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\Db\VacYear;
use OCA\TimeGuardian\Db\VacYearMapper;
use OCA\TimeGuardian\Domain\TgException;
use OCA\TimeGuardian\Domain\Validator;
use OCP\AppFramework\Utility\ITimeFactory;

/** Overtime a manager carries into a year: the opening balance of the time account on 1 January. */
class OvertimeService {
	public function __construct(
		private VacYearMapper $years,
		private AuditService $audit,
		private ITimeFactory $time,
	) {
	}

	/** @return array<int,int> year => minutes, only the years that were set by hand */
	public function carries(string $uid): array {
		$out = [];
		foreach ($this->years->findOfUser($uid) as $year => $r) {
			if ($r->getOtCarry() !== null) {
				$out[$year] = (int)$r->getOtCarry();
			}
		}
		ksort($out);
		return $out;
	}

	/** @return array<string,int> first day of the year => opening balance, only days up to $ref */
	public function openings(string $uid, string $ref): array {
		$out = [];
		foreach ($this->carries($uid) as $year => $min) {
			$day = sprintf('%04d-01-01', $year);
			if ($day <= $ref) {
				$out[$day] = $min;
			}
		}
		return $out;
	}

	/** @return list<array{year:int,minutes:int}> */
	public function view(string $uid): array {
		$out = [];
		foreach ($this->carries($uid) as $year => $min) {
			$out[] = ['year' => $year, 'minutes' => $min];
		}
		return $out;
	}

	/** manager sets the overtime carried into a year (null = the balance simply runs on) */
	public function setCarry(string $actor, string $uid, mixed $year, mixed $minutes): void {
		if (is_string($year) && ctype_digit($year)) {
			$year = (int)$year;
		}
		if (!is_int($year) || $year < 2000 || $year > 2100) {
			throw new TgException('validation', ['year']);
		}
		if ($minutes === '') {
			$minutes = null;
		}
		if ($minutes !== null) {
			$minutes = Validator::overtimeCarry($minutes);
			if ($minutes === null) {
				throw new TgException('validation', ['otCarry']);
			}
		}
		$r = $this->years->findOfUser($uid)[$year] ?? null;
		$before = $r?->getOtCarry();
		if ($before === $minutes) {
			return;
		}
		$new = $r === null;
		if ($new) {
			$r = new VacYear();
			$r->setUid($uid);
			$r->setYear($year);
		}
		$r->setOtCarry($minutes);
		$r->setUpdatedBy($actor);
		$r->setUpdatedAt($this->time->getTime());
		$new ? $this->years->insert($r) : $this->years->update($r);
		$this->audit->log($actor, $uid, 'overtime.carry', 'overtime', $year, ['year' => $year, 'minutes' => $before], ['year' => $year, 'minutes' => $minutes]);
	}
}
