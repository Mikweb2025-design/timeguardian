<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\DayCut;
use OCA\TimeGuardian\Tests\TestCase;

final class DayCutTest extends TestCase {
	public function testSickDaysComeOutOfTheVacation(): void {
		$cut = static fn (string $a, string $b) => DayCut::without('2026-12-21', '2026-12-31', $a, $b);
		$this->assertSame([['2026-12-21', '2026-12-22'], ['2026-12-25', '2026-12-31']], $cut('2026-12-23', '2026-12-24'), 'in the middle');
		$this->assertSame([['2026-12-23', '2026-12-31']], $cut('2026-12-18', '2026-12-22'), 'at the start');
		$this->assertSame([['2026-12-21', '2026-12-29']], $cut('2026-12-30', '2027-01-05'), 'at the end');
		$this->assertSame([], $cut('2026-12-21', '2026-12-31'), 'all of it');
		$this->assertSame([['2026-12-21', '2026-12-31']], $cut('2027-01-01', '2027-01-02'), 'no overlap');
	}
}
