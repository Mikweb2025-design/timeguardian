<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\Balance;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Tests\TestCase;

final class BalanceTest extends TestCase {
	public function testTargetPerDay(): void {
		$this->assertSame(480, Balance::target('2026-11-17', 2400, 31, []));
		$this->assertSame(0, Balance::target('2026-11-21', 2400, 31, []), 'Saturday is not a working day');
		$this->assertSame(0, Balance::target('2026-11-17', 2400, 31, ['2026-11-17' => 'x']), 'holiday');
		$this->assertSame(600, Balance::target('2026-11-17', 1800, 0b0000111, []), 'three days a week');
		$this->assertSame(0, Balance::target('2026-11-19', 1800, 0b0000111, []), 'Thursday of a Mo-Wed part timer');
		$this->assertSame(0, Balance::target('2026-11-17', 2400, 0, []));
		$this->assertSame(380, Balance::target('2026-11-17', 1900, 31, []));
		$this->assertSame(2400, Balance::target('2026-11-21', 2400, 0b0100000, []), 'Saturday as the only working day');
	}

	public function testWorkdays(): void {
		$this->assertSame(5, Balance::workdays(31));
		$this->assertSame(7, Balance::workdays(127));
		$this->assertSame(1, Balance::workdays(64));
	}

	public function testAbsenceCredit(): void {
		$hol = [];
		$x = Balance::day('2026-11-17', 2400, 31, $hol, ['kind' => 'vacation', 'id' => 1], 0);
		$this->assertSame(['sollMin' => 480, 'netMin' => 0, 'creditMin' => 480, 'deltaMin' => 0], $x, 'vacation counts as fulfilled');
		$x = Balance::day('2026-11-17', 2400, 31, $hol, ['kind' => 'sick', 'id' => 1], 0);
		$this->assertSame(0, $x['deltaMin']);
		$x = Balance::day('2026-11-17', 2400, 31, $hol, ['kind' => 'trip', 'id' => 1], 0);
		$this->assertSame(0, $x['deltaMin']);
		$x = Balance::day('2026-11-17', 2400, 31, $hol, ['kind' => 'flex', 'id' => 1], 0);
		$this->assertSame(-480, $x['deltaMin'], 'flex time consumes the balance');
		$x = Balance::day('2026-11-17', 2400, 31, $hol, null, 540);
		$this->assertSame(60, $x['deltaMin']);
		$x = Balance::day('2026-11-21', 2400, 31, $hol, ['kind' => 'vacation', 'id' => 1], 0);
		$this->assertSame(0, $x['creditMin'], 'no credit on a non working day');
	}

	public function testExpandAbsences(): void {
		$m = Balance::expandAbsences([
			['id' => 1, 'kind' => 'flex', 'fromDay' => '2026-11-16', 'toDay' => '2026-11-18'],
			['id' => 2, 'kind' => 'sick', 'fromDay' => '2026-11-18', 'toDay' => '2026-11-19'],
		], '2026-11-01', '2026-11-30');
		$this->assertSame('flex', $m['2026-11-17']['kind']);
		$this->assertSame('sick', $m['2026-11-18']['kind'], 'credit kinds win');
		$this->assertSame('sick', $m['2026-11-19']['kind']);
		$clip = Balance::expandAbsences([['id' => 1, 'kind' => 'vacation', 'fromDay' => '2026-10-30', 'toDay' => '2026-11-02']], '2026-11-01', '2026-11-30');
		$this->assertSame(['2026-11-01', '2026-11-02'], array_keys($clip));
	}

