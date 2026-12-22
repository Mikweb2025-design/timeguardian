<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Bridge-day planner: the best use of the remaining vacation days of one calendar year. Pure arithmetic, no I/O.
 *
 * Terms
 * - A break is a run of days off that contains at least one new vacation day. It starts right after the last working
 *   day before it and ends right before the next one, so natural days off (free weekdays, public holidays) count.
 * - It has to be a real bridge: it joins at least two stretches that are free anyway (two weekends, a holiday and a
 *   weekend). Just making one weekend a day longer is never suggested.
 * - Days off that already belong to an existing absence are not counted again.
 *
 * What is optimised
 * Every vacation day frees exactly one working day, wherever it is taken; what differs is how long the breaks get.
 * So a break of L days is worth L minus an ordinary free weekend of this person; in the long style each break costs 3
 * more, so merging pays. Days in preferred months count one and
 * a half times. Days that would expire (carry-over) are used
 * first. Ties: fewer vacation days, then fewer breaks in the brighter half of the year, then the earlier break.
 *
 * How
 * Dynamic programming from the end of the year over (bookable day, days left). It is exact: every combination of breaks
 * that respects the wishes is covered (tests compare it with brute force). One run yields the plan for every number of
 * days, which is what makes the slider in the browser instant.
 */
final class BridgePlan {
	public const STYLES = ['short', 'mixed', 'long'];
	/** more days than this are never planned at once (bounds the work) */
	public const MAX_DAYS = 60;
	public const MAX_GAP = 60;
	/** context before and after the year, so that breaks at New Year are seen in full length */
	private const PAD = 21;
	/** value of using a day that would otherwise expire, in tenths of a day off: always the first priority */
	private const EXPIRY_BONUS = 1000;
	private const UNIT = 100000000;

	/** longest run of free weekdays in an ordinary week (Mon-Fri: 2) */
	public static function weekend(int $mask): int {
		$best = 0;
		$run = 0;
		for ($i = 0; $i < 14; $i++) {
			$run = (($mask >> ($i % 7)) & 1) ? 0 : $run + 1;
			$best = max($best, $run);
		}
		return min(7, $best);
	}

	/**
	 * Length limits of a break relative to the person's own weekend, and the part of it that is worth nothing.
	 * @return array{min:int,max:int,base:int}
	 */
	public static function limits(string $style, int $mask): array {
		$k = self::weekend($mask);
		return match ($style) {
			'short' => ['min' => $k + 2, 'max' => $k + 7, 'base' => $k],
			'long' => ['min' => $k + 7, 'max' => $k + 21, 'base' => $k + 3],
			default => ['min' => $k + 2, 'max' => $k + 14, 'base' => $k],
		};
	}

	/**
	 * The calendar the planner works on.
	 * @param array<string,string> $holidays day => key, covering the year plus three weeks on both sides
	 * @param list<array{kind:string,fromDay:string,toDay:string,status:string}> $absences approved and pending ones
	 * @param string $bookFrom first and $bookTo last day on which new vacation may be taken
	 * @param list<int> $avoidMonths 1..12
	 * @param list<string> $avoidDays
	 * @return array{first:string,days:list<string>,base:list<string>,abs:list<?string>,pending:list<bool>,taken:list<bool>,bookable:list<bool>}
	 */
	public static function calendar(int $year, int $mask, array $holidays, array $absences, string $bookFrom, string $bookTo, array $avoidMonths = [], array $avoidDays = []): array {
		$first = Dates::add(sprintf('%04d-01-01', $year), -self::PAD);
		$days = Dates::range($first, Dates::add(sprintf('%04d-12-31', $year), self::PAD));
		$n = count($days);
		$dow = Dates::dow($first);
		$base = [];
		foreach ($days as $i => $d) {
			$base[] = isset($holidays[$d]) ? 'h' : ((($mask >> (($dow + $i) % 7)) & 1) ? 'w' : 'o');
		}
		$abs = array_fill(0, $n, null);
		$pending = array_fill(0, $n, false);
		foreach ($absences as $a) {
			$from = max(0, Dates::diff($first, $a['fromDay']));
			$to = min($n - 1, Dates::diff($first, $a['toDay']));
			for ($i = $from; $i <= $to; $i++) {
				$abs[$i] = $a['kind'];
				$pending[$i] = $a['status'] === 'pending';
			}
		}
		// days off that already belong to existing vacation or flex time
		$taken = array_map(static fn (?string $k): bool => $k === 'vacation' || $k === 'flex', $abs);
		$free = static fn (int $i): bool => $base[$i] !== 'w' && $abs[$i] === null;
		for ($i = 1; $i < $n; $i++) {
			$taken[$i] = $taken[$i] || ($taken[$i - 1] && $free($i));
		}
		for ($i = $n - 2; $i >= 0; $i--) {
			$taken[$i] = $taken[$i] || ($taken[$i + 1] && $free($i));
		}
		$y1 = sprintf('%04d-01-01', $year);
		$y2 = sprintf('%04d-12-31', $year);
		$noMonth = array_flip($avoidMonths);
		$noDay = array_flip($avoidDays);
		$bookable = [];
		foreach ($days as $i => $d) {
			$bookable[] = $base[$i] === 'w' && $abs[$i] === null && $d >= $y1 && $d <= $y2 && $d >= $bookFrom && $d <= $bookTo
				&& !isset($noMonth[(int)substr($d, 5, 2)]) && !isset($noDay[$d]);
		}
		return ['first' => $first, 'days' => $days, 'base' => $base, 'abs' => $abs, 'pending' => $pending, 'taken' => $taken, 'bookable' => $bookable];
	}

