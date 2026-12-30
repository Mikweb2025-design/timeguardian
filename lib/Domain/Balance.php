<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Time account: target per day from weekly minutes and working days, public holidays, absences, running balance.
 *
 * - target of a day = weekly minutes / number of working days, 0 on public holidays and on days outside the mask
 * - approved vacation, sick leave and business trips credit the target of the day (counts as fulfilled)
 * - approved flex time does NOT credit: the target stays open, so the balance drops (that is the point of flex time)
 * - flex time of a few hours changes nothing by itself: the person books what they really worked, so the missing hours
 *   lower the balance on their own (deducting the approved hours as well would count them twice)
 * - balance = sum(net + credit - target) over the completed days
 */
final class Balance {
	/** absence kinds that count as target fulfilled */
	public const CREDIT_KINDS = ['vacation', 'sick', 'trip'];

	public static function workdays(int $mask): int {
		$n = 0;
		for ($i = 0; $i < 7; $i++) {
			if (($mask >> $i) & 1) {
				$n++;
			}
		}
		return $n;
	}

	/** @param array<string,string> $holidays day => key */
	public static function target(string $day, int $weeklyMin, int $mask, array $holidays): int {
		$n = self::workdays($mask);
		if ($n === 0 || !(($mask >> Dates::dow($day)) & 1) || isset($holidays[$day])) {
			return 0;
		}
		return (int)round($weeklyMin / $n);
	}

	/**
	 * Expands approved absences to days. Credit kinds win over flex when ranges overlap.
	 * @param list<array{id:int,kind:string,fromDay:string,toDay:string,minutes?:?int}> $absences approved ones
	 * @return array<string,array{kind:string,id:int,minutes?:int}> minutes only for flex time of a few hours
	 */
	public static function expandAbsences(array $absences, string $from, string $to): array {
		$out = [];
		foreach ($absences as $a) {
			$s = max($from, $a['fromDay']);
			$e = min($to, $a['toDay']);
			for ($d = $s; $d <= $e; $d = Dates::add($d, 1)) {
				$cur = $out[$d] ?? null;
				if ($cur === null || (!in_array($cur['kind'], self::CREDIT_KINDS, true) && in_array($a['kind'], self::CREDIT_KINDS, true))) {
					$out[$d] = ['kind' => $a['kind'], 'id' => (int)$a['id']] + (isset($a['minutes']) ? ['minutes' => (int)$a['minutes']] : []);
				}
			}
		}
		return $out;
	}

	/**
	 * What approved flex time takes from the time account: the open targets of the days, or just the hours asked for.
	 * 0 = there is nothing to take off, every day is a public holiday or not a working day of this person.
	 * @param array<string,string> $holidays
	 */
	public static function flexCost(string $from, string $to, ?int $minutes, int $weeklyMin, int $mask, array $holidays): int {
		$sum = 0;
		for ($d = $from; $d <= $to; $d = Dates::add($d, 1)) {
			$sum += self::target($d, $weeklyMin, $mask, $holidays);
		}
		return $minutes === null ? $sum : min($minutes, $sum);
	}

	/**
	 * What flex time really took from the account on a finished day: the part of the target that stayed open, at most the
	 * hours asked for. 0 = the whole target was booked anyway. null = no flex time or no target on this day.
	 */
	public static function flexTaken(?array $absence, int $soll, int $net): ?int {
		if (($absence['kind'] ?? null) !== 'flex' || $soll === 0) {
			return null;
		}
		return min($absence['minutes'] ?? $soll, max(0, $soll - $net));
	}

	/**
	 * One day of the account.
	 * @return array{sollMin:int,netMin:int,creditMin:int,deltaMin:int}
	 */
	public static function day(string $day, int $weeklyMin, int $mask, array $holidays, ?array $absence, int $net): array {
		$soll = self::target($day, $weeklyMin, $mask, $holidays);
		$credit = ($absence !== null && in_array($absence['kind'], self::CREDIT_KINDS, true)) ? $soll : 0;
		return ['sollMin' => $soll, 'netMin' => $net, 'creditMin' => $credit, 'deltaMin' => $net + $credit - $soll];
	}

