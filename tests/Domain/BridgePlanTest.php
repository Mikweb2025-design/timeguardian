<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\BridgePlan;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Holidays;
use OCA\TimeGuardian\Tests\TestCase;

class BridgePlanTest extends TestCase {
	private const MO_FR = 31;

	private function cal(int $year, int $mask, string $state, array $abs = [], ?string $from = null, ?string $to = null, array $avoid = [], array $skip = []): array {
		$hol = Holidays::inRange(($year - 1) . '-12-01', ($year + 1) . '-01-31', $state);
		return BridgePlan::calendar($year, $mask, $hol, $abs, $from ?? "$year-01-01", $to ?? "$year-12-31", $avoid, $skip);
	}

	private function plans(array $cal, int $mask, int $max, string $style = 'mixed', int $gap = 0, array $prefer = [], int $extra = 0, int $risk = 0, ?string $expiry = null): array {
		$cand = BridgePlan::candidates($cal, $style, $mask, $gap, $prefer, $max + $extra);
		return BridgePlan::solve($cal, $cand, $max, $extra, $risk, $max - $risk, $expiry);
	}

	private function abs(string $kind, string $from, string $to, string $status = 'approved'): array {
		return ['kind' => $kind, 'fromDay' => $from, 'toDay' => $to, 'status' => $status];
	}

	/** @return array{0:string,1:string,2:int} first day off, last day off, vacation days */
	private function shape(array $cal, array $b): array {
		return [$cal['days'][$b['s']], $cal['days'][$b['e']], $b['c']];
	}

	public function testOneDayAfterAscensionGivesFourDaysOff(): void {
		// 2027: Ascension Thursday 6 May. Corpus Christi (27 May) would tie, Berlin does not have it.
		$cal = $this->cal(2027, self::MO_FR, 'BE');
		$p = $this->plans($cal, self::MO_FR, 1);
		$this->assertSame([], $p[0], 'no days, no plan');
		$this->assertSame(['2027-05-06', '2027-05-09', 1], $this->shape($cal, $p[1][0]));
		// Tuesday after Easter only makes a free stretch longer (1 day for 1 day): no bridge, never suggested
		foreach ($p as $plan) {
			foreach ($plan as $b) {
				$this->assertTrue($b['e'] - $b['s'] + 1 >= $b['c'] + 3);
			}
		}
	}

	public function testFourDaysAroundEasterGiveTen(): void {
		$cal = $this->cal(2027, self::MO_FR, 'BE');
		$p = $this->plans($cal, self::MO_FR, 4, 'long');
		$this->assertCount(1, $p[4]);
		// Good Friday 26 March, Easter Monday 29 March: 4 days before or after give 10 in a row, the later one is brighter
		$this->assertSame(['2027-03-26', '2027-04-04', 4], $this->shape($cal, $p[4][0]));
		$this->assertSame([], $p[3], 'three days cannot make a long break');
	}

	public function testPartTimeWithoutFridaysHasOtherBridges(): void {
		$moTh = 15;
		$this->assertSame(3, BridgePlan::weekend($moTh));
		$cal = $this->cal(2027, $moTh, 'BE');
		// Ascension Thursday is followed by a free Friday anyway, so nobody needs Friday 7 May: the bridge is Mon-Wed
		$p = $this->plans($cal, $moTh, 3, 'mixed', 0, [5]);
		$this->assertSame([], $p[1], 'one day only makes a free stretch longer');
		$this->assertSame(10, $p[3][0]['e'] - $p[3][0]['s'] + 1, 'three days, ten days off');
		$only = $this->plans($this->cal(2027, $moTh, 'BE', [], '2027-05-01', '2027-05-10'), $moTh, 3);
		$this->assertSame(['2027-04-30', '2027-05-09', 3], $this->shape($cal, $only[3][0]));
		foreach ($p[3][0]['vac'] as $i) {
			$this->assertTrue(Dates::dow($cal['days'][$i]) !== 4, 'never a vacation day on a free Friday');
		}
	}

