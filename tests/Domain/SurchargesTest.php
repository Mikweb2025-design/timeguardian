<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\Csv;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Holidays;
use OCA\TimeGuardian\Domain\Surcharges;
use OCA\TimeGuardian\Domain\Tz;
use OCA\TimeGuardian\Service\ConfigService;
use OCA\TimeGuardian\Tests\TestCase;

final class SurchargesTest extends TestCase {
	private \DateTimeZone $tz;

	public function __construct() {
		$this->tz = new \DateTimeZone('Europe/Berlin');
	}

	/** $end may be 'HH:MM' of the next day when given as '+HH:MM' */
	private function e(string $day, string $start, string $end, int $pause = 0): array {
		$next = str_starts_with($end, '+');
		$t = Dates::parseHM(ltrim($end, '+')) + ($next ? 1440 : 0);
		return ['day' => $day, 'startTs' => Tz::wall($day, Dates::parseHM($start), $this->tz), 'endTs' => Tz::wall($day, $t, $this->tz), 'pauseMin' => $pause];
	}

	public function testDayShiftHasNoSurcharge(): void {
		$this->assertSame(Surcharges::zero(), Surcharges::entry($this->e('2026-11-25', '08:00', '16:30', 30), $this->tz, []));
		$this->assertSame(Surcharges::zero(), Surcharges::entry(['day' => '2026-11-25', 'startTs' => 1, 'endTs' => null, 'pauseMin' => 0], $this->tz, []), 'open entries count later');
	}

	public function testNightShiftAcrossMidnight(): void {
		// Wednesday 22:00 - Thursday 06:00: 22-24 and 4-6 at 25 %, 0-4 at 40 % (began before midnight)
		$x = Surcharges::entry($this->e('2026-11-25', '22:00', '+06:00'), $this->tz, []);
		$this->assertSame(240, $x['night25']);
		$this->assertSame(240, $x['night40']);
		$this->assertSame(0, $x['sunday']);
		// starting at 01:00 the same day: everything at 25 %
		$x = Surcharges::entry($this->e('2026-11-26', '01:00', '05:00'), $this->tz, []);
		$this->assertSame(240, $x['night25']);
		$this->assertSame(0, $x['night40']);
		// evening work after 20:00
		$this->assertSame(90, Surcharges::entry($this->e('2026-11-26', '14:00', '21:30'), $this->tz, [])['night25']);
	}

	public function testBreakIsTakenOffProportionally(): void {
		$x = Surcharges::entry($this->e('2026-11-25', '22:00', '+06:00', 60), $this->tz, []);
		$this->assertSame(210, $x['night25']);
		$this->assertSame(210, $x['night40']);
	}

	public function testSundayAndCarryIntoMonday(): void {
		// Sunday 2026-11-29 18:00 - Monday 02:00: Sunday 18-24 plus Monday 0-2 (began on Sunday)
		$x = Surcharges::entry($this->e('2026-11-29', '18:00', '+02:00'), $this->tz, []);
		$this->assertSame(480, $x['sunday']);
		$this->assertSame(240, $x['night25'], '20-24');
		$this->assertSame(120, $x['night40'], '0-2');
		// Monday morning alone is not Sunday work
		$this->assertSame(0, Surcharges::entry($this->e('2026-11-30', '00:30', '02:00'), $this->tz, [])['sunday']);
	}

	public function testHolidays(): void {
		$hol = Holidays::inRange('2026-01-01', '2026-12-31', 'BY');
		$this->assertSame(480, Surcharges::entry($this->e('2026-11-01', '08:00', '16:00'), $this->tz, $hol)['holiday125'], 'All Saints in Bavaria (a Sunday: holiday only)');
		$this->assertSame(0, Surcharges::entry($this->e('2026-11-01', '08:00', '16:00'), $this->tz, $hol)['sunday']);
		$this->assertSame(0, Surcharges::entry($this->e('2026-11-01', '08:00', '16:00'), $this->tz, Holidays::inRange('2026-01-01', '2026-12-31', 'BE'))['holiday125'], 'not a holiday in Berlin');
		$x = Surcharges::entry($this->e('2026-12-24', '10:00', '18:00'), $this->tz, $hol);
		$this->assertSame(240, $x['holiday150'], 'Christmas Eve from 14:00');
		$this->assertSame(480, Surcharges::entry($this->e('2026-12-25', '08:00', '16:00'), $this->tz, $hol)['holiday150']);
		$this->assertSame(480, Surcharges::entry($this->e('2026-05-01', '08:00', '16:00'), $this->tz, $hol)['holiday150']);
		$this->assertSame(120, Surcharges::entry($this->e('2026-12-31', '12:00', '16:00'), $this->tz, $hol)['holiday125'], 'New Year\'s Eve from 14:00');
	}

	public function testSumAndWageTypes(): void {
		$s = Surcharges::sum([$this->e('2026-11-25', '22:00', '+06:00'), $this->e('2026-11-29', '10:00', '12:00')], $this->tz, []);
		$this->assertSame(['night25' => 240, 'night40' => 240, 'sunday' => 120, 'holiday125' => 0, 'holiday150' => 0], $s);
		$wt = Surcharges::wageTypes(['work' => '1000', 'night25' => 'x', 'sick' => 42, 'bogus' => '1']);
		$this->assertSame('1000', $wt['work']);
		$this->assertSame('310', $wt['night25'], 'invalid values keep the default');
		$this->assertSame('42', $wt['sick']);
		$this->assertFalse(isset($wt['bogus']));
		$this->assertSame('7,50', Surcharges::hours(450));
	}

	public function testDatevRows(): void {
		$rows = Surcharges::datevRows(['payrollNo' => '0815', 'name' => 'Anna Weber', 'netMin' => 9630, 'overtimeMin' => -20, 'vacationDays' => 2, 'sickDays' => 0.5,
			'surcharges' => ['night25' => 90, 'night40' => 0, 'sunday' => 0, 'holiday125' => 0, 'holiday150' => 0]], [], ['work' => 'Arbeitszeit'], '2026-11');
		$this->assertSame([['0815', 'Anna Weber', '100', 'Arbeitszeit', '160,50', '', '11/2026'], ['0815', 'Anna Weber', '310', 'night25', '1,50', '', '11/2026'],
			['0815', 'Anna Weber', '400', 'vacation', '', '2', '11/2026'], ['0815', 'Anna Weber', '410', 'sick', '', '0,5', '11/2026']], $rows, 'no overtime row for a negative delta, no zero rows');
		$csv = Csv::build(Surcharges::DATEV_HEAD, $rows, false, ';');
		$this->assertStringContainsString("Personalnummer;Name;Lohnart;Bezeichnung;Stunden;Tage;Abrechnungsmonat\r\n0815;Anna Weber;100;Arbeitszeit;160,50;;11/2026", $csv);
		$this->assertSame('"a;b"', Csv::cell('a;b', ';'));
		$this->assertSame('a,b', Csv::cell('a,b', ';'));
	}

	public function testPersonnelNumbers(): void {
		$this->assertSame('0815', ConfigService::validPayrollNo('0815'));
		$this->assertSame('A-12/3', ConfigService::validPayrollNo(' A-12/3 '));
		$this->assertSame('42', ConfigService::validPayrollNo(42));
		$this->assertSame('', ConfigService::validPayrollNo(null), 'null clears');
		$this->assertSame('', ConfigService::validPayrollNo(''));
		foreach (['=1+1', 'a b', str_repeat('1', 21), '-12', [1], true] as $bad) {
			$this->assertNull(ConfigService::validPayrollNo($bad), json_encode($bad));
		}
	}
}
