<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\Presence;
use OCA\TimeGuardian\Tests\TestCase;

final class PresenceTest extends TestCase {
	private function people(): array {
		return [
			['uid' => 'anna@example.org', 'name' => 'Anna Weber', 'state' => 'working', 'since' => '2026-11-26T07:00:00Z', 'pauseSince' => null, 'location' => null, 'absence' => null],
			['uid' => 'ben', 'name' => 'Ben Keller', 'state' => 'working', 'since' => '2026-11-26T08:00:00Z', 'pauseSince' => null, 'location' => 'home', 'absence' => null],
			['uid' => 'chiara', 'name' => 'Chiara Rossi', 'state' => 'pause', 'since' => '2026-11-26T06:00:00Z', 'pauseSince' => '2026-11-26T11:00:00Z', 'location' => null, 'absence' => null],
			['uid' => 'dario', 'name' => 'Dario Fischer', 'state' => 'none', 'since' => null, 'pauseSince' => null, 'location' => null, 'absence' => 'sick'],
			['uid' => 'eva', 'name' => 'eva', 'state' => 'done', 'since' => '2026-11-26T12:00:00Z', 'pauseSince' => null, 'location' => null, 'absence' => null],
			['uid' => 'finn', 'name' => 'Finn Ott', 'state' => 'none', 'since' => null, 'pauseSince' => null, 'location' => null, 'absence' => null],
			['uid' => 'gil', 'name' => 'Gil Roth', 'state' => 'pause', 'since' => null, 'pauseSince' => '2026-11-26T11:00:00Z', 'location' => 'customer', 'absence' => null],
		];
	}

	public function testStatus(): void {
		$s = array_map([Presence::class, 'status'], $this->people());
		$this->assertSame(['in', 'remote', 'pause', 'absent', 'done', 'out', 'pause'], $s);
		$this->assertSame('in', Presence::status(['state' => 'working', 'location' => '', 'absence' => 'vacation']), 'clocked in beats a planned absence');
	}

	public function testDetailedBoard(): void {
		$b = Presence::board($this->people(), true);
		$this->assertSame(7, $b['total']);
		$this->assertSame(['in' => 1, 'pause' => 2, 'remote' => 1, 'absent' => 1, 'done' => 1, 'out' => 1], $b['counts']);
		$this->assertSame(2, $b['onSite'], 'Anna in, Chiara on a break on site; remote people are not on site');
		$this->assertSame(['in', 'pause', 'pause', 'remote', 'absent', 'done', 'out'], array_map(fn ($r) => $r['status'], $b['people']));
		$this->assertSame('Chiara Rossi', $b['people'][1]['name'], 'sorted by name inside a status');
		$this->assertSame('2026-11-26T11:00:00Z', $b['people'][1]['since'], 'a break shows when it began');
		$this->assertSame('sick', $b['people'][4]['absence']);
		$this->assertSame('anna@example.org', $b['people'][0]['uid']);
		$this->assertSame('AW', $b['people'][0]['initials']);
		$this->assertSame('E', $b['people'][5]['initials']);
	}

	public function testKioskBoardHidesDetails(): void {
		$b = Presence::board($this->people(), false);
		foreach ($b['people'] as $r) {
			$this->assertFalse(array_key_exists('uid', $r), 'no uid on the kiosk');
			$this->assertFalse(array_key_exists('absence', $r), 'no absence reason on the kiosk');
			$this->assertFalse(array_key_exists('location', $r));
			$this->assertSame(12, strlen($r['key']));
		}
		$this->assertStringNotContainsString('example.org', json_encode($b));
		$this->assertSame('absent', $b['people'][4]['status'], 'only a neutral absent');
	}

	public function testRollCall(): void {
		$rc = Presence::rollCall(Presence::board($this->people(), true));
		$this->assertSame(['Anna Weber', 'Chiara Rossi'], array_map(fn ($r) => $r['name'], $rc));
		$this->assertSame([], Presence::rollCall(Presence::board([], false)));
		$this->assertSame('?', Presence::initials('  '));
	}
}