	public function testWeekendPerWorkingPattern(): void {
		$this->assertSame(2, BridgePlan::weekend(31));
		$this->assertSame(0, BridgePlan::weekend(127));
		$this->assertSame(6, BridgePlan::weekend(1));
		$this->assertSame(5, BridgePlan::weekend(3));
		$this->assertSame(2, BridgePlan::weekend(1 | 4 | 16));
		foreach ([1, 3, 7, 21, 31, 63, 96] as $mask) {
			foreach (BridgePlan::STYLES as $style) {
				$cal = $this->cal(2027, $mask, 'NW');
				$p = $this->plans($cal, $mask, 10, $style, 7);
				$this->assertTrue($p[10] !== [], "mask $mask, $style finds something");
			}
		}
	}

	public function testExistingAbsencesAreNeverTouchedNorCountedAgain(): void {
		$abs = [$this->abs('vacation', '2027-05-07', '2027-05-07'), $this->abs('trip', '2027-10-25', '2027-10-29'), $this->abs('vacation', '2027-08-02', '2027-08-13', 'pending')];
		$cal = $this->cal(2027, self::MO_FR, 'BE', $abs);
		$busy = [];
		foreach ($abs as $a) {
			$busy += array_flip(Dates::range($a['fromDay'], $a['toDay']));
		}
		foreach ($this->plans($cal, self::MO_FR, 30) as $plan) {
			foreach ($plan as $b) {
				for ($i = $b['s']; $i <= $b['e']; $i++) {
					$this->assertFalse(isset($busy[$cal['days'][$i]]), $cal['days'][$i]);
					$this->assertFalse($cal['taken'][$i], 'the weekend of an existing vacation is not counted again');
				}
			}
		}
	}

	public function testNewYearIsSeenInFullLength(): void {
		// Fri 1 Jan 2027 is a holiday: Mon-Thu 4-7 January give 1-7 January plus nothing before (31 Dec 2026 is a Thursday, working day)
		$cal = $this->cal(2027, self::MO_FR, 'BY', [], '2027-01-01', '2027-01-08');
		$p = $this->plans($cal, self::MO_FR, 4);
		// Epiphany (Wed 6 Jan) is free in Bavaria: 4, 5, 7, 8 January = ten days off
		$this->assertSame(['2027-01-01', '2027-01-10', 4], $this->shape($cal, $p[4][0]));
		// end of 2026: 28-31 December reach over New Year into 2027
		$cal = $this->cal(2026, self::MO_FR, 'BE', [], '2026-12-23', '2026-12-31');
		$p = $this->plans($cal, self::MO_FR, 4);
		$this->assertSame(['2026-12-25', '2027-01-03', 4], $this->shape($cal, $p[4][0]));
		foreach ($p[4][0]['vac'] as $i) {
			$this->assertTrue($cal['days'][$i] <= '2026-12-31', 'vacation days stay in the year that pays for them');
		}
	}

	public function testExpiringDaysAreUsedInTime(): void {
		$cal = $this->cal(2027, self::MO_FR, 'BE');
		$p = $this->plans($cal, self::MO_FR, 20, 'mixed', 7, [], 0, 6, '2027-03-31');
		$early = static fn (array $plan): int => array_sum(array_map(fn ($b) => count(array_filter($b['vac'], fn ($i) => $cal['days'][$i] <= '2027-03-31')), $plan));
		$this->assertTrue($early($p[20]) >= 6, 'six days before 31 March');
		$this->assertTrue($early($p[6]) === 6);
		$s = BridgePlan::split($cal, $p[20], 20, 0, 6, '2027-03-31');
		$this->assertSame(0, $s['expiring']);
		// spring is avoided: the days expire, are reported and may not be spent later
		$cal = $this->cal(2027, self::MO_FR, 'BE', [], null, null, [1, 2, 3]);
		$p = $this->plans($cal, self::MO_FR, 20, 'mixed', 7, [], 0, 6, '2027-03-31');
		$this->assertTrue(array_sum(array_column($p[20], 'c')) <= 14);
		$this->assertSame(6, BridgePlan::split($cal, $p[20], 20, 0, 6, '2027-03-31')['expiring']);
	}

