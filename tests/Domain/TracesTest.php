<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\Traces;
use OCA\TimeGuardian\Tests\TestCase;

class TracesTest extends TestCase {
	private function row(string $utc, string $type = 'file_changed', string $file = '/Angebot.odt', array $more = []): array {
		return $more + ['timestamp' => strtotime($utc . ' UTC'), 'app' => 'files', 'type' => $type, 'file' => $file, 'subjectparams' => '[]', 'object_type' => 'files', 'object_id' => 12];
	}

	private function tz(): \DateTimeZone {
		return new \DateTimeZone('Europe/Berlin');
	}

	public function testEmpty(): void {
		$this->assertSame([], Traces::byDay([], $this->tz()));
	}

	public function testWallClockAcrossYearEndAndDst(): void {
		$r = Traces::byDay([
			$this->row('2026-12-31 23:30'), // already 1 January in Berlin
			$this->row('2027-03-28 07:00'), // first day of summer time
			$this->row('2027-03-27 07:00'),
		], $this->tz());
		$this->assertSame(['2027-01-01', '2027-03-27', '2027-03-28'], array_keys($r));
		$this->assertSame(30, $r['2027-01-01'][0][0]);
		$this->assertSame(480, $r['2027-03-27'][0][0]);
		$this->assertSame(540, $r['2027-03-28'][0][0]);
	}

	public function testSameMinuteAndThingIsOneTrace(): void {
		$r = Traces::byDay([$this->row('2026-12-21 08:00'), $this->row('2026-12-21 08:00'), $this->row('2026-12-21 08:00', 'file_changed', '/b.md', ['object_id' => 13])], $this->tz());
		$this->assertSame([[540, 'file', 'Angebot.odt', 12, 2], [540, 'file', 'b.md', 13, 1]], $r['2026-12-21']);
	}

	public function testOwnBookingsAreNotTheirOwnEvidence(): void {
		$own = '{"calendar":{"id":3,"uri":"timeguardian","name":"Arbeitszeit"},"object":{"id":"x","name":"Arbeit 8 h"}}';
		$abs = '{"object":{"id":"tg-abs-4@timeguardian.local","name":"Urlaub"}}';
		$this->assertSame(null, Traces::kind('dav', 'calendar_event', $own));
		$this->assertSame(null, Traces::kind('dav', 'calendar_event', $abs));
		$this->assertSame('calendar', Traces::kind('dav', 'calendar_event', '{"object":{"name":"Meeting"}}'));
		$this->assertSame(null, Traces::kind('timeguardian', 'anything', ''));
		$this->assertSame('share', Traces::kind('files_sharing', 'shared', ''));
		$this->assertSame('other', Traces::kind('deck', 'deck', ''));
	}

	public function testLabels(): void {
		$this->assertSame('Plan.pdf', Traces::label('/Kunden/Plan.pdf', ''));
		$this->assertSame('Meeting', Traces::label('', '{"calendar":{"name":"Privat"},"object":{"name":"Meeting"}}'));
		$this->assertSame('', Traces::label('', 'not json'));
		$this->assertSame(80, mb_strlen(Traces::label('/' . str_repeat('ä', 200), '')));
	}

	public function testBulkUploadIsThinnedButKeepsFirstAndLast(): void {
		$rows = [];
		for ($i = 0; $i < 1000; $i++) {
			$rows[] = $this->row('2026-12-21 08:00', 'file_created', "/f$i.jpg", ['timestamp' => strtotime('2026-12-21 07:00 UTC') + $i * 30]);
		}
		$r = Traces::byDay($rows, $this->tz())['2026-12-21'];
		$this->assertSame(Traces::PER_DAY, count($r));
		$this->assertSame(480, $r[0][0]);
		$this->assertSame(979, $r[count($r) - 1][0]);
	}
}