	public function testRunningBalance(): void {
		// Mon 16.11 .. Fri 20.11: 9h, 8h, 7h, off (vacation), 8h30. Balance through Friday: +60 +0 -60 +0 +30 = +30
		$net = ['2026-11-16' => 540, '2026-11-17' => 480, '2026-11-18' => 420, '2026-11-20' => 510];
		$abs = [['id' => 1, 'kind' => 'vacation', 'fromDay' => '2026-11-19', 'toDay' => '2026-11-19']];
		$a = Balance::account('2026-11-16', '2026-11-20', 2400, 31, 'BE', $net, $abs);
		$this->assertSame(30, $a['balanceMin']);
		$this->assertSame('2026-11-20', $a['asOf']);
		$this->assertCount(1, $a['history']);
		$this->assertSame(['ym' => '2026-11', 'sollMin' => 2400, 'istMin' => 1950, 'creditMin' => 480, 'deltaMin' => 30, 'balanceMin' => 30], $a['history'][0]);
	}

	public function testHolidayHasNoTarget(): void {
		// Fri 1 May 2026 is a holiday everywhere; working on it is pure plus, not working is neutral
		$a = Balance::account('2026-05-01', '2026-05-01', 2400, 31, 'BY', [], []);
		$this->assertSame(0, $a['balanceMin']);
		$b = Balance::account('2026-05-01', '2026-05-01', 2400, 31, 'BY', ['2026-05-01' => 120], []);
		$this->assertSame(120, $b['balanceMin']);
		// Good Friday 2026-04-03 and Easter Monday 2026-04-06: a normal week with 2 holidays has target 3 x 480
		$w = Balance::account('2026-03-30', '2026-04-05', 2400, 31, 'BE', [], []);
		$this->assertSame(-(4 * 480), $w['balanceMin'], 'Mon-Thu target, Good Friday free');
	}

	public function testOvertimeSplitAcrossMonths(): void {
		// Oct: +1000 min (25 % = 250 account, 750 payout); Nov: -400 min (reduces account)
		$net = [];
		for ($d = '2026-10-01'; $d <= '2026-11-02'; $d = Dates::add($d, 1)) {
			if (Dates::dow($d) < 5) {
				$net[$d] = 480;
			}
		}
		$net['2026-10-01'] = 1480;
		$net['2026-11-02'] = 80;
		$a = Balance::account('2026-10-01', '2026-11-02', 2400, 31, 'BE', $net, [], true, 25);
		$this->assertSame(600, $a['balanceMin']);
		$this->assertSame(['enabled' => true, 'accountPct' => 25, 'accountBalanceMin' => -150, 'payoutTotalMin' => 750], $a['split']);
		$this->assertCount(2, $a['history']);
		$this->assertSame(250, $a['history'][0]['accountMin']);
		$this->assertSame(750, $a['history'][0]['payoutMin']);
		$this->assertSame(250, $a['history'][0]['accountBalanceMin']);
		$this->assertSame(750, $a['history'][0]['payoutTotalMin']);
		$this->assertSame(-400, $a['history'][1]['accountMin']);
		$this->assertSame(0, $a['history'][1]['payoutMin']);
		$this->assertSame(-150, $a['history'][1]['accountBalanceMin']);
		$this->assertSame(750, $a['history'][1]['payoutTotalMin']);
		$this->assertSame($a['balanceMin'], $a['split']['accountBalanceMin'] + $a['split']['payoutTotalMin']);
		$this->assertSame($a['history'][1]['balanceMin'], $a['history'][1]['accountBalanceMin'] + $a['history'][1]['payoutTotalMin']);
	}

