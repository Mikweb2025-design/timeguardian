<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Headroom;
use OCA\TimeGuardian\Domain\Tz;
use OCA\TimeGuardian\Tests\TestCase;

final class HeadroomTest extends TestCase {
	private function entry(string $day, int $s, ?int $e, int $pause = 0): array {
		$tz = Tz::zone(null);
		return ['day' => $day, 'startTs' => Tz::wall($day, $s, $tz), 'endTs' => $e === null ? null : Tz::wall($day, $e, $tz), 'pauseMin' => $pause];
	}

	/** Monday to Friday, $net minutes from 8:00 with 45 min break */
	private function weeks(string $monday, int $n, int $net): array {
		$out = [];
		for ($w = 0; $w < $n; $w++) {
			for ($i = 0; $i < 5; $i++) {
				$out[] = $this->entry(Dates::add($monday, 7 * $w + $i), 480, 525 + $net, 45);
			}
		}
		return $out;
	}

	private function model(string $today, int $now, array $in = []): array {
		$tz = Tz::zone(null);
		return Headroom::model($in + ['nowTs' => Tz::wall($today, $now, $tz), 'tz' => $tz, 'weeklyMin' => 2400, 'mask' => 31, 'entryDay' => null, 'exitDay' => null,
			'state' => 'none', 'sinceTs' => null, 'pauseSinceTs' => null, 'entries' => [], 'holidays' => [], 'absences' => []]);
	}

	private function past(array $m, string $day): array {
		return $m['past'][Dates::diff($m['pastFrom'], $day)];
	}

	public function testSharedVectors(): void {
		$v = $this->vectors('headroom');
		foreach ($v['windowStart'] as [$day, $win, $want]) {
			$this->assertSame($want, Headroom::windowStart($day, $win), "$day $win");
		}
		foreach ($v['limit'] as $c) {
			$this->assertSame(['cap' => $c['cap'], 'rule' => $c['rule']], Headroom::limit($c['surplus'], $c['allow'], $c['span'], $c['win']), json_encode($c));
		}
	}

	public function testNobodyHasBookedYet(): void {
		$m = $this->model('2027-01-04', 540);
		$this->assertNull($m['first']);
		$this->assertSame(Headroom::PAST_DAYS, count($m['past']));
		$this->assertSame([0, 0, 'x', 0], $m['past'][5]);
		$this->assertSame(15, count($m['days']));
		$this->assertSame('none', Headroom::summary($m)['level']);
		$this->assertNull(Headroom::summary($m)['avgMin']);
	}

