<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\Anomalies;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Tz;
use OCA\TimeGuardian\Tests\TestCase;

final class AnomaliesTest extends TestCase {
	private \DateTimeZone $tz;
	private int $id = 1;

	public function __construct() {
		$this->tz = new \DateTimeZone('Europe/Berlin');
	}

	private function e(string $day, string $start, ?string $end, int $pause = 0): array {
		$s = Dates::parseHM($start);
		$t = $end === null ? null : Dates::parseHM($end);
		return ['id' => $this->id++, 'day' => $day, 'startTs' => Tz::wall($day, $s, $this->tz), 'endTs' => $t === null ? null : Tz::wall($day, $t, $this->tz), 'pauseMin' => $pause];
	}

	/** four weeks of normal Mon-Fri days 08:00-16:30 with 30 min break, ending the day before $today */
	private function history(string $today, int $weeks = 4): array {
		$out = [];
		for ($d = Dates::add($today, -7 * $weeks); $d < $today; $d = Dates::add($d, 1)) {
			if (Dates::dow($d) < 5) {
				$out[] = $this->e($d, '08:00', '16:30', 30);
			}
		}
		return $out;
	}

	private function opts(string $today, string $nowHM, array $extra = []): array {
		return $extra + ['today' => $today, 'now' => Tz::wall($today, Dates::parseHM($nowHM), $this->tz), 'tz' => $this->tz, 'conf' => ['weeklyMin' => 2400, 'daysMask' => 31], 'firstDay' => null];
	}

	private function kinds(array $r): array {
		return array_map(fn ($x) => $x['kind'], $r);
	}

	public function testRequiredBreak(): void {
		$this->assertSame(0, Anomalies::requiredBreak(360));
		$this->assertSame(30, Anomalies::requiredBreak(361));
		$this->assertSame(30, Anomalies::requiredBreak(570), '9 h net after 30 min');
		$this->assertSame(45, Anomalies::requiredBreak(571));
		$this->assertSame(null, Anomalies::median([]));
		$this->assertSame(3, Anomalies::median([5, 1, 3]));
		$this->assertSame(2, Anomalies::median([4, 1, 2, 3]), 'lower middle');
	}

	public function testCleanHistoryHasNoSuggestions(): void {
		$today = '2026-11-26'; // Thursday
		$this->assertSame([], Anomalies::detect($this->history($today), $this->opts($today, '07:00', ['firstDay' => '2026-10-29'])));
	}

	public function testTypicalTimesPerWeekday(): void {
		$today = '2026-11-26';
		$h = $this->history($today);
		$h[] = $this->e('2026-11-24', '07:00', '19:00', 45); // one odd Tuesday does not move the median
		$typ = Anomalies::typical($h, $this->tz, 0);
		$this->assertSame(480, $typ['startMin']);
		$this->assertSame(990, $typ['endMin']);
		$this->assertSame(4, $typ['samples']);
		$this->assertSame(null, Anomalies::typical([], $this->tz, 0)['endMin']);
	}

	public function testForgottenClockOutYesterdayUsesUsualEnd(): void {
		$today = '2026-11-26';
		$h = $this->history(Dates::add($today, -1));
		$open = $this->e('2026-11-25', '07:45', null);
		$h[] = $open;
		$r = Anomalies::detect($h, $this->opts($today, '08:00'));
		$this->assertSame(['forgot_out'], $this->kinds($r));
		$x = $r[0];
		$this->assertSame('correction', $x['mode'], 'an open entry can only be closed by a correction');
		$this->assertSame($open['id'], $x['entryId']);
		$this->assertSame(['end' => '16:30', 'pauseMin' => 30], $x['fix'], 'usual end of a Wednesday, break § 4');
		$this->assertSame('07:45', $x['facts']['startHM']);
		$this->assertSame(true, $x['facts']['usual']);
	}

	public function testForgottenClockOutWithoutHistoryUsesTargetAndCapsAtTenHours(): void {
		$today = '2026-11-26';
		$open = $this->e('2026-11-24', '06:00', null);
		$r = Anomalies::detect([$open], $this->opts($today, '09:00'));
		$this->assertSame('forgot_out', $r[0]['kind']);
		$this->assertSame(['end' => '14:30', 'pauseMin' => 30], $r[0]['fix'], '8 h target + 30 min break');
		// a 12 h weekly target day would exceed 10 h net: capped
		$r = Anomalies::detect([$open], $this->opts($today, '09:00', ['conf' => ['weeklyMin' => 3600, 'daysMask' => 31]]));
		$this->assertSame(['end' => '16:45', 'pauseMin' => 45], $r[0]['fix'], '10 h net + 45 min');
		$this->assertTrue($r[0]['facts']['netMin'] <= 600);
	}

	public function testRunningTwelveHoursToday(): void {
		$today = '2026-11-26';
		$h = $this->history($today);
		$h[] = $this->e($today, '05:00', null);
		$this->assertSame([], Anomalies::detect($h, $this->opts($today, '16:59')), 'under 12 h: still a normal day');
		$r = Anomalies::detect($h, $this->opts($today, '17:00'));
		$this->assertSame(['forgot_out'], $this->kinds($r));
		$this->assertSame('15:45', $r[0]['fix']['end'], 'capped at 10 h net, never the usual end when that is later');
		$this->assertSame(45, $r[0]['fix']['pauseMin']);
	}

