<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\Balance;
use OCA\TimeGuardian\Domain\Feierabend;
use OCA\TimeGuardian\Domain\LiveWarnings;
use OCA\TimeGuardian\Domain\Rules;
use OCA\TimeGuardian\Tests\TestCase;

/**
 * Minutes of day: 08:00 = 480, 12:00 = 720, 14:00 = 840, 17:00 = 1020.
 * Targets/the ArbZG numbers come from the app's own Rules/Balance constants.
 */
final class FeierabendTest extends TestCase {
	private function seg(int $start, ?int $end, int $pause = 0): array {
		return ['startMin' => $start, 'endMin' => $end, 'pauseMin' => $pause];
	}

	public function testThresholdsComeFromRulesConfig(): void {
		$this->assertSame(0, Rules::requiredPause(360));
		$this->assertSame(30, Rules::requiredPause(361));
		$this->assertSame(30, Rules::requiredPause(540));
		$this->assertSame(45, Rules::requiredPause(541));
		$this->assertSame(600, Rules::DAY_LIMIT);
		$this->assertSame(570, LiveWarnings::DAY10_AT);
	}

	public function testNotClockedInIsNodata(): void {
		$x = Feierabend::calculate([], 600, 480, 'none');
		$this->assertSame('nodata', $x['status']);
		$this->assertSame(0, $x['netMin']);
		$this->assertSame(0, $x['pauseMin']);
		$this->assertNull($x['earliestMin']);
		$this->assertNull($x['contractMin']);
		$this->assertSame(-480, $x['deltaMin']);
		$this->assertSame(0, $x['progressPct']);
		$this->assertSame([], $x['warnings']);
	}

	public function testMorningWithoutBreakYet(): void {
		// in at 08:00, now 10:00, target 8 h: 120 net, no break needed yet (below 6 h)
		$x = Feierabend::calculate([$this->seg(480, null)], 600, 480, 'working');
		$this->assertSame('live', $x['status']);
		$this->assertSame(120, $x['netMin']);
		$this->assertSame(0, $x['breakNeededNowMin']);
		$this->assertSame(600, $x['earliestMin'], 'may stop at once below 6 h');
		// contract: 360 min of work left + the 30 min § 4 break still to take = 16:30
		$this->assertSame(30, $x['breakNeededContractMin']);
		$this->assertSame(990, $x['contractMin']);
		$this->assertSame(360, $x['workRemainingContractMin']);
		$this->assertSame(-360, $x['deltaMin']);
		$this->assertSame(0, $x['deltaContractMin']);
		$this->assertSame(25, $x['progressPct']);
		$this->assertSame([], $x['warnings']);
	}

	public function testBreakArithmeticAtTheThresholds(): void {
		// exactly 6 h net: no break required yet, but due within the next minutes
		$x = Feierabend::calculate([$this->seg(480, null)], 840, 480, 'working');
		$this->assertSame(360, $x['netMin']);
		$this->assertSame(0, $x['requiredPauseNowMin']);
		$this->assertSame(840, $x['earliestMin']);
		$this->assertContains('break_soon', $x['warnings']);

		// 6 h 01 without a break: 30 min must be taken before leaving
		$x = Feierabend::calculate([$this->seg(480, null)], 841, 480, 'working');
		$this->assertSame(361, $x['netMin']);
		$this->assertSame(30, $x['requiredPauseNowMin']);
		$this->assertSame(30, $x['breakNeededNowMin']);
		$this->assertSame(871, $x['earliestMin'], 'earliest lawful clock-out after the missing break');
		$this->assertContains('break_due', $x['warnings']);
		$this->assertSame(990, $x['contractMin'], '119 min work + 30 min break from 14:01');

		// above 9 h with only 30 min taken: 45 min required, 15 still missing
		$x = Feierabend::calculate([$this->seg(480, null, 30)], 1100, 480, 'working');
		$this->assertSame(590, $x['netMin']);
		$this->assertSame(45, $x['requiredPauseNowMin']);
		$this->assertSame(15, $x['breakNeededNowMin']);
		$this->assertSame(1115, $x['earliestMin']);
		$this->assertContains('break_due', $x['warnings']);
		$this->assertContains('target_reached', $x['warnings']);
	}

	public function testBreakAlreadyTakenCounts(): void {
		// 08:00-17:00 with 30 min declared break: net 510, § 4 (30 min) fulfilled
		$x = Feierabend::calculate([$this->seg(480, null, 30)], 1020, 480, 'working');
		$this->assertSame(510, $x['netMin']);
		$this->assertSame(30, $x['pauseMin']);
		$this->assertSame(0, $x['breakNeededNowMin']);
		$this->assertSame(1020, $x['earliestMin']);
		$this->assertSame(1020, $x['contractMin'], 'target already reached, no break still due for it');
		$this->assertSame(30, $x['deltaMin']);
		// 510 is within 30 min of the 9 h mark and only 30 of the then-required 45 are taken
		$this->assertContains('break_soon', $x['warnings']);
	}

