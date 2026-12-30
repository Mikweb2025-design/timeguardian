<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\Elastic;
use OCA\TimeGuardian\Tests\TestCase;

class ElasticTest extends TestCase {
	private function row(string $day, int $s, ?int $e, int $p = 0): array {
		return ['day' => $day, 'startMin' => $s, 'endMin' => $e, 'pauseMin' => $p];
	}

	private function week(array $in = []): array {
		return Elastic::week($in + ['monday' => '2026-12-28', 'today' => '2026-12-28', 'nowMin' => 420, 'weeklyMin' => 2400, 'mask' => 31,
			'entryDay' => null, 'exitDay' => null, 'pauseSinceMin' => null, 'rows' => [], 'holidays' => [], 'absences' => []]);
	}

	public function testByDayJoinsBlocksAndCountsTheGapAsBreak(): void {
		$d = Elastic::byDay([$this->row('2026-12-01', 480, 720), $this->row('2026-12-01', 765, 1020, 10)])['2026-12-01'];
		$this->assertSame([480, 1020, 485, 55, false], [$d['start'], $d['end'], $d['net'], $d['pause'], $d['open']]);
		$this->assertSame([], Elastic::byDay([]));
		$this->assertTrue(Elastic::byDay([$this->row('2026-12-01', 480, null)])['2026-12-01']['open']);
	}

	public function testUsualDayNeedsEnoughBookings(): void {
		$none = Elastic::usual([], '2026-12-28');
		$this->assertSame(['start' => 510, 'pause' => 0, 'source' => 'default'], $none['week'][0]);
		$rows = [];
		foreach (['2026-12-07', '2026-12-14', '2026-12-21'] as $d) {
			$rows[] = $this->row($d, 420, 930, 30);
		}
		$rows[] = $this->row('2026-12-22', 600, 1110, 45);
		$rows[] = $this->row('2026-12-23', 605, 1110, 45);
		$u = Elastic::usual(Elastic::byDay($rows), '2026-12-28');
		$this->assertSame(5, $u['days']);
		$this->assertSame(['start' => 420, 'pause' => 30, 'source' => 'weekday'], $u['week'][0]);
		$this->assertSame('all', $u['week'][4]['source']);
		$this->assertSame(420, $u['week'][4]['start']);
	}

	public function testHolidayAbsenceFlexAndPendingAcrossNewYear(): void {
		$w = $this->week([
			'holidays' => ['2027-01-01' => 'new_year'],
			'absences' => [
				['kind' => 'vacation', 'fromDay' => '2026-12-28', 'toDay' => '2026-12-28', 'status' => 'approved'],
				['kind' => 'flex', 'fromDay' => '2026-12-29', 'toDay' => '2026-12-29', 'status' => 'approved'],
				['kind' => 'vacation', 'fromDay' => '2026-12-30', 'toDay' => '2026-12-30', 'status' => 'pending'],
				['kind' => 'sick', 'fromDay' => '2026-12-31', 'toDay' => '2026-12-31', 'status' => 'rejected'],
			],
		]);
		$this->assertSame(['absence', 'flex', 'work', 'work', 'holiday', 'off', 'off'], array_column($w['days'], 'kind'));
		$this->assertSame('vacation', $w['days'][2]['requested']);
		$this->assertSame(0, $w['days'][4]['soll']);
		$this->assertSame(480, $w['days'][2]['soll']);
	}

	public function testDoneRunningAndForgottenDays(): void {
		$w = $this->week(['today' => '2026-12-30', 'nowMin' => 780, 'pauseSinceMin' => 750, 'rows' => [
			$this->row('2026-12-27', 600, 1400), $this->row('2026-12-28', 480, 1000, 30), $this->row('2026-12-29', 480, null), $this->row('2026-12-30', 450, null),
		]]);
		$this->assertSame(['done', 490, false], [$w['days'][0]['state'], $w['days'][0]['net'], $w['days'][0]['missing']]);
		$this->assertSame(['done', 0, true], [$w['days'][1]['state'], $w['days'][1]['net'], $w['days'][1]['missing']]);
		$this->assertSame(['running', 300, 450, 30], [$w['days'][2]['state'], $w['days'][2]['net'], $w['days'][2]['start'], $w['days'][2]['pause']]);
		$this->assertSame('open', $w['days'][3]['state']);
		$this->assertSame(-40, $w['prevEndMin']);
	}

	public function testNoBookingBeforeTheFirstOneIsNotMissing(): void {
		$w = $this->week(['today' => '2026-12-31', 'rows' => [$this->row('2026-12-30', 480, 1000, 30)]]);
		$this->assertSame([false, false, false], [$w['days'][0]['missing'], $w['days'][1]['missing'], $w['days'][2]['missing']]);
	}

	public function testBeforeEntryNothingIsDueAndPartTimeUsesTheMask(): void {
		$w = $this->week(['entryDay' => '2026-12-30', 'mask' => 1 | 4 | 16, 'weeklyMin' => 1440]);
		$this->assertSame([0, 0, 480, 0, 480], array_slice(array_column($w['days'], 'soll'), 0, 5));
	}

	public function testWindowFollowsTheUsualStartAndStaysInTheDay(): void {
		$this->assertSame(['earliest' => 450, 'latest' => 1170], $this->week()['window']);
		$late = Elastic::window([['kind' => 'work', 'state' => 'open', 'usualStart' => 1320]]);
		$this->assertSame(['earliest' => 720, 'latest' => 1440], $late);
		$this->assertTrue(Elastic::MAX_WINDOW === 780);
	}

	public function testFlexHoursShortenTheDay(): void {
		$a = ['kind' => 'flex', 'fromDay' => '2026-12-29', 'toDay' => '2026-12-29', 'minutes' => 180];
		$w = $this->week(['absences' => [$a + ['status' => 'approved']]]);
		$this->assertSame(['work', 300, 180], [$w['days'][1]['kind'], $w['days'][1]['soll'], $w['days'][1]['flexMin']]);
		$p = $this->week(['absences' => [$a + ['status' => 'pending']]]);
		$this->assertSame([480, 0, 'flex'], [$p['days'][1]['soll'], $p['days'][1]['flexMin'], $p['days'][1]['requested']]);
	}
}
