<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Annual vacation account (Urlaubskonto). Pure arithmetic, no I/O.
 *
 * - Entitlement: the default of the company is given for a 5-day week and scaled with the person's working days
 *   (3 days a week = 3/5 of it). An individual value set by a manager is taken as it is (already in the person's own
 *   working days). Joining or leaving during the year: 1/12 per full month of employment (§ 5 BUrlG).
 *   Fractions of half a day or more round up to a whole day (§ 5 Abs. 2 BUrlG), smaller ones are dropped.
 * - Days: approved and requested vacation absences, counted on the person's working days that are no public holiday.
 * - Carry-over: what is left at the end of a year moves to the next year and expires on a configurable day
 *   (default 31 March). Vacation taken up to that day uses the carry-over first.
 */
final class Vacation {
	public const DEFAULT_DAYS = 30;
	public const DEFAULT_EXPIRY = '03-31';
	public const MAX_DAYS = 100;
	/** how many years back the carry-over chain is followed */
	public const MAX_YEARS_BACK = 6;

	/** BUrlG rounding: half a day or more rounds up, less is dropped */
	public static function round(float $days): int {
		$f = floor($days + 1e-9);
		return (int)($days - $f >= 0.5 - 1e-9 ? $f + 1 : $f);
	}

	/** full calendar months of employment in $year (0..12) */
	public static function months(int $year, ?string $joinDay, ?string $exitDay): int {
		$n = 0;
		for ($m = 1; $m <= 12; $m++) {
			[$first, $last] = Dates::monthRange(sprintf('%04d-%02d', $year, $m));
			if (($joinDay === null || $joinDay <= $first) && ($exitDay === null || $exitDay >= $last)) {
				$n++;
			}
		}
		return $n;
	}

	/**
	 * @return array{days:int,fullYear:int,months:int,basis:string}
	 */
	public static function entitlement(int $year, int $baseDays, ?int $override, int $mask, ?string $joinDay, ?string $exitDay): array {
		$full = $override !== null ? (float)$override : $baseDays * Balance::workdays($mask) / 5;
		$months = self::months($year, $joinDay, $exitDay);
		return [
			'days' => self::round($full * $months / 12),
			'fullYear' => self::round($full),
			'months' => $months,
			'basis' => $override !== null ? 'person' : 'default',
		];
	}

	/** day of the year on which the carry-over expires, null = never ('MM-DD' or '') */
	public static function expiryDay(int $year, string $md): ?string {
		if ($md === '') {
			return null;
		}
		if ($md === '02-29') {
			return Dates::monthRange(sprintf('%04d-02', $year))[1];
		}
		$d = sprintf('%04d', $year) . '-' . $md;
		return Dates::validDay($d) ? $d : sprintf('%04d', $year) . '-' . self::DEFAULT_EXPIRY;
	}

	public static function validExpiry(mixed $md): bool {
		return is_string($md) && ($md === '' || (preg_match('/^\d{2}-\d{2}$/D', $md) === 1 && ($md === '02-29' || Dates::validDay('2001-' . $md))));
	}

	/** working days of the person in [from, to]: days in the mask that are no public holiday */
	public static function workingDays(string $from, string $to, int $mask, array $holidays): int {
		if ($to < $from) {
			return 0;
		}
		$n = 0;
		for ($d = $from; $d <= $to; $d = Dates::add($d, 1)) {
			if ((($mask >> Dates::dow($d)) & 1) && !isset($holidays[$d])) {
				$n++;
			}
		}
		return $n;
	}