	public function testFlexDaysComeLastAndNeverMakeVacationExpire(): void {
		$cal = $this->cal(2027, self::MO_FR, 'BE');
		$p = $this->plans($cal, self::MO_FR, 10, 'mixed', 7, [], 2, 4, '2027-03-31');
		$total = array_sum(array_column($p[10], 'c'));
		$s = BridgePlan::split($cal, $p[10], 10, 2, 4, '2027-03-31');
		$this->assertTrue($total <= 12);
		$this->assertSame($total, $s['flexUsed'] + $s['vacUsed']);
		$this->assertTrue($s['vacUsed'] <= 10);
		$this->assertSame(0, $s['expiring']);
		// only one early break and no need for flex time: vacation stays vacation
		$plan = [['c' => 3, 'vac' => [30, 31, 32]]];
		$this->assertSame(['flex' => [0], 'flexUsed' => 0, 'vacUsed' => 3, 'expiring' => 0], BridgePlan::split($cal, $plan, 3, 2, 3, '2027-03-31'));
		// without expiry the last days become flex time
		$this->assertSame(['flex' => [2], 'flexUsed' => 2, 'vacUsed' => 1, 'expiring' => 0], BridgePlan::split($cal, $plan, 3, 2, 0, null));
	}

	public function testWishes(): void {
		$cal = $this->cal(2027, self::MO_FR, 'BE', [], null, null, [5, 12], ['2027-10-01']);
		$p = $this->plans($cal, self::MO_FR, 25, 'mixed', 28, [8]);
		$prev = null;
		$august = false;
		foreach ($p[25] as $b) {
			foreach ($b['vac'] as $i) {
				$this->assertNotContains((int)substr($cal['days'][$i], 5, 2), [5, 12]);
				$this->assertFalse($cal['days'][$i] === '2027-10-01');
				$august = $august || substr($cal['days'][$i], 5, 2) === '08';
			}
			if ($prev !== null) {
				$this->assertTrue($b['s'] - $prev - 1 >= 28, 'gap');
			}
			$prev = $b['e'];
		}
		$this->assertTrue($august, 'preferred month is used');
		$short = $this->plans($this->cal(2027, self::MO_FR, 'BE'), self::MO_FR, 20, 'short', 7);
		$long = $this->plans($this->cal(2027, self::MO_FR, 'BE'), self::MO_FR, 20, 'long', 7);
		$this->assertTrue(count($short[20]) > 2 * count($long[20]), 'many short against few long breaks');
	}

	public function testNothingToPlan(): void {
		$cal = $this->cal(2027, self::MO_FR, 'BE', [], '2027-12-31', '2027-01-01');
		$this->assertSame([[], [], []], $this->plans($cal, self::MO_FR, 2));
		$this->assertSame([[]], $this->plans($this->cal(2027, self::MO_FR, 'BE'), self::MO_FR, 0));
	}

	public function testMoreDaysNeverGiveAWorsePlan(): void {
		$cal = $this->cal(2028, self::MO_FR, 'SN');
		$last = -1;
		foreach ($this->plans($cal, self::MO_FR, 40, 'mixed', 7) as $n => $plan) {
			$this->assertTrue(array_sum(array_column($plan, 'c')) <= $n);
			$v = array_sum(array_column($plan, 'v'));
			$this->assertTrue($v >= $last);
			$last = $v;
		}
	}