	public function testOvertimeSplitRoundingAndLimits(): void {
		// +10 min at 25 %: 2.5 rounds to 3 for the account and 7 payout
		$a = Balance::account('2026-11-02', '2026-11-02', 2400, 31, 'BE', ['2026-11-02' => 490], [], true, 25);
		$this->assertSame(3, $a['split']['accountBalanceMin']);
		$this->assertSame(7, $a['split']['payoutTotalMin']);
		$this->assertSame(3, $a['history'][0]['accountMin']);
		$this->assertSame(7, $a['history'][0]['payoutMin']);
		// 0 %: everything is payout; a negative month still hits the account
		$b = Balance::account('2026-11-02', '2026-11-02', 2400, 31, 'BE', ['2026-11-02' => 490], [], true, 0);
		$this->assertSame(0, $b['split']['accountBalanceMin']);
		$this->assertSame(10, $b['split']['payoutTotalMin']);
		$c = Balance::account('2026-11-02', '2026-11-02', 2400, 31, 'BE', [], [], true, 0);
		$this->assertSame(-480, $c['split']['accountBalanceMin']);
		$this->assertSame(0, $c['split']['payoutTotalMin']);
		// 100 %: everything stays in the account, payout 0
		$d = Balance::account('2026-11-02', '2026-11-02', 2400, 31, 'BE', ['2026-11-02' => 490], [], true, 100);
		$this->assertSame(10, $d['split']['accountBalanceMin']);
		$this->assertSame(0, $d['split']['payoutTotalMin']);
		// out of range values are clamped; a zero month splits to zero
		$e = Balance::account('2026-11-02', '2026-11-02', 2400, 31, 'BE', ['2026-11-02' => 490], [], true, 150);
		$this->assertSame(100, $e['split']['accountPct']);
		$this->assertSame(10, $e['split']['accountBalanceMin']);
		$z = Balance::account('2026-11-02', '2026-11-02', 2400, 31, 'BE', ['2026-11-02' => 480], [], true, 25);
		$this->assertSame(0, $z['split']['accountBalanceMin']);
		$this->assertSame(0, $z['split']['payoutTotalMin']);
		$this->assertSame(0, $z['history'][0]['accountMin']);
		$this->assertSame(0, $z['history'][0]['payoutMin']);
	}

	public function testOvertimeSplitDisabledKeepsOldShape(): void {
		$a = Balance::account('2026-11-02', '2026-11-02', 2400, 31, 'BE', ['2026-11-02' => 490], []);
		$this->assertSame(['enabled' => false, 'accountPct' => 25, 'accountBalanceMin' => 10, 'payoutTotalMin' => 0], $a['split']);
		$this->assertSame(['ym', 'sollMin', 'istMin', 'creditMin', 'deltaMin', 'balanceMin'], array_keys($a['history'][0]));
		$e = Balance::account('2026-11-17', '2026-11-16', 2400, 31, 'BE', [], [], true, 25);
		$this->assertSame(0, $e['split']['accountBalanceMin']);
		$this->assertSame(0, $e['split']['payoutTotalMin']);
		$this->assertCount(0, $e['history']);
	}

	public function testMonthlyHistoryKeepsTwelveMonthsAndCarriesBalance(): void {
		$net = [];
		for ($d = '2025-01-01'; $d <= '2026-11-16'; $d = Dates::add($d, 1)) {
			if (Dates::dow($d) < 5) {
				$net[$d] = 490; // 10 minutes plus every working day
			}
		}
		$a = Balance::account('2025-01-01', '2026-11-16', 2400, 31, 'BE', $net, []);
		$this->assertCount(12, $a['history']);
		$this->assertSame('2026-11', $a['history'][11]['ym']);
		$this->assertSame('2025-12', $a['history'][0]['ym']);
		$this->assertSame($a['balanceMin'], $a['history'][11]['balanceMin']);
		$this->assertTrue($a['history'][0]['balanceMin'] < $a['history'][11]['balanceMin']);
		$this->assertTrue($a['balanceMin'] > 0);
		$e = Balance::account('2026-11-17', '2026-11-16', 2400, 31, 'BE', [], []);
		$this->assertSame(0, $e['balanceMin']);
		$this->assertCount(0, $e['history']);
	}

	/** @return array<string,int> 8 h on every weekday from..to, plus $extra */
	private function fullDays(string $from, string $to, array $extra = []): array {
		$net = [];
		for ($d = $from; $d <= $to; $d = Dates::add($d, 1)) {
			if (Dates::dow($d) < 5) {
				$net[$d] = 480;
			}
		}
		return $extra + $net;
	}