	/**
	 * Value of one break; the plan with the largest sum wins.
	 * @param array<int,mixed> $prefer preferred months as keys (1..12)
	 */
	public static function value(array $cal, int $s, int $e, int $cost, int $baseLen, array $prefer): int {
		$tenths = 10 * ($e - $s + 1 - $baseLen);
		if ($prefer !== []) {
			for ($i = $s; $i <= $e; $i++) {
				$tenths += isset($prefer[(int)substr($cal['days'][$i], 5, 2)]) ? 5 : 0;
			}
		}
		// brightness of the middle of the break, -99 (December) .. -1 (June)
		$light = (int)round(49 * cos(2 * M_PI * (intdiv($s + $e, 2) - self::PAD - 171) / 365)) - 50;
		return $tenths * self::UNIT - $cost * 10000 + $light;
	}

	/** value of the first $u days that would otherwise expire */
	public static function expiryValue(int $u, int $risk): int {
		return self::EXPIRY_BONUS * self::UNIT * min($u, $risk);
	}

	/**
	 * All breaks that respect the wishes, by the bookable day they start on.
	 * @return array{days:list<int>,start:list<int>,cands:list<list<array{s:int,e:int,c:int,v:int,next:int,vac:list<int>}>>}
	 */
	public static function candidates(array $cal, string $style, int $mask, int $gap, array $preferMonths, int $maxCost): array {
		$lim = self::limits($style, $mask);
		$prefer = array_flip($preferMonths);
		$n = count($cal['days']);
		$open = static fn (int $i): bool => $i >= 0 && $i < $n && $cal['base'][$i] !== 'w' && $cal['abs'][$i] === null && !$cal['taken'][$i];
		// distance to days off that are already planned
		$left = [];
		$right = [];
		for ($i = 0, $last = -1000; $i < $n; $i++) {
			$left[$i] = $last;
			$last = $cal['taken'][$i] ? $i : $last;
		}
		for ($i = $n - 1, $last = $n + 1000; $i >= 0; $i--) {
			$right[$i] = $last;
			$last = $cal['taken'][$i] ? $i : $last;
		}
		$days = [];
		$start = [];
		foreach ($cal['bookable'] as $i => $ok) {
			if ($ok) {
				$s = $i;
				while ($open($s - 1)) {
					$s--;
				}
				$days[] = $i;
				$start[] = $s;
			}
		}
		$p = count($days);
		$cands = [];
		foreach ($days as $q => $i0) {
			$list = [];
			$s = $start[$q];
			if ($s - $left[$s] - 1 >= $gap) {
				$vac = [];
				$next = $q + 1;
				$inner = 0; // free stretches between vacation days
				for ($i = $i0; $i < $n && $i - $s < $lim['max'] && count($vac) < $maxCost; $i++) {
					if ($cal['base'][$i] !== 'w' && $open($i)) {
						continue;
					}
					if (!$cal['bookable'][$i]) {
						break;
					}
					$inner += $vac !== [] && $i - end($vac) > 1 ? 1 : 0;
					$vac[] = $i;
					$e = $i;
					while ($open($e + 1)) {
						$e++;
					}
					$len = $e - $s + 1;
					// free on both sides of the first or the last vacation day, or in between
					$bridge = ($s < $i0 ? 1 : 0) + ($e > $i ? 1 : 0) + $inner;
					if ($bridge < 2 || $len < $lim['min'] || $len > $lim['max'] || $right[$e] - $e - 1 < $gap) {
						continue;
					}
					// at least one working day in between, otherwise it would be one break cut in two
					while ($next < $p && $start[$next] <= $e + max(1, $gap)) {
						$next++;
					}
					$list[] = ['s' => $s, 'e' => $e, 'c' => count($vac), 'v' => self::value($cal, $s, $e, count($vac), $lim['base'], $prefer), 'next' => $next, 'vac' => $vac];
				}
			}
			$cands[] = $list;
		}
		return ['days' => $days, 'start' => $start, 'cands' => $cands];
	}