	public function testEveryDayIsClassified(): void {
		$m = $this->model('2026-12-30', 420, [
			'entries' => array_merge($this->weeks('2026-11-02', 3, 480), [$this->entry('2026-11-28', 480, 720), $this->entry('2026-12-14', 480, 660), $this->entry('2026-12-15', 480, null), $this->entry('2026-12-25', 600, 720), $this->entry('2026-12-20', 600, 720)]),
			'holidays' => ['2026-12-25' => 'christmas1'],
			'absences' => [
				['id' => 1, 'kind' => 'vacation', 'fromDay' => '2026-11-30', 'toDay' => '2026-12-04', 'status' => 'approved'],
				['id' => 2, 'kind' => 'sick', 'fromDay' => '2026-12-14', 'toDay' => '2026-12-14', 'status' => 'approved'],
				['id' => 3, 'kind' => 'flex', 'fromDay' => '2026-12-16', 'toDay' => '2026-12-16', 'status' => 'approved'],
				['id' => 4, 'kind' => 'trip', 'fromDay' => '2026-12-17', 'toDay' => '2026-12-17', 'status' => 'approved'],
				['id' => 5, 'kind' => 'vacation', 'fromDay' => '2026-12-31', 'toDay' => '2026-12-31', 'status' => 'pending'],
				['id' => 6, 'kind' => 'vacation', 'fromDay' => '2026-12-18', 'toDay' => '2026-12-18', 'status' => 'rejected'],
			],
		]);
		$this->assertSame([0, 0, 'x', 0], $this->past($m, '2026-10-30'));
		$this->assertSame([480, 480, 'w', 1], $this->past($m, '2026-11-03'));
		$this->assertSame([0, 480, 'w', 0], $this->past($m, '2026-11-07'), 'a free Saturday balances');
		$this->assertSame([0, 0, 's', 0], $this->past($m, '2026-11-08'));
		$this->assertSame([0, 0, 'm', 0], $this->past($m, '2026-11-24'), 'nothing booked: unknown, not free');
		$this->assertSame([240, 480, 'w', 1], $this->past($m, '2026-11-28'));
		$this->assertSame([0, 0, 'a', 0], $this->past($m, '2026-12-01'));
		$this->assertSame([0, 0, 'a', 0], $this->past($m, '2026-12-05'), 'the Saturday of a whole week off belongs to the vacation');
		$this->assertSame([180, 180, 'a', 1], $this->past($m, '2026-12-14'), 'ill after three hours: neutral');
		$this->assertSame('m', $this->past($m, '2026-12-15')[2], 'forgotten clock-out');
		$this->assertSame([0, 480, 'w', 0], $this->past($m, '2026-12-16'), 'flex time balances');
		$this->assertSame([0, 0, 'a', 0], $this->past($m, '2026-12-17'), 'trip without booking is unknown');
		$this->assertSame('m', $this->past($m, '2026-12-18')[2]);
		$this->assertSame([480, 0], array_slice([$this->past($m, '2026-12-19')[1], $this->past($m, '2026-12-20')[1]], 0));
		$this->assertSame([120, 0, 's', 1], $this->past($m, '2026-12-20'));
		$this->assertSame([120, 0, 'h', 1], $this->past($m, '2026-12-25'));
		$this->assertSame('vacation', $m['days'][1]['requested']);
		$this->assertSame('work', $m['days'][1]['kind']);
	}

	public function testRunningDayUsesTheClockOutCalculator(): void {
		$m = $this->model('2027-01-05', 840, ['state' => 'working', 'sinceTs' => Tz::wall('2027-01-05', 765, Tz::zone(null)),
			'entries' => [$this->entry('2027-01-05', 480, 720), $this->entry('2027-01-05', 765, null)]]);
		$t = $m['days'][0];
		$this->assertSame(['running', 315, 45, 480, 765, false], [$t['state'], $t['net'], $t['pause'], $t['start'], $t['blockStart'], $t['onPause']]);
		// two bookings without a real gap are one stretch
		$m = $this->model('2027-01-05', 840, ['state' => 'working', 'sinceTs' => Tz::wall('2027-01-05', 730, Tz::zone(null)),
			'entries' => [$this->entry('2027-01-05', 480, 720), $this->entry('2027-01-05', 730, null)]]);
		$this->assertSame(480, $m['days'][0]['blockStart']);
		// a break noted as minutes only: nobody knows when it was
		$m = $this->model('2027-01-05', 840, ['state' => 'working', 'sinceTs' => Tz::wall('2027-01-05', 720, Tz::zone(null)),
			'entries' => [$this->entry('2027-01-05', 480, 720, 30), $this->entry('2027-01-05', 720, null)]]);
		$this->assertNull($m['days'][0]['blockStart']);
	}

	public function testNightShiftOverMidnightStaysOnItsDay(): void {
		$tz = Tz::zone(null);
		$m = $this->model('2027-01-06', 120, ['state' => 'working', 'sinceTs' => Tz::wall('2027-01-05', 1320, $tz), 'entries' => [$this->entry('2027-01-05', 1320, null)]]);
		$this->assertSame(['2027-01-05', 1560, 240], [$m['anchor'], $m['nowMin'], $m['days'][0]['net']]);
		$this->assertSame('2027-01-06', $m['days'][1]['day']);
		// a project switch after midnight starts a new booking, but not a new shift
		$rows = Headroom::rows([$this->entry('2027-01-06', 30, 360), $this->entry('2027-01-05', 1320, 1470)], $tz);
		$this->assertSame(['2027-01-05', '2027-01-05'], array_column($rows, 'day'));
		$this->assertSame(1800, $rows[1]['endMin']);
		// 14 hours later it is a forgotten clock-out
		$m = $this->model('2027-01-06', 720, ['state' => 'working', 'entries' => [$this->entry('2027-01-05', 1320, null)]]);
		$this->assertSame('2027-01-06', $m['anchor']);
		$this->assertSame('m', $this->past($m, '2027-01-05')[2]);
	}