	public function testCarryOverIsTheOpeningBalanceOfTheYear(): void {
		// December +2 h; the manager carries 12:30 into 2027, so January starts from there and not from December
		$net = $this->fullDays('2026-12-01', '2027-01-08', ['2026-12-01' => 600, '2027-01-04' => 510]);
		$dec = Balance::account('2026-12-01', '2026-12-31', 2400, 31, 'BE', $net, []);
		$plain = Balance::account('2026-12-01', '2027-01-08', 2400, 31, 'BE', $net, []);
		$a = Balance::account('2026-12-01', '2027-01-08', 2400, 31, 'BE', $net, [], false, 25, ['2027-01-01' => 750]);
		$january = $plain['balanceMin'] - $dec['balanceMin'];
		$this->assertSame(750 + $january, $a['balanceMin']);
		$this->assertSame(['year' => 2027, 'day' => '2027-01-01', 'minutes' => 750], $a['carry']);
		$this->assertSame($dec['balanceMin'], $a['history'][0]['balanceMin'], 'December keeps its own balance');
		$this->assertSame(750, $a['history'][1]['carryMin']);
		$this->assertFalse(isset($a['history'][0]['carryMin']));
		$this->assertSame(null, $plain['carry']);
		$neg = Balance::account('2026-12-01', '2027-01-08', 2400, 31, 'BE', $net, [], false, 25, ['2027-01-01' => -255]);
		$this->assertSame(-255 + $january, $neg['balanceMin']);
		$zero = Balance::account('2026-12-01', '2027-01-08', 2400, 31, 'BE', $net, [], false, 25, ['2027-01-01' => 0]);
		$this->assertSame($january, $zero['balanceMin'], '0 is a value: the old balance is dropped');
	}

	public function testCarryOverForSomebodyWhoStartsWithTheApp(): void {
		// first booking on 1 February: January is not counted as minus hours, the carry-over is there from the first day
		$a = Balance::account('2027-02-01', '2027-02-01', 2400, 31, 'BE', ['2027-02-01' => 490], [], false, 25, ['2027-01-01' => 600]);
		$this->assertSame(610, $a['balanceMin']);
		$this->assertSame(600, $a['history'][0]['carryMin']);
		// nothing booked yet
		$b = Balance::account('2027-01-04', '2027-01-03', 2400, 31, 'BE', [], [], false, 25, ['2027-01-01' => 600]);
		$this->assertSame(600, $b['balanceMin']);
		$this->assertSame(600, $b['split']['accountBalanceMin']);
		// on 1 January itself the account ends on 31 December, the carry-over already counts
		$c = Balance::account('2026-12-01', '2026-12-31', 2400, 31, 'BE', $this->fullDays('2026-12-01', '2026-12-31'), [], true, 25, ['2027-01-01' => 600]);
		$this->assertSame(600, $c['balanceMin']);
		$this->assertSame('2027-01-01', $c['asOf']);
		$this->assertSame(['enabled' => true, 'accountPct' => 25, 'accountBalanceMin' => 600, 'payoutTotalMin' => 0], $c['split']);
		// the later of two years wins
		$d = Balance::account('2027-02-01', '2027-02-01', 2400, 31, 'BE', ['2027-02-01' => 480], [], false, 25, ['2027-01-01' => 60, '2026-01-01' => 900]);
		$this->assertSame(60, $d['balanceMin']);
	}

