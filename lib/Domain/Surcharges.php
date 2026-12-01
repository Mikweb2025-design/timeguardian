<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Hours that qualify for tax free surcharges for Sunday, holiday and night work (§ 3b EStG), and the wage type rows
 * of the payroll export (DATEV style: personnel number, wage type, hours, days). No I/O.
 *
 *  night25    20:00-06:00 (25 %)
 *  night40    00:00-04:00 when the work began before midnight (40 %)
 *  sunday     Sunday 00:00-24:00, and 00:00-04:00 of the next day when the work began on Sunday (50 %)
 *  holiday125 public holidays of the federal state and 31.12. from 14:00 (125 %)
 *  holiday150 24.12. from 14:00, 25.12., 26.12. and 1.5. (150 %)
 *
 * A Sunday that is a holiday only counts as holiday. Night minutes add to Sunday/holiday minutes, as § 3b allows.
 * The break of an entry is taken off proportionally, because its position inside the entry is not recorded.
 */
final class Surcharges {
	public const KEYS = ['night25', 'night40', 'sunday', 'holiday125', 'holiday150'];
	public const WAGE_KEYS = ['work', 'overtime', 'night25', 'night40', 'sunday', 'holiday125', 'holiday150', 'vacation', 'sick'];
	public const DEFAULT_WAGE_TYPES = ['work' => '100', 'overtime' => '200', 'night25' => '310', 'night40' => '311', 'sunday' => '320',
		'holiday125' => '330', 'holiday150' => '331', 'vacation' => '400', 'sick' => '410'];
	public const DATEV_HEAD = ['Personalnummer', 'Name', 'Lohnart', 'Bezeichnung', 'Stunden', 'Tage', 'Abrechnungsmonat'];

	/** @return array<string,int> zero minutes for every key */
	public static function zero(): array {
		return array_fill_keys(self::KEYS, 0);
	}

	private static function holidayRate(string $day, int $minOfDay, array $hol): int {
		$md = substr($day, 5);
		if (in_array($md, ['12-25', '12-26', '05-01'], true) || ($md === '12-24' && $minOfDay >= 840)) {
			return 150;
		}
		if (isset($hol[$day]) || ($md === '12-31' && $minOfDay >= 840)) {
			return 125;
		}
		return 0;
	}

	/**
	 * Surcharge minutes of one closed entry.
	 * @param array{day:string,startTs:int,endTs:?int,pauseMin:int} $e
	 * @param array<string,string> $hol holidays (day => key) covering the entry's day and the next one
	 * @return array<string,int>
	 */
	public static function entry(array $e, \DateTimeZone $tz, array $hol): array {
		$out = self::zero();
		if (($e['endTs'] ?? null) === null) {
			return $out;
		}
		$day = (string)$e['day'];
		$a = Tz::offsetMin((int)$e['startTs'], $day, $tz);
		$b = Tz::offsetMin((int)$e['endTs'], $day, $tz);
		$gross = $b - $a;
		if ($gross <= 0) {
			return $out;
		}
		$raw = self::zero();
		$cache = [];
		for ($m = $a; $m < $b; $m++) {
			$idx = intdiv($m, 1440);
			$mod = $m % 1440;
			$d = $cache[$idx] ??= Dates::add($day, $idx);
			$carry = $idx >= 1 && $mod < 240;
			if ($mod >= 1200 || $mod < 360) {
				$raw[$carry ? 'night40' : 'night25']++;
			}
			$rate = self::holidayRate($d, $mod, $hol);
			$sunday = Dates::dow($d) === 6;
			if ($carry) {
				$prev = $cache[$idx - 1] ??= Dates::add($day, $idx - 1);
				$rate = max($rate, self::holidayRate($prev, 1439, $hol));
				$sunday = $sunday || Dates::dow($prev) === 6;
			}
			if ($rate === 150) {
				$raw['holiday150']++;
			} elseif ($rate === 125) {
				$raw['holiday125']++;
			} elseif ($sunday) {
				$raw['sunday']++;
			}
		}
		$net = max(0, $gross - (int)$e['pauseMin']);
		foreach ($raw as $k => $v) {
			$out[$k] = $net === $gross ? $v : (int)round($v * $net / $gross);
		}
		return $out;
	}

	/** @return array<string,int> sum over entries */
	public static function sum(array $entries, \DateTimeZone $tz, array $hol): array {
		$t = self::zero();
		foreach ($entries as $e) {
			foreach (self::entry($e, $tz, $hol) as $k => $v) {
				$t[$k] += $v;
			}
		}
		return $t;
	}

	/** keeps valid wage type numbers (1-6 digits), the defaults for the rest */
	public static function wageTypes(mixed $in): array {
		$out = self::DEFAULT_WAGE_TYPES;
		if (is_array($in)) {
			foreach (self::WAGE_KEYS as $k) {
				if (isset($in[$k]) && (is_string($in[$k]) || is_int($in[$k])) && preg_match('/^\d{1,6}$/D', (string)$in[$k])) {
					$out[$k] = (string)$in[$k];
				}
			}
		}
		return $out;
	}

	/** hours with two decimals and a decimal comma, as German payroll imports expect */
	public static function hours(int $min): string {
		return number_format($min / 60, 2, ',', '');
	}

	/**
	 * Wage type rows for one person and month; rows with nothing in them are left out.
	 * @param array{payrollNo:string,name:string,netMin:int,overtimeMin:int,vacationDays:int|float,sickDays:int|float,surcharges:array<string,int>} $p
	 * @param array<string,string> $labels wage key => description
	 * @return list<list<string>>
	 */
	public static function datevRows(array $p, array $wageTypes, array $labels, string $ym): array {
		$wt = self::wageTypes($wageTypes);
		$period = substr($ym, 5, 2) . '/' . substr($ym, 0, 4);
		$rows = [];
		$add = static function (string $key, ?int $min, int|float|null $days) use (&$rows, $p, $wt, $labels, $period): void {
			if (($min === null || $min <= 0) && ($days === null || $days <= 0)) {
				return;
			}
			$rows[] = [(string)$p['payrollNo'], (string)$p['name'], $wt[$key], (string)($labels[$key] ?? $key), $min === null ? '' : self::hours($min),
				$days === null ? '' : str_replace('.', ',', (string)$days), $period];
		};
		$add('work', (int)$p['netMin'], null);
		$add('overtime', max(0, (int)$p['overtimeMin']), null);
		foreach (self::KEYS as $k) {
			$add($k, (int)($p['surcharges'][$k] ?? 0), null);
		}
		$add('vacation', null, $p['vacationDays']);
		$add('sick', null, $p['sickDays']);
		return $rows;
	}
}