	/**
	 * Vacation days of one year.
	 * @param list<array{fromDay:string,toDay:string,status:string}> $absences vacation absences of the person
	 * @param array<string,string> $holidays public holidays covering the year
	 * @return array{taken:int,planned:int,pending:int,byExpiry:int}
	 *   taken = approved up to today, planned = approved after today, pending = requested, byExpiry = approved on or before $expiryDay
	 */
	public static function usage(int $year, array $absences, int $mask, array $holidays, string $today, ?string $expiryDay): array {
		$y1 = sprintf('%04d-01-01', $year);
		$y2 = sprintf('%04d-12-31', $year);
		$u = ['taken' => 0, 'planned' => 0, 'pending' => 0, 'byExpiry' => 0];
		foreach ($absences as $a) {
			$st = (string)($a['status'] ?? '');
			if ($st !== 'approved' && $st !== 'pending') {
				continue;
			}
			$from = max($y1, (string)$a['fromDay']);
			$to = min($y2, (string)$a['toDay']);
			if ($to < $from) {
				continue;
			}
			if ($st === 'pending') {
				$u['pending'] += self::workingDays($from, $to, $mask, $holidays);
				continue;
			}
			$u['taken'] += self::workingDays($from, min($to, $today), $mask, $holidays);
			$u['planned'] += self::workingDays(max($from, Dates::add($today, 1)), $to, $mask, $holidays);
			if ($expiryDay !== null) {
				$u['byExpiry'] += self::workingDays($from, min($to, $expiryDay), $mask, $holidays);
			}
		}
		return $u;
	}

	/**
	 * Account of one year as seen on $today.
	 * @param array{taken:int,planned:int,pending:int,byExpiry:int} $usage
	 */
	public static function account(int $year, int $entitlement, int $carry, array $usage, string $today, ?string $expiryDay): array {
		$approved = $usage['taken'] + $usage['planned'];
		$carryUsed = $expiryDay === null ? min($carry, $approved) : min($carry, $usage['byExpiry']);
		$expired = ($expiryDay !== null && $today > $expiryDay) ? $carry - $carryUsed : 0;
		$remaining = $entitlement + $carry - $expired - $approved;
		return [
			'year' => $year,
			'entitlement' => $entitlement,
			'carry' => $carry,
			'carryUsed' => $carryUsed,
			'carryExpired' => $expired,
			'carryExpires' => $expiryDay,
			'carryAtRisk' => ($expiryDay !== null && $today <= $expiryDay) ? max(0, $carry - $carryUsed) : 0,
			'taken' => $usage['taken'],
			'planned' => $usage['planned'],
			'approved' => $approved,
			'pending' => $usage['pending'],
			'remaining' => $remaining,
			'remainingAfterPending' => $remaining - $usage['pending'],
		];
	}

	/**
	 * Follows the carry-over from $years[0] to the last year and returns the account of every year.
	 * @param array<int,array{entitlement:int,carryOverride:?int}> $years ascending, consecutive
	 * @param list<array{fromDay:string,toDay:string,status:string}> $absences vacation absences
	 * @param array<string,string> $holidays covering all years
	 * @return array<int,array> year => account
	 */
	public static function ledger(array $years, array $absences, int $mask, array $holidays, string $today, string $expiryMd): array {
		ksort($years);
		$out = [];
		$carry = 0;
		foreach ($years as $y => $cfg) {
			if ($cfg['carryOverride'] !== null) {
				$carry = max(0, (int)$cfg['carryOverride']);
			}
			$exp = self::expiryDay($y, $expiryMd);
			$usage = self::usage($y, $absences, $mask, $holidays, $today, $exp);
			$out[$y] = self::account($y, $cfg['entitlement'], $carry, $usage, $today, $exp);
			// what is left at the end of this year (all expiries of the year applied) moves on
			$end = self::account($y, $cfg['entitlement'], $carry, self::usage($y, $absences, $mask, $holidays, sprintf('%04d-12-31', $y), $exp), sprintf('%04d-12-31', $y), $exp);
			$carry = max(0, $end['remaining']);
		}
		return $out;
	}

	/** working days a request would use (for the warning before it is sent) */
	public static function requestDays(string $from, string $to, int $mask, array $holidays): int {
		return self::workingDays($from, $to, $mask, $holidays);
	}

	/** does a request of $days exceed what is left (remaining minus other pending requests)? */
	public static function exceeds(array $account, int $days): bool {
		return $days > $account['remainingAfterPending'];
	}
}
