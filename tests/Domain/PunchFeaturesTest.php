<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\Projects;
use OCA\TimeGuardian\Domain\PunchMachine;
use OCA\TimeGuardian\Domain\RemotePunch;
use OCA\TimeGuardian\Domain\Report;
use OCA\TimeGuardian\Domain\Rules;
use OCA\TimeGuardian\Domain\Signoff;
use OCA\TimeGuardian\Domain\Tz;
use OCA\TimeGuardian\Tests\TestCase;

/** Remote punching, project switching and the month sign-off. */
final class PunchFeaturesTest extends TestCase {
	public function testRemotePunchNeedsBothSwitchesAndALocation(): void {
		$this->assertSame(['remote' => false, 'location' => null], RemotePunch::authorise(true, true, true, 'home', false, false), 'a scanned code is a normal punch');
		$this->assertSame(['remote' => false, 'location' => null], RemotePunch::authorise(false, false, false, null, false, false), 'pause/out never need a code');
		$this->assertTgError('code_required', fn () => RemotePunch::authorise(false, true, false, null, true, true));
		$this->assertTgError('remote_disabled', fn () => RemotePunch::authorise(false, true, true, 'home', false, true), 'global switch off');
		$this->assertTgError('remote_disabled', fn () => RemotePunch::authorise(false, true, true, 'home', true, false), 'person not enabled');
		$this->assertTgError('validation', fn () => RemotePunch::authorise(false, true, true, null, true, true), 'location required');
		$this->assertTgError('validation', fn () => RemotePunch::authorise(false, true, true, 'beach', true, true));
		foreach (RemotePunch::LOCATIONS as $l) {
			$this->assertSame(['remote' => true, 'location' => $l], RemotePunch::authorise(false, true, true, $l, true, true));
		}
		$this->assertFalse(RemotePunch::allowed(true, false));
		$this->assertTrue(RemotePunch::allowed(true, true));
		RemotePunch::checkRate(RemotePunch::LIMIT_PER_HOUR - 1);
		$this->assertTgError('rate_limited', fn () => RemotePunch::checkRate(RemotePunch::LIMIT_PER_HOUR));
	}

	public function testRemoteEntriesKeepAllRules(): void {
		$tz = Tz::zone('Europe/Berlin');
		$d = '2026-11-17';
		// 9 h 30 at home without a break: the rules do not care where the work happened
		$e = ['id' => 1, 'uid' => 'a', 'day' => $d, 'startTs' => Tz::wall($d, 420, $tz), 'endTs' => Tz::wall($d, 990, $tz), 'pauseMin' => 0, 'location' => 'home', 'source' => 'remote'];
		$v = Rules::evaluate(Report::rows([$e], $tz, 0, false));
		$this->assertContains('BREAK45', array_column($v, 'rule'));
		$view = Report::entryView($e, 0, $tz, $d, true);
		$this->assertTrue($view['remote']);
		$this->assertSame('home', $view['location']);
		$this->assertSame('remote', $view['source']);
		$plain = Report::entryView(['location' => null] + $e, 0, $tz, $d, true);
		$this->assertFalse($plain['remote']);
	}

	public function testProjectSwitchClosesAndOpensAtTheSameMinute(): void {
		$this->assertTrue(PunchMachine::allowed(PunchMachine::WORKING, PunchMachine::SWITCH));
		$this->assertFalse(PunchMachine::allowed(PunchMachine::ON_PAUSE, PunchMachine::SWITCH), 'resume first');
		$this->assertFalse(PunchMachine::allowed(PunchMachine::NONE, PunchMachine::SWITCH));
		$this->assertSame(PunchMachine::WORKING, PunchMachine::next(PunchMachine::WORKING, PunchMachine::SWITCH));
		$this->assertSame(PunchMachine::SWITCH, PunchMachine::decide(PunchMachine::WORKING, 'simple', 'switch'));
		$this->assertFalse(PunchMachine::needsCode('switch'));
		$this->assertSame(PunchMachine::WORKING, PunchMachine::resolveState(['action' => 'switch', 'at' => 1000], 1100, Tz::zone('UTC')));
		$start = 1_763_366_400; // 08:00 UTC
		$r = PunchMachine::switchAt($start, $start + 3 * 3600 + 45, 'A', 'B');
		$this->assertSame($start + 3 * 3600, $r['endTs']);
		$this->assertSame($r['endTs'], $r['startTs'], 'no gap');
		$this->assertTgError('validation', fn () => PunchMachine::switchAt($start, $start + 3600, 'A', 'A'));
		$this->assertTgError('validation', fn () => PunchMachine::switchAt($start, $start + 3600, 'A', null));
		$this->assertTgError('too_fast', fn () => PunchMachine::switchAt($start, $start + 30, null, 'B'));
	}

