<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\Forecast;
use OCA\TimeGuardian\Tests\TestCase;

class ForecastTest extends TestCase {
	/** Mon–Fri, 40 h/week (480 min/day), no holidays. */
	private const MASK = 31;

	private function absences(string $kind, string $from, string $to): array {
		return [['id' => 1, 'kind' => $kind, 'fromDay' => $from, 'toDay' => $to]];
	}

	public function testFlatWorkLeavesTheBalanceUnchanged(): void {
		// Mon 2026-12-21 .. Fri 2026-12-25 (5 working days, weekend included in range)
		$r = Forecast::project('2026-12-21', '2026-12-27', 600, 2400, self::MASK, [], []);
		self::assertSame(600, $r['endBalanceMin']);
		self::assertSame(0, $r['changeMin']);
		self::assertSame(5, $r['workDays']);
		self::assertSame(2400, $r['targetMin']);
		self::assertSame(0, $r['creditMin']);
		self::assertSame('2026-12-21', $r['from']);
		self::assertSame('2026-12-27', $r['to']);
		// points: first day, Sunday, last day (Sunday == last is deduplicated by the loop condition order)
		self::assertSame('2026-12-21', $r['points'][0]['day']);
		self::assertSame('2026-12-27', end($r['points'])['day']);
		self::assertSame(600, end($r['points'])['balanceMin']);
	}

	public function testHolidayAndWeekendDoNotCostAnything(): void {
		// Wed 2026-12-23 .. Fri 2026-12-25 with Christmas on the 25th: two working days
		$r = Forecast::project('2026-12-23', '2026-12-27', -60, 2400, self::MASK, ['2026-12-25' => 'christmas'], []);
		self::assertSame(2, $r['workDays']);
		self::assertSame(960, $r['targetMin']);
		self::assertSame(-60, $r['endBalanceMin']);
	}

	public function testWhatIfDeltaAppliesToWorkedDaysOnly(): void {
		// Leaving 30 minutes early on 5 working days costs 150 minutes
		$r = Forecast::project('2026-12-21', '2026-12-27', 100, 2400, self::MASK, [], [], -30);
		self::assertSame(-50, $r['endBalanceMin']);
		self::assertSame(-150, $r['changeMin']);
		self::assertSame(5, $r['workDays']);
		// +1 h per day: 100 + 300
		$r2 = Forecast::project('2026-12-21', '2026-12-27', 100, 2400, self::MASK, [], [], 60);
		self::assertSame(400, $r2['endBalanceMin']);
		self::assertSame(60, $r2['dailyDeltaMin']);
	}

	public function testCreditAbsenceCreditsTargetAndFlexDoesNot(): void {
		// Mon–Fri, Tue 22nd vacation, Thu 24th flex: vacation credits its target, flex does not.
		$r = Forecast::project('2026-12-21', '2026-12-25', 0, 2400, self::MASK, [], [
			['id' => 1, 'kind' => 'vacation', 'fromDay' => '2026-12-22', 'toDay' => '2026-12-22'],
			['id' => 2, 'kind' => 'flex', 'fromDay' => '2026-12-24', 'toDay' => '2026-12-24'],
		]);
		self::assertSame(3, $r['workDays']); // vacation credited, flex neither worked nor credited
		self::assertSame(480, $r['creditMin']);
		self::assertSame(-480, $r['endBalanceMin']);
		// A what-if delta is not applied on a credited vacation day
		$r2 = Forecast::project('2026-12-22', '2026-12-22', 0, 2400, self::MASK, [], $this->absences('vacation', '2026-12-22', '2026-12-22'), -30);
		self::assertSame(0, $r2['workDays']);
		self::assertSame(480, $r2['creditMin']);
		self::assertSame(0, $r2['endBalanceMin']);
	}

	public function testZeroDeltaTellsHowMuchToAdjustPerDay(): void {
		// Balance -200 over 5 remaining working days: +40 minutes per day ends at zero
		$r = Forecast::project('2026-12-21', '2026-12-27', -200, 2400, self::MASK, [], []);
		self::assertSame(40, $r['zeroDeltaPerDayMin']);
		// Positive balance +300 over 5 days: leave 60 minutes early every day
		$r2 = Forecast::project('2026-12-21', '2026-12-27', 300, 2400, self::MASK, [], []);
		self::assertSame(-60, $r2['zeroDeltaPerDayMin']);
		// No working days left: no advice
		$r3 = Forecast::project('2026-12-26', '2026-12-27', 300, 2400, self::MASK, [], []);
		self::assertSame(0, $r3['workDays']);
		self::assertNull($r3['zeroDeltaPerDayMin']);
		self::assertSame(300, $r3['endBalanceMin']);
	}

	public function testScenariosCoverTheStandardStepsAndClampTheDelta(): void {
		$r = Forecast::project('2026-12-21', '2026-12-27', 0, 2400, self::MASK, [], []);
		self::assertSame([-60, -30, 0, 30, 60], array_column($r['scenarios'], 'dailyDeltaMin'));
		self::assertSame([-300, -150, 0, 150, 300], array_column($r['scenarios'], 'endBalanceMin'));
		$clamped = Forecast::project('2026-12-21', '2026-12-27', 0, 2400, self::MASK, [], [], 9999);
		self::assertSame(Forecast::MAX_DELTA, $clamped['dailyDeltaMin']);
	}

	public function testHorizonBeforeStartIsAnEmptyFlatProjection(): void {
		$r = Forecast::project('2026-12-28', '2026-12-27', 120, 2400, self::MASK, [], []);
		self::assertSame(120, $r['endBalanceMin']);
		self::assertSame(0, $r['workDays']);
		self::assertSame([], $r['points']);
		self::assertSame([], $r['scenarios']);
		self::assertNull($r['zeroDeltaPerDayMin']);
	}

	public function testPartTimeMaskOnlyCountsChosenDays(): void {
		// Mon, Wed, Fri only (bits 0,2,4 = 21), 24 h/week = 480 min per chosen day
		$r = Forecast::project('2026-12-21', '2026-12-27', 0, 1440, 21, [], [], 60);
		self::assertSame(3, $r['workDays']);
		self::assertSame(180, $r['endBalanceMin']);
	}

	public function testFlexHoursCostTheHoursAndTheDayIsStillWorked(): void {
		$a = [['id' => 1, 'kind' => 'flex', 'fromDay' => '2026-12-22', 'toDay' => '2026-12-22', 'minutes' => 180]];
		$r = Forecast::project('2026-12-21', '2026-12-27', 600, 2400, self::MASK, [], $a);
		self::assertSame(420, $r['endBalanceMin']);
		self::assertSame(5, $r['workDays']);
	}
}