	/**
	 * Every subset of the bookable days of a short window, judged by the definition of a break and not by the
	 * planner's candidate list: the best value must be exactly the one the planner finds, for every number of days.
	 * @return list<int>
	 */
	private function brute(array $cal, int $mask, string $style, int $gap, array $prefer, int $max, int $extra, int $risk, ?string $expiry): array {
		$book = array_keys(array_filter($cal['bookable']));
		$lim = BridgePlan::limits($style, $mask);
		$n = count($cal['days']);
		$best = array_fill(0, $max + 1, 0);
		$pref = array_flip($prefer);
		for ($set = 1; $set < (1 << count($book)); $set++) {
			$on = [];
			$early = 0;
			foreach ($book as $b => $i) {
				if (($set >> $b) & 1) {
					$on[$i] = true;
					$early += ($expiry !== null && $cal['days'][$i] <= $expiry) ? 1 : 0;
				}
			}
			$c = count($on);
			if ($c > $max + $extra) {
				continue;
			}
			// label every day: N = new day off, F = free anyway, T = belongs to an existing absence, W = work or trip
			$value = 0;
			$ok = true;
			$lastOff = -1000;
			for ($i = 0; $i < $n && $ok; $i++) {
				$off = static fn (int $x): bool => $x < $n && (isset($on[$x]) || ($cal['base'][$x] !== 'w' && $cal['abs'][$x] === null && !$cal['taken'][$x]));
				if ($cal['taken'][$i]) {
					if (isset($pendingEnd) && $i - $pendingEnd - 1 < $gap) {
						$ok = false;
					}
					$lastOff = $i;
					unset($pendingEnd);
					continue;
				}
				if (!$off($i)) {
					continue;
				}
				$s = $i;
				$cost = 0;
				$runs = 0;
				while ($off($i)) {
					$runs += !isset($on[$i]) && ($i === $s || isset($on[$i - 1])) ? 1 : 0;
					$cost += isset($on[$i]) ? 1 : 0;
					$i++;
				}
				$i--;
				if ($cost === 0) {
					continue;
				}
				$len = $i - $s + 1;
				if ($runs < 2 || $len < $lim['min'] || $len > $lim['max'] || $s - $lastOff - 1 < $gap) {
					$ok = false;
				}
				$value += BridgePlan::value($cal, $s, $i, $cost, $lim['base'], $pref);
				$lastOff = $i;
				$pendingEnd = $i;
			}
			unset($pendingEnd);
			if (!$ok) {
				continue;
			}
			$value += BridgePlan::expiryValue($early, $risk);
			for ($m = max(0, $c - $extra); $m <= $max; $m++) {
				// days lost at the expiry cannot be spent afterwards
				if ($risk > 0 && $c - $early > $max - $risk + $extra) {
					continue;
				}
				$best[$m] = max($best[$m], $value);
			}
		}
		return $best;
	}

	public function testMatchesBruteForce(): void {
		mt_srand(4711);
		$starts = ['2027-01-01', '2027-03-22', '2027-04-28', '2027-05-10', '2027-05-20', '2027-10-25', '2027-12-17', '2026-12-18', '2028-04-10', '2028-02-24'];
		$cases = 0;
		$found = 0;
		foreach (array_merge($starts, $starts, $starts) as $from) {
			foreach ([31, 15, 21, 7, 63] as $mask) {
				$year = (int)substr($from, 0, 4);
				$to = Dates::add($from, [31 => 14, 15 => 17, 21 => 24, 7 => 24, 63 => 12][$mask]);
				$state = ['BY', 'BE', 'SN'][mt_rand(0, 2)];
				$abs = [];
				if (mt_rand(0, 2) > 0) {
					$a = Dates::add($from, mt_rand(0, 12));
					$abs[] = $this->abs(['vacation', 'trip', 'sick', 'flex'][mt_rand(0, 3)], $a, Dates::add($a, mt_rand(0, 3)), mt_rand(0, 1) ? 'approved' : 'pending');
				}
				$style = BridgePlan::STYLES[mt_rand(0, 2)];
				$gap = [0, 0, 2, 5][mt_rand(0, 3)];
				$prefer = mt_rand(0, 1) ? [(int)substr($to, 5, 2)] : [];
				$max = mt_rand(3, 9);
				$extra = mt_rand(0, 2);
				$risk = mt_rand(0, 1) ? mt_rand(1, $max) : 0;
				$expiry = $risk > 0 ? Dates::add($from, mt_rand(-1, 12)) : null;
				$cal = $this->cal($year, $mask, $state, $abs, $from, $to);
				$plans = $this->plans($cal, $mask, $max, $style, $gap, $prefer, $extra, $risk, $expiry);
				$want = $this->brute($cal, $mask, $style, $gap, $prefer, $max, $extra, $risk, $expiry);
				foreach ($plans as $n => $plan) {
					$early = 0;
					foreach ($plan as $b) {
						foreach ($b['vac'] as $i) {
							$early += ($expiry !== null && $cal['days'][$i] <= $expiry) ? 1 : 0;
						}
					}
					$got = array_sum(array_column($plan, 'v')) + BridgePlan::expiryValue($early, $risk);
					$this->assertSame($want[$n], $got, "$from mask $mask $state $style gap $gap n $n+$extra risk $risk/$expiry abs " . json_encode($abs));
					$found += $plan !== [] ? 1 : 0;
				}
				$cases++;
			}
		}
		$this->assertSame(150, $cases);
		$this->assertTrue($found > 300, 'the cases are not trivial: ' . $found);
	}
}