	public function testSwitchDoesNotCountAsBreak(): void {
		$tz = Tz::zone('Europe/Berlin');
		$d = '2026-11-17';
		$w = fn (int $m) => Tz::wall($d, $m, $tz);
		// 07:00-11:00 project A, 11:00-13:30 project B (switch), 14:00-16:30 B again after a 30 min break
		$rows = Report::rows([
			['uid' => 'a', 'day' => $d, 'startTs' => $w(420), 'endTs' => $w(660), 'pauseMin' => 0],
			['uid' => 'a', 'day' => $d, 'startTs' => $w(660), 'endTs' => $w(810), 'pauseMin' => 0],
			['uid' => 'a', 'day' => $d, 'startTs' => $w(840), 'endTs' => $w(990), 'pauseMin' => 0],
		], $tz, 0, false);
		$dm = Rules::dayMap($rows)['a'][$d];
		$this->assertSame(540, $dm['net']);
		$this->assertSame(30, $dm['pause'], 'only the real 30 min gap is a break, the switch is not');
		$this->assertSame([], array_values(array_filter(Rules::evaluate($rows), fn ($v) => str_starts_with($v['rule'], 'BREAK'))));
		// without the real break the switch alone does not satisfy § 4
		$rows2 = Report::rows([
			['uid' => 'a', 'day' => $d, 'startTs' => $w(420), 'endTs' => $w(660), 'pauseMin' => 0],
			['uid' => 'a', 'day' => $d, 'startTs' => $w(660), 'endTs' => $w(840), 'pauseMin' => 0],
		], $tz, 0, false);
		$this->assertContains('BREAK30', array_column(Rules::evaluate($rows2), 'rule'));
	}

	public function testProjectValidationAndReport(): void {
		$this->assertSame('P-100', Projects::validCode(' P-100 '));
		$this->assertSame('4711/02', Projects::validCode('4711/02'));
		$this->assertSame('Kostenstelle 12', Projects::validCode('Kostenstelle 12'));
		$this->assertNull(Projects::validCode(''));
		$this->assertNull(Projects::validCode('-abc'));
		$this->assertNull(Projects::validCode(str_repeat('x', 33)));
		$this->assertNull(Projects::validCode('<script>'));
		$this->assertNull(Projects::validName('   '));
		$this->assertSame('Umbau', Projects::validName(' Umbau '));
		$legacy = Projects::fromLegacy(['Website', 'Website', '', 'Ein sehr langer Projektname der über zweiunddreißig Zeichen hat']);
		$this->assertCount(2, $legacy);
		$this->assertSame(['code' => 'Website', 'name' => 'Website'], $legacy[0]);
		$this->assertSame(32, mb_strlen($legacy[1]['code']));
		$entries = [
			['uid' => 'a', 'project' => 'P1', 'startTs' => 0, 'endTs' => 3600, 'pauseMin' => 0],
			['uid' => 'a', 'project' => 'P2', 'startTs' => 3600, 'endTs' => 9000, 'pauseMin' => 30],
			['uid' => 'b', 'project' => 'P1', 'startTs' => 0, 'endTs' => 7200, 'pauseMin' => 0],
			['uid' => 'b', 'project' => null, 'startTs' => 0, 'endTs' => null, 'pauseMin' => 0],
		];
		$m = Projects::minutesByPerson($entries, 1800);
		$this->assertSame(['P1' => 60, 'P2' => 60], $m['a']);
		$this->assertSame(['P1' => 120, '' => 30], $m['b'], 'running entry clipped to now');
		$r = Projects::report($m, ['P1' => 'Eins', 'P2' => 'Zwei'], ['a' => 'Anna', 'b' => 'Bert']);
		$this->assertSame(['P1', 'P1', 'P2', ''], array_column($r['rows'], 'project'), 'sorted by project, no project last');
		$this->assertSame('Eins', $r['rows'][0]['projectName']);
		$this->assertSame(['project' => 'P1', 'projectName' => 'Eins', 'netMin' => 180], $r['totals'][0]);
	}

	public function testMonthSignoffFlow(): void {
		$this->assertSame(Signoff::OPEN, Signoff::state(null));
		$this->assertTgError('month_not_ended', fn () => Signoff::assertCanConfirm(null, '2026-11', '2026-11-30', false));
		$this->assertTgError('month_open_entry', fn () => Signoff::assertCanConfirm(null, '2026-11', '2026-12-01', true));
		Signoff::assertCanConfirm(null, '2026-11', '2026-12-01', false);
		$conf = ['confirmedBy' => 'a', 'confirmedAt' => 100];
		$this->assertSame(Signoff::CONFIRMED, Signoff::state($conf));
		$this->assertTgError('already_decided', fn () => Signoff::assertCanConfirm($conf, '2026-11', '2026-12-01', false));
		Signoff::assertCanApprove(null, '2026-11', '2026-12-01', false);
		Signoff::assertCanApprove($conf, '2026-11', '2026-12-01', false);
		$appr = $conf + ['approvedBy' => 'boss', 'approvedAt' => 200];
		$this->assertTrue(Signoff::locked($appr));
		$this->assertFalse(Signoff::locked($conf));
		$this->assertTgError('already_decided', fn () => Signoff::assertCanApprove($appr, '2026-11', '2026-12-01', false));
		Signoff::assertCanReopen($appr);
		$this->assertTgError('invalid_transition', fn () => Signoff::assertCanReopen(null));
		$this->assertSame(['2026-11', '2026-12', '2027-01'], Signoff::months('2026-11-30', '2027-01-02'));
		$this->assertTgError('month_locked', fn () => Signoff::assertUnlocked(['2026-11'], '2026-11-30', '2026-12-01'));
		Signoff::assertUnlocked(['2026-10'], '2026-11-30', '2026-12-01');
		$v = Signoff::view('a', '2026-11', $appr);
		$this->assertSame('approved', $v['state']);
		$this->assertTrue($v['locked']);
		$this->assertSame('1970-01-01T00:03:20Z', $v['approvedAt']);
		$this->assertFalse(Signoff::validYm('2026-13'));
	}
}