	/**
	 * Best plan for every number of vacation days 0..$maxDays.
	 *
	 * @param int $extra flex days on top of the vacation days
	 * @param int $risk vacation days that expire after $expiryDay when unused (part of the vacation days)
	 * @param int $lasting vacation days that do not expire then
	 * @return list<list<array{s:int,e:int,c:int,v:int,next:int,vac:list<int>}>> index = number of vacation days
	 */
	public static function solve(array $cal, array $cand, int $maxDays, int $extra, int $risk, int $lasting, ?string $expiryDay): array {
		$P = count($cand['days']);
		$M = $maxDays + $extra;
		$risk = $expiryDay === null ? 0 : $risk;
		$cap = $lasting + $extra;
		$split = 0; // first bookable day after the expiry
		$expIdx = -1;
		if ($risk > 0) {
			$expIdx = Dates::diff($cal['first'], (string)$expiryDay);
			while ($split < $P && $cand['days'][$split] <= $expIdx) {
				$split++;
			}
		}
		// after the expiry the past does not matter: one table serves every budget
		$f = [$P => array_fill(0, $M + 1, 0)];
		$pick = [];
		for ($p = $P - 1; $p >= $split; $p--) {
			$row = $f[$p + 1];
			$ch = [];
			foreach ($cand['cands'][$p] as $k => $b) {
				$nx = $f[$b['next']];
				for ($m = $b['c']; $m <= $M; $m++) {
					$v = $b['v'] + $nx[$m - $b['c']];
					if ($v > $row[$m] || ($v === $row[$m] && !isset($ch[$m]))) {
						$row[$m] = $v;
						$ch[$m] = $k;
					}
				}
			}
			$f[$p] = $row;
			$pick[$p] = $ch;
		}
		$plans = [];
		for ($n = 0; $n <= $maxDays; $n++) {
			$total = $n + $extra;
			$gp = $pick;
			if ($split > 0) {
				$g = [];
				for ($p = $split - 1; $p >= 0; $p--) {
					$row = [];
					$ch = [];
					for ($m = 0; $m <= $total; $m++) {
						$row[$m] = $p + 1 < $split ? $g[$p + 1][$m] : $f[$split][min($m, $cap)];
						$used = $total - $m;
						foreach ($cand['cands'][$p] as $k => $b) {
							if ($b['c'] > $m) {
								break;
							}
							$before = self::upTo($b['vac'], $expIdx);
							$after = $b['c'] - $before;
							if ($after > $cap) {
								break;
							}
							$rest = $m - $b['c'];
							$v = $b['v'] + self::expiryValue($used + $before, $risk) - self::expiryValue($used, $risk)
								+ ($b['next'] < $split ? $g[$b['next']][$rest] : $f[$b['next']][min($rest, $cap - $after)]);
							if ($v > $row[$m] || ($v === $row[$m] && !isset($ch[$m]))) {
								$row[$m] = $v;
								$ch[$m] = $k;
							}
						}
					}
					$g[$p] = $row;
					$gp[$p] = $ch;
				}
			}
			$plan = [];
			$m = $total;
			$p = 0;
			if ($split === 0 && $risk > 0) {
				$m = min($m, $cap);
			}
			while ($p < $P) {
				if ($split > 0 && $p === $split) {
					$m = min($m, $cap);
				}
				$k = $gp[$p][$m] ?? null;
				if ($k === null) {
					$p++;
					continue;
				}
				$b = $cand['cands'][$p][$k];
				$plan[] = $b;
				$m -= $b['c'];
				if ($p < $split && $b['next'] >= $split) {
					$m = min($m, $cap - ($b['c'] - self::upTo($b['vac'], $expIdx)));
				}
				$p = $b['next'];
			}
			$plans[] = $plan;
		}
		return $plans;
	}

	/** @param list<int> $vac */
	private static function upTo(array $vac, int $idx): int {
		$n = 0;
		foreach ($vac as $i) {
			if ($i <= $idx) {
				$n++;
			}
		}
		return $n;
	}

	/**
	 * Which days of a plan are taken as flex time: the last ones, but never so many before the expiry that vacation
	 * days expire for it, unless the vacation days alone are not enough.
	 * @param list<array{c:int,vac:list<int>}> $plan
	 * @return array{flex:list<int>,flexUsed:int,vacUsed:int,expiring:int} flex = number of flex days at the end of each break
	 */
	public static function split(array $cal, array $plan, int $vacDays, int $flexDays, int $risk, ?string $expiryDay): array {
		$expIdx = $expiryDay === null || $risk <= 0 ? -1 : Dates::diff($cal['first'], $expiryDay);
		$total = array_sum(array_column($plan, 'c'));
		$before = array_sum(array_map(static fn (array $b): int => self::upTo($b['vac'], $expIdx), $plan));
		$need = max(0, $total - $vacDays);
		$flex = array_fill(0, count($plan), 0);
		$used = 0;
		for ($b = count($plan) - 1; $b >= 0; $b--) {
			for ($i = $plan[$b]['c'] - 1; $i >= 0 && $used < $flexDays; $i--) {
				$early = $plan[$b]['vac'][$i] <= $expIdx;
				if ($early && $before <= $risk && $used >= $need) {
					break 2;
				}
				$before -= $early ? 1 : 0;
				$flex[$b]++;
				$used++;
			}
		}
		return ['flex' => $flex, 'flexUsed' => $used, 'vacUsed' => $total - $used, 'expiring' => $expIdx < 0 ? 0 : max(0, $risk - $before)];
	}
}