	/**
	 * Running balance over completed days since..through with a per-month history (last 12 months, oldest first).
	 *
	 * Overtime split: when $split is on, each month's positive delta is split: $accountPct percent go to the
	 * Ausgleichskonto (time-off account), the rest is payout. A negative month reduces the Ausgleichskonto in full;
	 * the payout is never negative. The total balance (balanceMin) always equals account + payout.
	 * The split is applied to the whole history since $since, not just the displayed last 12 months.
	 *
	 * Openings: overtime carried into a year by a manager. On that day (always a 1 January) the balance starts again
	 * from the given minutes, whatever was counted before; the history before it stays. With the split on, the whole
	 * opening is on the Ausgleichskonto and the payout total starts at 0. An opening after $through counts already
	 * (on 1 January the account ends on 31 December), so pass only openings that are in force.
	 *
	 * @param array<string,int> $netByDay
	 * @param list<array{id:int,kind:string,fromDay:string,toDay:string}> $absences approved
	 * @param array<string,int> $openings day => minutes
	 * @return array{balanceMin:int,asOf:string,since:string,carry:?array{year:int,day:string,minutes:int},history:list<array>,split:array{enabled:bool,accountPct:int,accountBalanceMin:int,payoutTotalMin:int}}
	 */
	public static function account(string $since, string $through, int $weeklyMin, int $mask, string $state, array $netByDay, array $absences, bool $split = false, int $accountPct = 25, array $openings = []): array {
		ksort($openings);
		$last = array_key_last($openings);
		$carry = $last === null ? null : ['year' => (int)substr($last, 0, 4), 'day' => $last, 'minutes' => $openings[$last]];
		if ($through < $since) {
			$open = $carry['minutes'] ?? 0;
			return ['balanceMin' => $open, 'asOf' => max($through, $last ?? $through), 'since' => $since, 'carry' => $carry, 'history' => [], 'split' => ['enabled' => $split, 'accountPct' => $accountPct, 'accountBalanceMin' => $open, 'payoutTotalMin' => 0]];
		}
		$hol = Holidays::inRange($since, $through, $state);
		$abs = self::expandAbsences($absences, $since, $through);
		$months = [];
		$bal = 0;
		// openings per month; those before the first day are in force from the start
		$openByMonth = [];
		foreach ($openings as $day => $min) {
			if ($day <= $through) {
				$openByMonth[substr(max($day, $since), 0, 7)] = $min;
			}
		}
		for ($d = $since; $d <= $through; $d = Dates::add($d, 1)) {
			$x = self::day($d, $weeklyMin, $mask, $hol, $abs[$d] ?? null, $netByDay[$d] ?? 0);
			$ym = substr($d, 0, 7);
			if (!isset($months[$ym])) {
				$months[$ym] = ['ym' => $ym, 'sollMin' => 0, 'istMin' => 0, 'creditMin' => 0, 'deltaMin' => 0, 'balanceMin' => 0];
				if (isset($openByMonth[$ym])) {
					$bal = $openByMonth[$ym];
					$months[$ym]['carryMin'] = $bal;
				}
			}
			$bal += $x['deltaMin'];
			$months[$ym]['sollMin'] += $x['sollMin'];
			$months[$ym]['istMin'] += $x['netMin'];
			$months[$ym]['creditMin'] += $x['creditMin'];
			$months[$ym]['deltaMin'] += $x['deltaMin'];
			$months[$ym]['balanceMin'] = $bal;
			$taken = self::flexTaken($abs[$d] ?? null, $x['sollMin'], $x['netMin']);
			if ($taken !== null) {
				$months[$ym]['flexMin'] = ($months[$ym]['flexMin'] ?? 0) + $taken; // already part of deltaMin
			}
		}
		$acc = 0;
		$payout = 0;
		if ($split) {
			$pct = max(0, min(100, $accountPct));
			foreach ($months as &$m) {
				if (isset($m['carryMin'])) {
					$acc = $m['carryMin'];
					$payout = 0;
				}
				if ($m['deltaMin'] > 0) {
					$accPart = (int)round($m['deltaMin'] * $pct / 100);
					$payoutPart = $m['deltaMin'] - $accPart;
				} else {
					$accPart = $m['deltaMin'];
					$payoutPart = 0;
				}
				$acc += $accPart;
				$payout += $payoutPart;
				$m['accountMin'] = $accPart;
				$m['payoutMin'] = $payoutPart;
				$m['accountBalanceMin'] = $acc;
				$m['payoutTotalMin'] = $payout;
			}
			unset($m);
		} else {
			$acc = $bal;
		}
		$asOf = $through;
		if ($carry !== null && $carry['day'] > $through) {
			$bal = $acc = $carry['minutes'];
			$payout = 0;
			$asOf = $carry['day'];
		}
		$out = ['balanceMin' => $bal, 'asOf' => $asOf, 'since' => $since, 'carry' => $carry, 'history' => array_slice(array_values($months), -12)];
		$out['split'] = ['enabled' => $split, 'accountPct' => $split ? max(0, min(100, $accountPct)) : $accountPct, 'accountBalanceMin' => $acc, 'payoutTotalMin' => $payout];
		return $out;
	}
}
