<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Time account forecast: where the balance will be at the end of the month
 * or the year if the coming working days are worked as planned - and what a
 * daily plus or minus (what-if: leave 30 minutes earlier every day) does.
 *
 * Pure and deterministic. Starts the day after the account's last booked day
 * ("today" is still open) and walks up to the horizon end. On each remaining
 * day the target comes from Balance::target (holidays and the day mask
 * included), an approved credit absence (vacation, sick, trip) credits the
 * target, an approved flex day does not, and the what-if delta is applied to
 * every day that is actually worked. A running day is not guessed: the
 * account ends yesterday, so today counts as a normal remaining day.
 */
final class Forecast {
	/** Largest what-if step accepted, in minutes per day. */
	public const MAX_DELTA = 240;
	/** Scenario buttons shown next to the chart. */
	public const SCENARIO_DELTAS = [-60, -30, 0, 30, 60];

	/**
	 * @param array<string,string> $holidays day => holiday key
	 * @param list<array{id:int,kind:string,fromDay:string,toDay:string}> $absences approved absences
	 * @return array{from:string,to:string,startBalanceMin:int,dailyDeltaMin:int,endBalanceMin:int,changeMin:int,workDays:int,targetMin:int,creditMin:int,zeroDeltaPerDayMin:?int,points:list<array{day:string,balanceMin:int}>,scenarios:list<array{dailyDeltaMin:int,endBalanceMin:int}>}
	 */
	public static function project(
		string $from,
		string $to,
		int $balanceMin,
		int $weeklyMin,
		int $mask,
		array $holidays,
		array $absences,
		int $dailyDeltaMin = 0
	): array {
		$dailyDeltaMin = max(-self::MAX_DELTA, min(self::MAX_DELTA, $dailyDeltaMin));
		$base = ['from' => $from, 'to' => $to, 'startBalanceMin' => $balanceMin];
		if ($to < $from) {
			return $base + [
				'dailyDeltaMin' => $dailyDeltaMin,
				'endBalanceMin' => $balanceMin,
				'changeMin' => 0,
				'workDays' => 0,
				'targetMin' => 0,
				'creditMin' => 0,
				'zeroDeltaPerDayMin' => null,
				'points' => [],
				'scenarios' => [],
			];
		}

		$credit = 0;
		$workDays = 0;
		$targetMin = 0;
		$points = [];
		$walk = self::walk($from, $to, $balanceMin, $weeklyMin, $mask, $holidays, $absences, $dailyDeltaMin, $credit, $workDays, $targetMin, $points);

		$scenarios = [];
		foreach (self::SCENARIO_DELTAS as $delta) {
			$c = 0;
			$w = 0;
			$t = 0;
			$p = [];
			$scenarios[] = ['dailyDeltaMin' => $delta, 'endBalanceMin' => self::walk($from, $to, $balanceMin, $weeklyMin, $mask, $holidays, $absences, $delta, $c, $w, $t, $p)];
		}

		return $base + [
			'dailyDeltaMin' => $dailyDeltaMin,
			'endBalanceMin' => $walk,
			'changeMin' => $walk - $balanceMin,
			'workDays' => $workDays,
			'targetMin' => $targetMin,
			'creditMin' => $credit,
			'zeroDeltaPerDayMin' => $workDays > 0 ? (int)round(-$balanceMin / $workDays) : null,
			'points' => $points,
			'scenarios' => $scenarios,
		];
	}

	/**
	 * Simulates the range and returns the end balance. Fills the counters and
	 * the weekly points of this run by reference.
	 *
	 * @param array<string,string> $holidays
	 * @param list<array{id:int,kind:string,fromDay:string,toDay:string}> $absences
	 * @param list<array{day:string,balanceMin:int}> $points
	 */
	private static function walk(
		string $from,
		string $to,
		int $balanceMin,
		int $weeklyMin,
		int $mask,
		array $holidays,
		array $absences,
		int $delta,
		int &$creditMin,
		int &$workDays,
		int &$targetMin,
		array &$points
	): int {
		$expanded = Balance::expandAbsences($absences, $from, $to);
		$balance = $balanceMin;
		$day = $from;
		while ($day <= $to) {
			$soll = Balance::target($day, $weeklyMin, $mask, $holidays);
			$absence = $expanded[$day] ?? null;
			if ($soll > 0) {
				$targetMin += $soll;
			}
			if ($soll > 0 && $absence !== null && in_array($absence['kind'], Balance::CREDIT_KINDS, true)) {
				// approved vacation, sick leave or business trip: the target counts as fulfilled
				$creditMin += $soll;
			} elseif ($soll > 0 && isset($absence['minutes'])) {
				// flex time of a few hours: a working day that ends short by that much
				$workDays++;
				$balance += $delta - min($absence['minutes'], $soll);
			} elseif ($absence !== null) {
				// approved flex time: the target stays open, nobody works and the balance drops
				$balance -= $soll;
			} elseif ($soll > 0) {
				// a normal remaining working day: working the target nets zero, the what-if delta counts
				$workDays++;
				$balance += $delta;
			}
			if ($day === $from || Dates::dow($day) === 6 || $day === $to) {
				$points[] = ['day' => $day, 'balanceMin' => $balance];
			}
			$day = Dates::add($day, 1);
		}
		return $balance;
	}
}
