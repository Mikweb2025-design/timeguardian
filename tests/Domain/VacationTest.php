<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\Holidays;
use OCA\TimeGuardian\Domain\Vacation;
use OCA\TimeGuardian\Tests\TestCase;

final class VacationTest extends TestCase {
	public function testRoundingAfterBUrlG(): void {
		$this->assertSame(17, Vacation::round(16.8));
		$this->assertSame(13, Vacation::round(12.5), 'half a day rounds up');
		$this->assertSame(12, Vacation::round(12.49));
		$this->assertSame(0, Vacation::round(0.2));
		$this->assertSame(30, Vacation::round(30.0));
	}

	public function testFullMonths(): void {
		$this->assertSame(12, Vacation::months(2026, null, null));
		$this->assertSame(12, Vacation::months(2026, '2025-06-01', null), 'joined earlier');
		$this->assertSame(9, Vacation::months(2026, '2026-03-15', null), 'April to December');
		$this->assertSame(10, Vacation::months(2026, '2026-03-01', null), 'joined on the first: March counts');
		$this->assertSame(6, Vacation::months(2026, null, '2026-06-30'), 'left at the end of June');
		$this->assertSame(5, Vacation::months(2026, null, '2026-06-29'), 'June not complete');
		$this->assertSame(3, Vacation::months(2026, '2026-04-01', '2026-06-30'));
		$this->assertSame(0, Vacation::months(2026, '2027-01-01', null), 'not yet employed');
		$this->assertSame(0, Vacation::months(2026, null, '2025-12-31'), 'already gone');
	}

	public function testEntitlementProRataAndPartTime(): void {
		$full = Vacation::entitlement(2026, 30, null, 31, null, null);
		$this->assertSame(['days' => 30, 'fullYear' => 30, 'months' => 12, 'basis' => 'default'], $full);
		$this->assertSame(18, Vacation::entitlement(2026, 30, null, 0b0000111, null, null)['days'], 'Mo-We: 3/5 of 30');
		$this->assertSame(24, Vacation::entitlement(2026, 30, null, 0b0001111, null, null)['days'], '4 days: 24');
		$this->assertSame(17, Vacation::entitlement(2026, 28, null, 0b0000111, null, null)['days'], '16.8 rounds up to 17');
		$this->assertSame(36, Vacation::entitlement(2026, 30, null, 0b0111111, null, null)['days'], '6 day week');
		$this->assertSame(23, Vacation::entitlement(2026, 30, null, 31, '2026-03-15', null)['days'], '9/12 of 30 = 22.5 -> 23');
		$this->assertSame(15, Vacation::entitlement(2026, 30, null, 31, null, '2026-06-30')['days']);
		$this->assertSame(9, Vacation::entitlement(2026, 30, null, 0b0000111, '2026-07-01', null)['days'], 'part time and pro rata: 18 * 6/12');
		$own = Vacation::entitlement(2026, 30, 20, 0b0000111, null, null);
		$this->assertSame(20, $own['days'], 'a personal value is not scaled again');
		$this->assertSame('person', $own['basis']);
		$this->assertSame(10, Vacation::entitlement(2026, 30, 20, 0b0000111, '2026-07-01', null)['days'], 'but pro rata applies');
	}

	public function testCompanyDefaultIsScaledForPartTime(): void {
		// reported issue: 24 days in the company default with a 4-day week -> 19 days, not 24
		$e = Vacation::entitlement(2026, 24, null, 0b0001111, null, null);
		$this->assertSame(19, $e['days']);
		$this->assertSame(19, $e['fullYear']);
		$this->assertSame('default', $e['basis']);
	}

	public function testWorkingDaysSkipWeekendsAndHolidays(): void {
		$hol = Holidays::forYear(2026, 'BY');
		// Mon 28.12. - Fri 08.01.2027 crosses the year; here only 2026 part: 28.-31.12 = 4 days
		$this->assertSame(4, Vacation::workingDays('2026-12-28', '2026-12-31', 31, $hol));
		// Easter week 2026: Mo 30.3. - Mo 6.4.: Good Friday 3.4. and Easter Monday 6.4. are holidays -> 4 days
		$this->assertSame(4, Vacation::workingDays('2026-03-30', '2026-04-06', 31, $hol));
		// 6.1. Epiphany only in BY/BW/ST
		$this->assertSame(4, Vacation::workingDays('2026-01-05', '2026-01-09', 31, Holidays::forYear(2026, 'BY')));
		$this->assertSame(5, Vacation::workingDays('2026-01-05', '2026-01-09', 31, Holidays::forYear(2026, 'BE')));
		$this->assertSame(2, Vacation::workingDays('2026-01-05', '2026-01-09', 0b0000101, []), 'Mo + We only');
		$this->assertSame(0, Vacation::workingDays('2026-01-10', '2026-01-09', 31, []));
	}