	public function testCarryOverWithOvertimeSplit(): void {
		$net = $this->fullDays('2026-12-01', '2027-01-08', ['2026-12-01' => 880, '2027-01-04' => 580]);
		$a = Balance::account('2026-12-01', '2027-01-08', 2400, 31, 'BE', $net, [], true, 25, ['2027-01-01' => 1000]);
		$jan = $a['history'][1];
		$this->assertSame($a['balanceMin'], 1000 + $jan['deltaMin']);
		$this->assertSame(1000 + $jan['accountMin'], $a['split']['accountBalanceMin']);
		$this->assertSame($jan['payoutMin'], $a['split']['payoutTotalMin']);
		$this->assertSame($a['balanceMin'], $a['split']['accountBalanceMin'] + $a['split']['payoutTotalMin']);
	}

	public function testFlexDayLowersTheBalanceOnlyOnWorkingDays(): void {
		$flex = [['id' => 1, 'kind' => 'flex', 'fromDay' => '2026-12-11', 'toDay' => '2026-12-11', 'minutes' => null]];
		// 30 h on Monday to Friday: the free Friday costs a day; 30 h on Monday to Thursday: Friday is free anyway
		$this->assertSame(-360, Balance::account('2026-12-11', '2026-12-11', 1800, 31, 'BE', [], $flex)['balanceMin']);
		$this->assertSame(0, Balance::account('2026-12-11', '2026-12-11', 1800, 15, 'BE', [], $flex)['balanceMin']);
		$this->assertSame(360, Balance::flexCost('2026-12-11', '2026-12-13', null, 1800, 31, []));
		$this->assertSame(0, Balance::flexCost('2026-12-11', '2026-12-13', null, 1800, 15, []));
		$this->assertSame(0, Balance::flexCost('2026-12-25', '2026-12-25', null, 2400, 31, ['2026-12-25' => 'christmas1']));
	}

	public function testFlexHoursAreNotDeductedTwice(): void {
		$flex = [['id' => 1, 'kind' => 'flex', 'fromDay' => '2026-12-10', 'toDay' => '2026-12-10', 'minutes' => 180]];
		// target 7:30, went home three hours early
		$this->assertSame(-180, Balance::account('2026-12-10', '2026-12-10', 2250, 31, 'BE', ['2026-12-10' => 270], $flex)['balanceMin']);
		$this->assertSame(180, Balance::flexCost('2026-12-10', '2026-12-10', 180, 2250, 31, []));
		$this->assertSame(['2026-12-10' => ['kind' => 'flex', 'id' => 1, 'minutes' => 180]], Balance::expandAbsences($flex, '2026-12-01', '2026-12-31'));
	}

	public function testFlexTakenShowsWhatReallyCameOff(): void {
		$h = ['kind' => 'flex', 'id' => 1, 'minutes' => 60];
		$this->assertSame(0, Balance::flexTaken($h, 450, 450), 'the whole target is booked');
		$this->assertSame(60, Balance::flexTaken($h, 450, 390));
		$this->assertSame(60, Balance::flexTaken($h, 450, 0), 'never more than asked for');
		$this->assertSame(450, Balance::flexTaken(['kind' => 'flex', 'id' => 1], 450, 0));
		$this->assertSame(0, Balance::flexTaken($h, 450, 500));
		$this->assertNull(Balance::flexTaken($h, 0, 0));
		$this->assertNull(Balance::flexTaken(['kind' => 'vacation', 'id' => 1], 450, 0));
		$this->assertNull(Balance::flexTaken(null, 450, 0));
		$flex = [['id' => 1, 'kind' => 'flex', 'fromDay' => '2026-12-14', 'toDay' => '2026-12-14', 'minutes' => 60]];
		$a = Balance::account('2026-12-14', '2026-12-14', 2250, 31, 'NW', ['2026-12-14' => 450], $flex);
		$this->assertSame(0, $a['balanceMin']);
		$this->assertSame(0, $a['history'][0]['flexMin']);
		$a = Balance::account('2026-12-14', '2026-12-14', 2250, 31, 'NW', ['2026-12-14' => 390], $flex);
		$this->assertSame(-60, $a['balanceMin']);
		$this->assertSame(60, $a['history'][0]['flexMin']);
	}
}
