<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\Coverage;
use OCA\TimeGuardian\Tests\TestCase;

class CoverageTest extends TestCase {
	public function testSlotsCountByTheirMiddle(): void {
		$s = Coverage::slotsByDay(['2026-12-01' => [[9 * 60, 10 * 60], [10 * 60 + 14, 10 * 60 + 16], [11 * 60 + 16, 11 * 60 + 29]]]);
		// 09:00-10:00 -> 18, 19; 10:14-10:16 covers the middle of 20 (10:15); 11:16-11:29 misses 11:15
		$this->assertSame([18, 19, 20], $s['2026-12-01']);
		$this->assertSame([], Coverage::slotsByDay([]));
	}

	public function testNightShiftCountsForTheNextDayAlsoAcrossTheYear(): void {
		$s = Coverage::slotsByDay(['2026-12-31' => [[23 * 60, 25 * 60]]]);
		$this->assertSame([46, 47], $s['2026-12-31']);
		$this->assertSame([0, 1], $s['2027-01-01']);
	}

	public function testRhythmSkipsAbsencesAndStartsWithTheFirstBooking(): void {
		// Tuesdays: 01, 08, 15, 22 December 2026
		$slots = ['2026-12-08' => [18], '2026-12-22' => [18, 19]];
		$r = Coverage::rhythm($slots, '2026-10-01', '2026-12-22', ['2026-12-15' => true]);
		$this->assertSame(2, $r['days']);
		$this->assertSame(2, $r['of'][1]); // 08 and 22; 01 is before the first booking, 15 was absent
		$this->assertSame(2, $r['hits'][1][18]);
		$this->assertSame(1, $r['hits'][1][19]);
		$this->assertSame(['2026-12-08', '2026-12-22'], $r['dates'][1]);
		$empty = Coverage::rhythm([], '2026-10-01', '2026-12-22');
		$this->assertSame(0, $empty['days']);
		$this->assertSame(0, array_sum($empty['of']));
	}

	public function testRiskIsThePoissonBinomial(): void {
		$this->assertSame(1.0, Coverage::risk([], 1));
		$this->assertSame(0.0, Coverage::risk([], 0));
		$this->assertSame(0.0, Coverage::risk([1.0], 1));
		$this->assertSame(1.0, Coverage::risk([1.0], 2));
		$this->assertTrue(abs(Coverage::risk([0.5, 0.5], 1) - 0.25) < 1e-9);
		$this->assertTrue(abs(Coverage::risk([0.5, 0.5], 2) - 0.75) < 1e-9);
		// checked against all outcomes
		$ps = [0.9, 0.2, 0.55, 0.7, 0.05];
		for ($min = 1; $min <= 5; $min++) {
			$brute = 0.0;
			for ($m = 0; $m < 32; $m++) {
				$p = 1.0;
				$n = 0;
				foreach ($ps as $i => $q) {
					$in = ($m >> $i) & 1;
					$n += $in;
					$p *= $in ? $q : 1 - $q;
				}
				$brute += $n < $min ? $p : 0.0;
			}
			$this->assertTrue(abs(Coverage::risk($ps, $min) - $brute) < 1e-9, "min $min");
		}
	}

	private function person(int $hits, int $of, array $slots): array {
		$h = array_fill(0, 7, array_fill(0, 48, 0));
		foreach ($slots as $i) {
			$h[4][$i] = $hits;
		}
		return ['of' => [0, 0, 0, 0, $of, 0, 0], 'hits' => $h];
	}

	public function testDayWithAndWithoutAbsence(): void {
		$r = ['a' => $this->person(8, 8, [18, 19]), 'b' => $this->person(4, 8, [19])];
		$need = ['min' => 1, 'fromMin' => 540, 'toMin' => 630];
		$d = Coverage::day($r, '2027-01-01', [], $need); // a Friday
		$this->assertSame(1.0, $d['e'][18]);
		$this->assertSame(1.5, $d['e'][19]);
		$this->assertSame(0.0, $d['r'][18]);
		$this->assertSame(1.0, $d['r'][20]);
		$this->assertSame(null, $d['r'][17]);
		$away = Coverage::day($r, '2027-01-01', ['a' => true], $need);
		$this->assertSame(0.5, $away['e'][19]);
		$this->assertSame(1.0, $away['r'][18]);
		$this->assertSame(0.5, $away['r'][19]);
		$closed = Coverage::day($r, '2027-01-01', [], null);
		$this->assertSame(null, $closed['r'][18]);
	}

	public function testGapsAreMergedAndKeepTheWorstRisk(): void {
		$r = [null, 0.6, 0.9, 0.49, 0.5, null, 0.2];
		$this->assertSame([['fromMin' => 30, 'toMin' => 90, 'risk' => 0.9], ['fromMin' => 120, 'toMin' => 150, 'risk' => 0.5]], Coverage::gaps($r));
		$this->assertSame([['fromMin' => 0, 'toMin' => 30, 'risk' => 1.0]], Coverage::gaps([1.0]));
		$this->assertSame([], Coverage::gaps([]));
	}
}
