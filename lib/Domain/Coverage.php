<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Coverage radar: how many people will probably be working in each half hour of the coming weeks. Pure logic.
 *
 * Each person has a weekly "rhythm": of the last eligible Mondays (Tuesdays, ...), on how many was that half hour
 * booked? Days with an absence, a public holiday or before the first booking do not count. A future day uses the
 * rhythm of its weekday; people who are absent or have a holiday drop out. The chance that fewer than the wanted
 * number of people are there is computed exactly (Poisson binomial), assuming people come independently of each other.
 */
final class Coverage {
	public const SLOT = 30;
	public const SLOTS = 48;
	/** weeks of history the rhythm is learned from */
	public const HISTORY_DAYS = 84;
	/** a person with fewer booked days in the history is not counted */
	public const MIN_DAYS = 10;
	/** from this chance of being understaffed a half hour is a gap */
	public const GAP = 0.5;
	/** from this chance it is thin */
	public const THIN = 0.2;

	/**
	 * @param array<string,list<array{0:int,1:int}>> $byDay booked intervals per day in wall clock minutes; the end may
	 *        pass 1440 (night shift), the rest counts for the next day
	 * @return array<string,list<int>> per day the booked slot numbers (a slot counts when its middle is covered)
	 */
	public static function slotsByDay(array $byDay): array {
		$out = [];
		foreach ($byDay as $day => $list) {
			foreach ($list as [$s, $e]) {
				$first = max(0, intdiv(max(0, $s) + intdiv(self::SLOT, 2) - 1, self::SLOT));
				for ($i = $first; $i * self::SLOT + intdiv(self::SLOT, 2) < min($e, 2880); $i++) {
					$d = $i < self::SLOTS ? (string)$day : Dates::add((string)$day, 1);
					$out[$d][$i % self::SLOTS] = true;
				}
			}
		}
		return array_map(static function (array $x): array {
			$k = array_keys($x);
			sort($k);
			return $k;
		}, $out);
	}

	/**
	 * @param array<string,list<int>> $slots result of slotsByDay()
	 * @param array<string,bool> $skip days that say nothing about the habit (absence, holiday)
	 * @return array{days:int,of:list<int>,hits:list<list<int>>,dates:list<list<string>>}
	 *         days = booked days used; of/dates = eligible days per weekday (Monday = 0); hits = days with the slot booked
	 */
	public static function rhythm(array $slots, string $from, string $to, array $skip = []): array {
		$of = array_fill(0, 7, 0);
		$dates = array_fill(0, 7, []);
		$hits = array_fill(0, 7, array_fill(0, self::SLOTS, 0));
		$booked = 0;
		// somebody who started three weeks ago is not diluted by the time before
		$known = array_filter(array_keys($slots), static fn ($d): bool => (string)$d >= $from && (string)$d <= $to);
		if ($known !== []) {
			for ($d = (string)min($known); $d <= $to; $d = Dates::add($d, 1)) {
				if (isset($skip[$d])) {
					continue;
				}
				$w = Dates::dow($d);
				$of[$w]++;
				$dates[$w][] = $d;
				if (isset($slots[$d])) {
					$booked++;
					foreach ($slots[$d] as $i) {
						$hits[$w][$i]++;
					}
				}
			}
		}
		return ['days' => $booked, 'of' => $of, 'hits' => $hits, 'dates' => $dates];
	}

	/**
	 * Chance that fewer than $min of the independent people with presence chances $ps are there.
	 * @param list<float> $ps
	 */
	public static function risk(array $ps, int $min): float {
		if ($min <= 0) {
			return 0.0;
		}
		// dist[k] = chance that exactly k are there, k < min
		$dist = array_fill(0, $min, 0.0);
		$dist[0] = 1.0;
		foreach ($ps as $p) {
			if ($p <= 0.0) {
				continue;
			}
			for ($k = $min - 1; $k >= 0; $k--) {
				$dist[$k] = $dist[$k] * (1.0 - $p) + ($k > 0 ? $dist[$k - 1] * $p : 0.0);
			}
		}
		return max(0.0, min(1.0, array_sum($dist)));
	}

	/**
	 * One future day.
	 * @param array<string,array{of:list<int>,hits:list<list<int>>}> $rhythms uid => rhythm of the counted people
	 * @param array<string,bool> $away uids who will not be there
	 * @param array{min:int,fromMin:int,toMin:int}|null $need null on days without opening hours
	 * @return array{e:list<float>,r:list<?float>} expected heads per slot; chance of being understaffed where needed
	 */
	public static function day(array $rhythms, string $date, array $away, ?array $need): array {
		$w = Dates::dow($date);
		$e = [];
		$r = [];
		$there = [];
		foreach ($rhythms as $uid => $h) {
			if (!isset($away[(string)$uid]) && $h['of'][$w] > 0) {
				$there[] = $h;
			}
		}
		for ($i = 0; $i < self::SLOTS; $i++) {
			$ps = [];
			foreach ($there as $h) {
				if ($h['hits'][$w][$i] > 0) {
					$ps[] = (float)($h['hits'][$w][$i] / $h['of'][$w]);
				}
			}
			$e[] = (float)array_sum($ps);
			$m = $i * self::SLOT;
			$r[] = $need !== null && $m >= $need['fromMin'] && $m < $need['toMin'] ? self::risk($ps, $need['min']) : null;
		}
		return ['e' => $e, 'r' => $r];
	}

	/**
	 * Consecutive half hours that are a gap.
	 * @param list<?float> $r
	 * @return list<array{fromMin:int,toMin:int,risk:float}>
	 */
	public static function gaps(array $r): array {
		$out = [];
		$cur = null;
		foreach ($r as $i => $x) {
			if ($x !== null && $x >= self::GAP) {
				$cur ??= ['fromMin' => $i * self::SLOT, 'toMin' => 0, 'risk' => 0.0];
				$cur['toMin'] = ($i + 1) * self::SLOT;
				$cur['risk'] = max($cur['risk'], $x);
			} elseif ($cur !== null) {
				$out[] = $cur;
				$cur = null;
			}
		}
		if ($cur !== null) {
			$out[] = $cur;
		}
		return $out;
	}
}