	public function testGapBetweenBlocksCountsFromFifteenMinutes(): void {
		// simple mode: 08:00-12:00, 60 min gap, back in; now 15:00 -> gap counts as break
		$x = Feierabend::calculate([$this->seg(480, 720), $this->seg(780, null)], 900, 480, 'working');
		$this->assertSame(360, $x['netMin']);
		$this->assertSame(60, $x['pauseMin'], 'the 60 min gap is the break');
		$this->assertSame(0, $x['breakNeededContractMin']);
		$this->assertSame(1020, $x['contractMin']);

		// a 10 min gap does not count (Rules::MIN_GAP_BREAK)
		$x = Feierabend::calculate([$this->seg(480, 720), $this->seg(730, null)], 900, 480, 'working');
		$this->assertSame(410, $x['netMin']);
		$this->assertSame(0, $x['pauseMin']);
		$this->assertSame(30, $x['breakNeededNowMin']);
		$this->assertContains('break_due', $x['warnings']);
	}

	public function testRunningPauseCountsFromItsStart(): void {
		// in 08:00, break since 14:30 (net 390 by then), now 14:45: 15 of the 30 min are done
		$x = Feierabend::calculate([$this->seg(480, null)], 885, 480, 'pause', 870);
		$this->assertSame(390, $x['netMin'], 'work stops at the break start');
		$this->assertSame(15, $x['pauseMin']);
		$this->assertSame(15, $x['breakNeededNowMin']);
		$this->assertSame(900, $x['earliestMin'], 'lawful after 15 more minutes of this break');
		// contract: 90 min work left + 15 min break still needed = 16:30
		$this->assertSame(990, $x['contractMin']);
		$this->assertNotContains('break_due', $x['warnings'], 'already on the break');
	}

	public function testPartTimeTarget(): void {
		$target = Balance::target('2026-11-17', 1200, 31, []);
		$this->assertSame(240, $target, '20 h over 5 days = 4 h per day');
		// in 08:00, now 12:00: part-time target of 4 h is reached exactly
		$x = Feierabend::calculate([$this->seg(480, null)], 720, $target, 'working');
		$this->assertSame(240, $x['netMin']);
		$this->assertSame(720, $x['contractMin']);
		$this->assertSame(0, $x['deltaMin']);
		$this->assertSame(100, $x['progressPct']);
		$this->assertContains('target_reached', $x['warnings']);
	}

	public function testNoTargetToday(): void {
		// holiday / non-working day: no contract time, worked minutes are all plus
		$x = Feierabend::calculate([$this->seg(480, null)], 720, 0, 'working');
		$this->assertNull($x['contractMin']);
		$this->assertSame(240, $x['deltaMin']);
		$this->assertSame(720, $x['earliestMin']);
		$this->assertSame(40, $x['progressPct'], 'progress against the 10 h limit without a target');
	}

	public function testAlreadyClockedOutHasFinalNumbers(): void {
		$x = Feierabend::calculate([$this->seg(480, 1020, 30)], 1200, 480, 'done');
		$this->assertSame('final', $x['status']);
		$this->assertSame(510, $x['netMin']);
		$this->assertSame(1020, $x['earliestMin'], 'the actual clock-out');
		$this->assertSame(1020, $x['contractMin']);
		$this->assertSame(30, $x['deltaMin']);
		$this->assertSame(30, $x['deltaContractMin']);
		$this->assertContains('target_reached', $x['warnings']);
		$this->assertNotContains('break_too_short', $x['warnings']);

		// same day without any break booked: the final numbers say so
		$x = Feierabend::calculate([$this->seg(480, 1020, 0)], 1200, 480, 'done');
		$this->assertSame(540, $x['netMin']);
		$this->assertContains('break_too_short', $x['warnings']);
	}

	public function testDayLimitApproachingAndOver(): void {
		// 9 h 30 net (LiveWarnings::DAY10_AT) with the 45 min break taken
		$x = Feierabend::calculate([$this->seg(480, null, 45)], 1095, 480, 'working');
		$this->assertSame(570, $x['netMin']);
		$this->assertContains('day10_near', $x['warnings']);
		$this->assertSame(1095, $x['earliestMin']);

		// over 10 h: no lawful clock-out left today
		$x = Feierabend::calculate([$this->seg(480, null, 45)], 1140, 480, 'working');
		$this->assertSame(615, $x['netMin']);
		$this->assertNull($x['earliestMin']);
		$this->assertContains('day10_over', $x['warnings']);
		$this->assertNotContains('day10_near', $x['warnings']);
	}

	public function testCreditCountsTowardsTheDelta(): void {
		// 4 h worked, 4 h credited (e.g. an approved absence part of the day): delta 0 on an 8 h target
		$x = Feierabend::calculate([$this->seg(480, null)], 720, 480, 'working', null, 240);
		$this->assertSame(0, $x['deltaMin']);
	}

	public function testTargetOverTheDayLimitIsFlagged(): void {
		$x = Feierabend::calculate([$this->seg(480, null)], 600, 800, 'working');
		$this->assertContains('target_over_limit', $x['warnings']);
		// the contract time is still the honest arithmetic (800 net + 45 break from 10:00)
		$this->assertSame(600 + 680 + 45, $x['contractMin']);
	}
}
