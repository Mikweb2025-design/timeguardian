<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\LifeClock;
use OCA\TimeGuardian\Tests\TestCase;

class LifeClockTest extends TestCase {
	private function row(string $day, int $s, ?int $e): array {
		return ['day' => $day, 'startMin' => $s, 'endMin' => $e];
	}

	public function testEmpty(): void {
		$this->assertSame(['days' => [], 'open' => 0], LifeClock::days([], '2027-01-05'));
	}

	public function testBlocksAreSortedAndOverlapsJoined(): void {
		$r = LifeClock::days([$this->row('2026-12-30', 780, 1020), $this->row('2026-12-30', 480, 720), $this->row('2026-12-30', 700, 750)], '2027-01-05');
		$this->assertSame([['day' => '2026-12-30', 'blocks' => [[480, 750], [780, 1020]]]], $r['days']);
	}

	public function testDaysComeInOrderAcrossTheYearEnd(): void {
		$r = LifeClock::days([$this->row('2027-01-02', 480, 960), $this->row('2026-12-31', 1320, 1800)], '2027-01-05');
		$this->assertSame(['2026-12-31', '2027-01-02'], array_column($r['days'], 'day'));
		$this->assertSame([[1320, 1800]], $r['days'][0]['blocks']);
	}

	public function testTodayOpenDaysAndNonsenseAreLeftOut(): void {
		$r = LifeClock::days([
			$this->row('2027-01-05', 480, 960), $this->row('2027-01-06', 480, 960),
			$this->row('2027-01-04', 480, 720), $this->row('2027-01-04', 780, null),
			$this->row('2027-01-03', 600, 600), $this->row('2027-13-01', 1, 2), $this->row('2027-01-02', 0, 99999),
		], '2027-01-05');
		$this->assertSame([['day' => '2027-01-02', 'blocks' => [[0, 2880]]]], $r['days']);
		$this->assertSame(1, $r['open']);
	}
}
