<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Life clock: the booked blocks of every completed day, as minutes after the local midnight of that day. No I/O.
 *
 * Today and days with a booking that was never closed are left out: their end is not known, and nothing is guessed.
 */
final class LifeClock {
	/** how far back the clock reaches */
	public const DAYS = 366;

	/**
	 * @param list<array{day:string,startMin:int,endMin:?int}> $rows
	 * @return array{days:list<array{day:string,blocks:list<array{0:int,1:int}>}>,open:int}
	 */
	public static function days(array $rows, string $today): array {
		$by = [];
		$open = [];
		foreach ($rows as $r) {
			$day = (string)($r['day'] ?? '');
			if (!Dates::validDay($day) || $day >= $today) {
				continue;
			}
			$s = (int)($r['startMin'] ?? -1);
			$e = $r['endMin'] ?? null;
			if ($e === null) {
				$open[$day] = true;
				continue;
			}
			$e = min((int)$e, 2880);
			if ($s < 0 || $e <= $s) {
				continue;
			}
			$by[$day][] = [$s, $e];
		}
		ksort($by);
		$out = [];
		foreach ($by as $day => $list) {
			if (isset($open[$day])) {
				continue;
			}
			usort($list, static fn (array $a, array $b) => $a[0] <=> $b[0]);
			$blocks = [array_shift($list)];
			foreach ($list as [$s, $e]) {
				$n = count($blocks) - 1;
				if ($s <= $blocks[$n][1]) {
					$blocks[$n][1] = max($blocks[$n][1], $e);
				} else {
					$blocks[] = [$s, $e];
				}
			}
			$out[] = ['day' => (string)$day, 'blocks' => $blocks];
		}
		return ['days' => $out, 'open' => count($open)];
	}
}
