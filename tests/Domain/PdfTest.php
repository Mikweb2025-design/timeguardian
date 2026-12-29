<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Tests\Domain;

use OCA\TimeGuardian\Domain\Pdf;
use OCA\TimeGuardian\Domain\Report;
use OCA\TimeGuardian\Domain\Signoff;
use OCA\TimeGuardian\Domain\Timesheet;
use OCA\TimeGuardian\Domain\Tz;
use OCA\TimeGuardian\Domain\Zip;
use OCA\TimeGuardian\Tests\TestCase;

final class PdfTest extends TestCase {
	/**
	 * Structural check of a PDF: header, trailer, xref offsets pointing at their objects, stream lengths, page count.
	 * @return array{pages:int,objects:int,streams:list<string>}
	 */
	private function parse(string $pdf): array {
		$this->assertSame('%PDF-1.4', substr($pdf, 0, 8), 'header');
		$this->assertSame("%%EOF\n", substr($pdf, -6), 'trailer end');
		$this->assertTrue(preg_match('/startxref\n(\d+)\n%%EOF\n$/', $pdf, $m) === 1, 'startxref');
		$xref = (int)$m[1];
		$this->assertSame('xref', substr($pdf, $xref, 4), 'startxref points at the xref table');
		$this->assertTrue(preg_match('/^xref\n0 (\d+)\n/', substr($pdf, $xref), $mm) === 1);
		$size = (int)$mm[1];
		$this->assertTrue(preg_match('/trailer\n<< \/Size ' . $size . ' \/Root 1 0 R/', $pdf) === 1, 'trailer size');
		$table = substr($pdf, $xref + strlen("xref\n0 $size\n"), 20 * $size);
		$lines = str_split($table, 20);
		$this->assertSame('0000000000 65535 f ' . "\n", $lines[0]);
		for ($i = 1; $i < $size; $i++) {
			$this->assertTrue(preg_match('/^(\d{10}) 00000 n \n$/', $lines[$i], $o) === 1, 'xref line ' . $i);
			$this->assertSame($i . ' 0 obj', substr($pdf, (int)$o[1], strlen($i . ' 0 obj')), 'object ' . $i . ' at its offset');
		}
		$streams = [];
		preg_match_all('/<< \/Length (\d+)( \/Filter \/FlateDecode)? >>\nstream\n/', $pdf, $sm, PREG_OFFSET_CAPTURE);
		foreach ($sm[0] as $k => $hit) {
			$len = (int)$sm[1][$k][0];
			$start = $hit[1] + strlen($hit[0]);
			$this->assertSame("\nendstream", substr($pdf, $start + $len, 10), 'stream length ' . $k);
			$data = substr($pdf, $start, $len);
			$streams[] = $sm[2][$k][0] !== '' ? (string)gzuncompress($data) : $data;
		}
		$this->assertTrue(preg_match('/\/Type \/Pages \/Kids \[[^\]]*\] \/Count (\d+)/', $pdf, $cm) === 1);
		$this->assertSame((int)$cm[1], preg_match_all('/\/Type \/Page /', $pdf), 'page count');
		$this->assertSame((int)$cm[1], count($streams), 'one content stream per page');
		return ['pages' => (int)$cm[1], 'objects' => $size - 1, 'streams' => $streams];
	}

	public function testMinimalDocumentIsValid(): void {
		$p = new Pdf('Test (1)', 'Ä Ö', 1764000000);
		$p->setFont(true, 12);
		$p->text(20, 20, 'Hallo Welt – Prüfung § 4 (Pause)');
		$p->rect(10, 10, 50, 20, 'S');
		$p->line(10, 40, 100, 40);
		$out = $p->output(false);
		$r = $this->parse($out);
		$this->assertSame(1, $r['pages']);
		$this->assertStringContainsString("(Hallo Welt \x96 Pr\xFCfung \xA7 4 \\(Pause\\)) Tj", $r['streams'][0], 'WinAnsi encoded and escaped');
		$this->assertStringContainsString('/BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding', $out);
		$this->assertStringContainsString('/Title (Test \\(1\\))', $out);
		$this->assertStringContainsString('/CreationDate (D:20251124', $out);
		$this->parse($p->output(true));
	}