	public function testSaturdayNightReachesIntoSunday(): void {
		$m = $this->model('2027-01-12', 420, ['entries' => [$this->entry('2027-01-09', 1320, 1800)]]);
		$this->assertSame([480, 480, 'w', 1], $this->past($m, '2027-01-09'));
		$this->assertSame([0, 0, 's', 1], $this->past($m, '2027-01-10'));
	}

	public function testClockChange(): void {
		$tz = Tz::zone(null);
		$this->assertSame(['len' => 1380, 'dst' => ['at' => 120, 'by' => 60]], Headroom::dayLength('2027-03-28', $tz));
		$this->assertSame(['len' => 1500, 'dst' => ['at' => 180, 'by' => -60]], Headroom::dayLength('2026-10-25', $tz));
		$this->assertSame(['len' => 1440, 'dst' => null], Headroom::dayLength('2027-01-01', $tz));
		// 22:00 to 6:00 in the spring night is seven hours
		$m = $this->model('2027-03-30', 420, ['entries' => [$this->entry('2027-03-27', 1320, 1800)]]);
		$this->assertSame(420, $this->past($m, '2027-03-27')[0]);
	}

	public function testNightWorkersGetTheShortPeriod(): void {
		$e = [];
		for ($i = 1; $i <= 48; $i++) {
			$e[] = $this->entry(Dates::add('2027-01-04', -2 * $i), 1320, 1800);
		}
		$m = $this->model('2027-01-04', 420, ['entries' => $e]);
		$this->assertSame([48, '4w'], [$m['nights'], $m['window']]);
		$this->assertSame(0, Headroom::nights([['day' => '2027-01-04', 'startMin' => 1080, 'endMin' => 1500, 'pauseMin' => 0]]), 'exactly two hours is no night work');
		$this->assertSame(1, Headroom::nights([['day' => '2027-01-04', 'startMin' => 210, 'endMin' => 700, 'pauseMin' => 0]]), 'early shift from 3:30');
	}

	public function testSummaryNeedsAndReasons(): void {
		$calm = Headroom::summary($this->model('2026-12-28', 420, ['entries' => $this->weeks('2026-06-29', 26, 480)]));
		$this->assertSame(['ok', [], 600, 399], [$calm['level'], $calm['reasons'], $calm['capMin'], $calm['avgMin']]);
		$busy = Headroom::summary($this->model('2026-12-28', 420, ['entries' => $this->weeks('2026-06-29', 26, 585)]));
		$this->assertSame(['now', 'avg', 480, 487], [$busy['level'], $busy['reasons'][0], $busy['capMin'], $busy['avgMin']]);
		$new = Headroom::summary($this->model('2026-12-28', 420, ['entries' => $this->weeks('2026-12-14', 2, 600)]));
		$this->assertSame([600, null], [$new['capMin'], $new['avgMin']], 'two weeks are too few for an average');
		$rest = Headroom::summary($this->model('2026-12-29', 480, ['state' => 'working', 'entries' => [$this->entry('2026-12-28', 900, 1380), $this->entry('2026-12-29', 420, null)]]));
		$this->assertContains('rest', $rest['reasons']);
		$near = Headroom::summary($this->model('2026-12-29', 1065, ['state' => 'working', 'entries' => [$this->entry('2026-12-29', 480, 720), $this->entry('2026-12-29', 750, null)]]));
		$this->assertSame(['now', ['near'], 45], [$near['level'], $near['reasons'], $near['leftMin']]);
	}
}