	public function testForgottenEndNeverInTheFuture(): void {
		$today = '2026-11-26';
		$h = $this->history($today);
		$h[] = $this->e($today, '00:30', null);
		$r = Anomalies::detect($h, $this->opts($today, '12:40'));
		$this->assertSame('forgot_out', $r[0]['kind']);
		$this->assertTrue(Dates::parseHM($r[0]['fix']['end']) <= 760, 'end ' . $r[0]['fix']['end']);
	}

	public function testMissingBreak(): void {
		$today = '2026-11-26';
		$h = $this->history($today);
		$bad = $this->e('2026-11-25', '08:00', '16:00', 10); // 7 h 50 net, 10 min break
		$h = array_values(array_filter($h, fn ($e) => $e['day'] !== '2026-11-25'));
		$h[] = $bad;
		$r = Anomalies::detect($h, $this->opts($today, '07:00'));
		$this->assertSame(['missing_break'], $this->kinds($r));
		$this->assertSame('edit', $r[0]['mode'], 'within the 7 day edit window');
		$this->assertSame(['pauseMin' => 30], $r[0]['fix']);
		$this->assertSame(20, $r[0]['facts']['addMin']);
		// older than 7 days: a correction request instead
		$old = $this->e('2026-11-16', '07:00', '17:30', 30); // 10 h net, needs 45
		$h = array_values(array_filter($this->history($today), fn ($e) => $e['day'] !== '2026-11-16'));
		$h[] = $old;
		$r = Anomalies::detect($h, $this->opts($today, '07:00'));
		$this->assertSame('missing_break', $r[0]['kind']);
		$this->assertSame('correction', $r[0]['mode']);
		$this->assertSame(['pauseMin' => 45], $r[0]['fix']);
	}

	public function testGapBetweenBlocksCountsAsBreak(): void {
		$today = '2026-11-26';
		$h = array_values(array_filter($this->history($today), fn ($e) => $e['day'] !== '2026-11-25'));
		$h[] = $this->e('2026-11-25', '08:00', '12:00');
		$h[] = $this->e('2026-11-25', '12:30', '16:30');
		$this->assertSame([], Anomalies::detect($h, $this->opts($today, '07:00')));
	}

	public function testDoubleScan(): void {
		$today = '2026-11-26';
		$h = $this->history($today);
		$h[] = $this->e('2026-11-25', '16:31', '16:32');
		$h[] = $this->e('2026-11-10', '16:31', '16:32'); // too old to delete
		$r = Anomalies::detect($h, $this->opts($today, '07:00'));
		$this->assertSame(['double_scan'], $this->kinds($r));
		$this->assertSame('delete', $r[0]['mode']);
		$this->assertSame('16:31', $r[0]['facts']['startHM']);
	}

	public function testMissingWorkingDays(): void {
		$today = '2026-11-26';
		$h = array_values(array_filter($this->history($today), fn ($e) => !in_array($e['day'], ['2026-11-23', '2026-11-24', '2026-11-25'], true)));
		$o = $this->opts($today, '07:00', ['firstDay' => '2026-10-29', 'holidays' => ['2026-11-24' => 'x'], 'absences' => ['2026-11-23' => 'vacation']]);
		$r = Anomalies::detect($h, $o);
		$this->assertSame(['missing_day'], $this->kinds($r), 'holiday and absence are not missing');
		$this->assertSame('2026-11-25', $r[0]['day']);
		$this->assertSame('add', $r[0]['mode']);
		$this->assertSame(['start' => '08:00', 'end' => '16:30', 'pauseMin' => 30], $r[0]['fix']);
		// weekends and days before the first booking are never missing; without a first day nothing is reported
		$this->assertSame([], Anomalies::detect([], $this->opts($today, '07:00')));
		$r = Anomalies::detect([$this->e('2026-11-25', '08:00', '16:00', 30)], $this->opts($today, '07:00', ['firstDay' => '2026-11-25']));
		$this->assertSame([], $r);
	}

	public function testOpenEntryHidesLaterMissingDays(): void {
		$today = '2026-11-26';
		$open = $this->e('2026-11-23', '08:00', null);
		$r = Anomalies::detect([$this->e('2026-11-20', '08:00', '16:30', 30), $open], $this->opts($today, '07:00', ['firstDay' => '2026-11-20']));
		$this->assertSame(['forgot_out'], $this->kinds($r), 'the days after an open entry would overlap it: no missing day');
	}

	public function testOrderAndLimit(): void {
		$today = '2026-11-26';
		$h = [$this->e('2026-11-25', '08:00', '16:00', 0), $this->e('2026-11-24', '08:00', null)];
		$r = Anomalies::detect($h, $this->opts($today, '07:00', ['firstDay' => '2026-11-01']));
		$this->assertSame('forgot_out', $r[0]['kind']);
		$this->assertSame('missing_break', $r[1]['kind']);
		$this->assertTrue(count($r) <= Anomalies::MAX);
		foreach ($r as $x) {
			$this->assertContains($x['kind'], Anomalies::KINDS);
			$this->assertContains($x['mode'], Anomalies::MODES);
		}
		$ids = array_map(fn ($x) => $x['id'], $r);
		$this->assertSame(count($ids), count(array_unique($ids)), 'ids are unique');
	}
}