	public function testMultiplePagesAndCompression(): void {
		$p = new Pdf();
		for ($i = 0; $i < 3; $i++) {
			if ($i > 0) {
				$p->addPage();
			}
			$p->setFont(false, 10);
			$p->text(20, 20, 'Seite ' . ($i + 1));
		}
		$this->assertSame(3, $p->pageCount());
		$r = $this->parse($p->output(true));
		$this->assertSame(3, $r['pages']);
		$this->assertStringContainsString('(Seite 3) Tj', $r['streams'][2]);
	}

	public function testEncodingAndWidths(): void {
		$this->assertSame("\xE4\xF6\xFC\xDF\x80\x96", Pdf::encode('äöüß€–'));
		$this->assertSame('?', Pdf::encode('漢'));
		$this->assertSame('a b', Pdf::encode("a\nb"));
		$p = new Pdf();
		$p->setFont(false, 10);
		// "Hello" in Helvetica 10 pt = (722+556+222+222+556)/1000*10 pt = 22.78 pt = 8.04 mm
		$this->assertTrue(abs($p->width('Hello') - 8.036) < 0.01, 'Helvetica metrics');
		$p->setFont(true, 10);
		$this->assertTrue($p->width('Hello') > 8.1, 'bold is wider');
		$this->assertTrue(abs($p->width('Ä') - $p->width('A')) < 0.001, 'accented letters like their base letter');
		$fit = $p->fit(str_repeat('Arbeitszeit ', 20), 30);
		$this->assertTrue($p->width($fit) <= 30 && str_ends_with($fit, '…'), 'fit cuts with an ellipsis');
		$this->assertSame(['eins zwei', 'drei'], (function () { $q = new Pdf(); $q->setFont(false, 10); return $q->wrap('eins zwei drei', 17); })());
	}