	public function testUsageSplitsTakenPlannedPending(): void {
		$abs = [
			['fromDay' => '2026-02-02', 'toDay' => '2026-02-06', 'status' => 'approved'],   // 5, before expiry
			['fromDay' => '2026-07-13', 'toDay' => '2026-07-24', 'status' => 'approved'],   // 10, after today
			['fromDay' => '2026-05-11', 'toDay' => '2026-05-12', 'status' => 'pending'],    // 2
			['fromDay' => '2026-05-18', 'toDay' => '2026-05-19', 'status' => 'rejected'],   // ignored
			['fromDay' => '2025-12-29', 'toDay' => '2026-01-02', 'status' => 'approved'],   // 2026 part: 1.1. holiday, 2.1. = 1
		];
		$hol = Holidays::forYear(2026, 'BE');
		$u = Vacation::usage(2026, $abs, 31, $hol, '2026-06-01', '2026-03-31');
		$this->assertSame(['taken' => 6, 'planned' => 10, 'pending' => 2, 'byExpiry' => 6], $u);
		$u25 = Vacation::usage(2025, $abs, 31, Holidays::forYear(2025, 'BE'), '2026-06-01', '2025-03-31');
		$this->assertSame(3, $u25['taken'], '29.-31.12.2025');
	}

	public function testCarryOverExpires(): void {
		$u = ['taken' => 3, 'planned' => 10, 'pending' => 2, 'byExpiry' => 3];
		// before 31 March: the 5 carried days are still there, 2 at risk
		$a = Vacation::account(2026, 30, 5, $u, '2026-03-01', '2026-03-31');
		$this->assertSame(3, $a['carryUsed']);
		$this->assertSame(0, $a['carryExpired']);
		$this->assertSame(2, $a['carryAtRisk']);
		$this->assertSame(30 + 5 - 13, $a['remaining']);
		$this->assertSame(30 + 5 - 13 - 2, $a['remainingAfterPending']);
		// after 31 March: the 2 unused carried days are gone
		$b = Vacation::account(2026, 30, 5, $u, '2026-04-01', '2026-03-31');
		$this->assertSame(2, $b['carryExpired']);
		$this->assertSame(0, $b['carryAtRisk']);
		$this->assertSame(30 + 5 - 2 - 13, $b['remaining']);
		// no expiry configured
		$c = Vacation::account(2026, 30, 5, $u, '2026-12-01', null);
		$this->assertSame(0, $c['carryExpired']);
		$this->assertSame(5, $c['carryUsed']);
		$this->assertTrue(Vacation::exceeds($b, 19));
		$this->assertFalse(Vacation::exceeds($b, 18));
	}

	public function testExpiryDayAndValidation(): void {
		$this->assertSame('2026-03-31', Vacation::expiryDay(2026, '03-31'));
		$this->assertNull(Vacation::expiryDay(2026, ''));
		$this->assertSame('2028-02-29', Vacation::expiryDay(2028, '02-29'));
		$this->assertSame('2026-02-28', Vacation::expiryDay(2026, '02-29'));
		$this->assertTrue(Vacation::validExpiry('03-31'));
		$this->assertTrue(Vacation::validExpiry(''));
		$this->assertTrue(Vacation::validExpiry('02-29'));
		$this->assertFalse(Vacation::validExpiry('02-30'));
		$this->assertFalse(Vacation::validExpiry('3-31'));
		$this->assertFalse(Vacation::validExpiry(331));
	}

	public function testLedgerCarriesRemainderIntoNextYear(): void {
		$hol = Holidays::inRange('2025-01-01', '2026-12-31', 'BE');
		$abs = [
			['fromDay' => '2025-08-04', 'toDay' => '2025-08-29', 'status' => 'approved'],  // 20 days in 2025
			['fromDay' => '2026-03-02', 'toDay' => '2026-03-04', 'status' => 'approved'],  // 3 days before expiry
			['fromDay' => '2026-08-03', 'toDay' => '2026-08-07', 'status' => 'approved'],  // 5 days later
		];
		$years = [2025 => ['entitlement' => 30, 'carryOverride' => null], 2026 => ['entitlement' => 30, 'carryOverride' => null]];
		$l = Vacation::ledger($years, $abs, 31, $hol, '2026-06-01', '03-31');
		$this->assertSame(10, $l[2025]['remaining'], '30 - 20');
		$this->assertSame(10, $l[2026]['carry'], 'carried into 2026');
		$this->assertSame(3, $l[2026]['carryUsed']);
		$this->assertSame(7, $l[2026]['carryExpired'], 'expired on 31 March');
		$this->assertSame(30 + 10 - 7 - 8, $l[2026]['remaining']);
		// manual carry-over set by a manager wins
		$years[2026]['carryOverride'] = 2;
		$m = Vacation::ledger($years, $abs, 31, $hol, '2026-06-01', '03-31');
		$this->assertSame(2, $m[2026]['carry']);
		$this->assertSame(0, $m[2026]['carryExpired']);
		$this->assertSame(30 + 2 - 8, $m[2026]['remaining']);
		// overdrawn year carries nothing (no negative carry)
		$over = Vacation::ledger([2025 => ['entitlement' => 10, 'carryOverride' => null], 2026 => ['entitlement' => 30, 'carryOverride' => null]], $abs, 31, $hol, '2026-06-01', '03-31');
		$this->assertSame(-10, $over[2025]['remaining']);
		$this->assertSame(0, $over[2026]['carry']);
	}
}