	private function sheet(int $extraViolations = 0): array {
		$tz = Tz::zone('Europe/Berlin');
		$entries = [];
		$id = 1;
		foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05'] as $d) {
			$entries[] = ['id' => $id++, 'uid' => 'jdoe', 'day' => $d, 'startTs' => Tz::wall($d, 480, $tz), 'endTs' => Tz::wall($d, 1020, $tz), 'pauseMin' => 30,
				'project' => $d === '2026-11-03' ? 'P-100' : null, 'location' => $d === '2026-11-04' ? 'home' : null, 'source' => 'scan'];
		}
		// 11 h day without break: DAY10 + BREAK45
		$entries[] = ['id' => $id++, 'uid' => 'jdoe', 'day' => '2026-11-06', 'startTs' => Tz::wall('2026-11-06', 420, $tz), 'endTs' => Tz::wall('2026-11-06', 1080, $tz), 'pauseMin' => 0, 'project' => null, 'source' => 'manual'];
		$viol = [
			['uid' => 'jdoe', 'day' => '2026-11-06', 'rule' => 'DAY10', 'level' => 'verstoss', 'value' => 660],
			['uid' => 'jdoe', 'day' => '2026-11-06', 'rule' => 'BREAK45', 'level' => 'verstoss', 'value' => 0],
		];
		for ($i = 0; $i < $extraViolations; $i++) {
			$viol[] = ['uid' => 'jdoe', 'day' => '2026-11-' . sprintf('%02d', 9 + $i % 20), 'rule' => 'DAY8', 'level' => 'hinweis', 'value' => 500];
		}
		$abs = ['2026-11-10' => ['kind' => 'vacation', 'id' => 1], '2026-11-11' => ['kind' => 'vacation', 'id' => 1]];
		$now = Tz::wall('2026-12-02', 600, $tz);
		$days = Report::days('2026-11-01', '2026-11-30', $entries, $viol, $abs, ['weeklyMin' => 2400, 'daysMask' => 31], 'BY', $tz, 'de', '2026-12-02', $now, false);
		return [
			'lang' => 'de', 'uid' => 'jdoe', 'name' => 'Jördis Müller', 'ym' => '2026-11', 'generatedAt' => $now, 'timezone' => 'Europe/Berlin', 'weeklyMin' => 2400,
			'days' => $days, 'totals' => Report::totals($days), 'balanceMin' => 135,
			'vacation' => ['year' => 2026, 'entitlement' => 30, 'carry' => 4, 'carryExpired' => 1, 'taken' => 12, 'planned' => 3, 'pending' => 2, 'remaining' => 18],
			'signoff' => Signoff::view('jdoe', '2026-11', ['confirmedBy' => 'jdoe', 'confirmedAt' => $now - 3600]) + ['confirmedByName' => 'Jördis Müller'],
			'projects' => [['project' => 'P-100', 'projectName' => 'Umbau Halle', 'netMin' => 510], ['project' => '', 'projectName' => '', 'netMin' => 2190]],
			'projectNames' => ['P-100' => 'Umbau Halle'],
		];
	}

	public function testTimesheetRowsAndSummary(): void {
		$s = $this->sheet();
		$rows = Timesheet::rows($s);
		$this->assertCount(30, $rows);
		$r3 = $rows[2];
		$this->assertSame('02.11.2026', $r3['date'] === '02.11.2026' ? $r3['date'] : $rows[1]['date']);
		$byDay = array_column($rows, null, 'day');
		$this->assertSame('08:00', $byDay['2026-11-02']['start']);
		$this->assertSame('17:00', $byDay['2026-11-02']['end']);
		$this->assertSame('8:30', $byDay['2026-11-02']['net']);
		$this->assertSame('+0:30', $byDay['2026-11-02']['delta']);
		$this->assertStringContainsString('Umbau Halle', $byDay['2026-11-03']['notes']);
		$this->assertTrue($byDay['2026-11-04']['remote']);
		$this->assertStringContainsString('Mobil: Homeoffice', $byDay['2026-11-04']['notes']);
		$this->assertTrue($byDay['2026-11-06']['bad']);
		$this->assertStringContainsString('! DAY10', $byDay['2026-11-06']['notes']);
		$this->assertStringContainsString('Urlaub', $byDay['2026-11-10']['notes']);
		$this->assertStringContainsString('Allerheiligen', $byDay['2026-11-01']['notes'], 'BY holiday');
		$this->assertTrue($byDay['2026-11-07']['weekend']);
		$this->assertSame('', $byDay['2026-11-07']['net']);
		$sum = Timesheet::summary($s);
		$this->assertSame(4 * 510 + 660, $sum['netMin']);
		$this->assertSame(1, $sum['remoteDays']);
		$this->assertSame(2, $sum['violations']);
		$this->assertSame(135, $sum['balanceMin']);
		$this->assertSame('timesheet-2026-11-j_doe.pdf', Timesheet::filename('2026-11', 'j doe'));
		$this->assertSame('November 2026', Timesheet::monthLabel('2026-11', 'en'));
		$this->assertSame('−1:05', Timesheet::hm(-65));
	}

	public function testTimesheetPdfIsValid(): void {
		$s = $this->sheet();
		$raw = Timesheet::pdf($s, false);
		$r = $this->parse($raw);
		$this->assertSame(1, $r['pages'], 'one month fits on one page');
		$c = $r['streams'][0];
		$this->assertStringContainsString('(Arbeitszeitnachweis) Tj', $c);
		$this->assertStringContainsString('(November 2026) Tj', $c);
		$this->assertStringContainsString("(J\xF6rdis M\xFCller \\(jdoe\\)) Tj", $c);
		$this->assertStringContainsString('(Mitarbeiter/in ', $c);
		$this->assertStringContainsString('(Vorgesetzte/r ', $c);
		$this->assertStringContainsString('Elektronisch best', $c);
		$this->assertStringContainsString('(Resturlaub) Tj', $c);
		$this->assertStringContainsString('(18 Tage) Tj', $c);
		$this->assertStringContainsString('(+2:15 h) Tj', $c, 'overtime balance');
		$this->parse(Timesheet::pdf($s, true));
		// many findings flow onto a second page
		$big = $this->parse(Timesheet::pdf($this->sheet(60), false));
		$this->assertTrue($big['pages'] >= 2, 'page break');
		$en = $this->sheet();
		$en['lang'] = 'en';
		$this->assertStringContainsString('(Timesheet) Tj', $this->parse(Timesheet::pdf($en, false))['streams'][0]);
	}

	public function testTimesheetShowsScaledDefaultBasis(): void {
		$s = $this->sheet();
		$s['vacation'] += ['basis' => 'default', 'workdays' => 4, 'defaultDays' => 24];
		$this->assertSame('Standard 24 Tage × 4/5 Arbeitstage', Timesheet::scaledNote($s['vacation'], 'de'));
		$this->assertSame('default 24 days × 4/5 working days', Timesheet::scaledNote($s['vacation'], 'en'));
		$this->assertNull(Timesheet::scaledNote(array_merge($s['vacation'], ['basis' => 'person']), 'de'));
		$this->assertStringContainsString('Standard 24 Tage × 4/5 Arbeitstage', Timesheet::html($s));
		$this->assertStringContainsString('Standard 24 Tage', $this->parse(Timesheet::pdf($s, false))['streams'][0]);
	}

	public function testTimesheetHtmlIsPrintable(): void {
		$html = Timesheet::html($this->sheet(), '/apps/timeguardian/api/timesheet.pdf?ym=2026-11');
		$this->assertStringContainsString('<!doctype html>', $html);
		$this->assertStringContainsString('@media print', $html);
		$this->assertStringContainsString('@page{size:A4', $html);
		$this->assertStringContainsString('Jördis Müller', $html);
		$this->assertStringContainsString('tr class="bad"', $html);
		$this->assertStringNotContainsString('<script', $html);
		$evil = $this->sheet();
		$evil['name'] = '<img src=x onerror=alert(1)>';
		$this->assertStringNotContainsString('<img src=x', Timesheet::html($evil));
	}

	public function testZipRoundTrip(): void {
		$z = new Zip(1764000000);
		$pdf = Timesheet::pdf($this->sheet());
		$z->add('timesheet-2026-11-jdoe.pdf', $pdf);
		$z->add('timesheet-2026-11-jdoe.pdf', 'second');
		$z->add('../../etc/passwd', 'x');
		$this->assertSame(3, $z->count());
		$out = $z->output();
		$this->assertSame("PK\x03\x04", substr($out, 0, 4));
		$this->assertSame("PK\x05\x06", substr($out, -22, 4), 'end of central directory');
		$files = Zip::read($out);
		$this->assertSame(['timesheet-2026-11-jdoe.pdf', 'timesheet-2026-11-jdoe-2.pdf', '_.._etc_passwd'], array_keys($files));
		$this->assertSame($pdf, $files['timesheet-2026-11-jdoe.pdf']);
		$cd = unpack('Vsig/vd/vcd/vn/vtotal/Vsize/Voffset', substr($out, -22, 20));
		$this->assertSame(3, $cd['total']);
		$this->assertSame("PK\x01\x02", substr($out, $cd['offset'], 4), 'central directory offset');
		if (class_exists(\ZipArchive::class)) {
			$tmp = tempnam(sys_get_temp_dir(), 'tgz');
			file_put_contents($tmp, $out);
			$za = new \ZipArchive();
			$this->assertTrue($za->open($tmp) === true, 'ext-zip opens it');
			$this->assertSame(3, $za->numFiles);
			$this->assertSame('second', $za->getFromName('timesheet-2026-11-jdoe-2.pdf'));
			$za->close();
			unlink($tmp);
		}
	}
}
