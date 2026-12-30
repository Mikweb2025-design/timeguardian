<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Monthly timesheet to sign (Arbeitszeitnachweis): one row per day, totals, target vs. actual, overtime balance,
 * vacation account, ArbZG findings and signature lines. Builds a neutral model from the month data of
 * Report::days() and renders it as PDF (Pdf) or as a print optimised HTML page. No I/O.
 *
 * Input $s:
 *  lang, uid, name, ym, generatedAt (unix), timezone,
 *  days (Report::days output), totals (Report::totals), balanceMin (account at the end of the month),
 *  vacation (Vacation::account or null), signoff (Signoff::view), projects (list of project/projectName/netMin),
 *  projectNames (code => name)
 */
final class Timesheet {
	public const L = [
		'de' => [
			'title' => 'Arbeitszeitnachweis', 'person' => 'Mitarbeiter/in', 'period' => 'Zeitraum', 'printed' => 'Erstellt am', 'target_week' => 'Wochensoll',
			'c_date' => 'Datum', 'c_dow' => 'Tag', 'c_start' => 'Beginn', 'c_end' => 'Ende', 'c_pause' => 'Pause', 'c_net' => 'Netto', 'c_soll' => 'Soll', 'c_delta' => '+/−', 'c_note' => 'Bemerkung',
			'sum' => 'Summe', 'summary' => 'Monatsübersicht', 's_flex' => 'Durch Gleitzeit abgebaut (enthalten)', 'flex_taken' => '{time} h abgebaut', 's_soll' => 'Soll-Arbeitszeit', 's_net' => 'Ist-Arbeitszeit (netto)', 's_credit' => 'Gutschrift (Urlaub, Krank, Dienstreise)',
			's_delta' => 'Differenz im Monat', 's_balance' => 'Zeitkonto am Monatsende', 's_remote' => 'Tage mit mobiler Arbeit', 's_viol' => 'ArbZG-Verstöße / Hinweise',
			'vac' => 'Urlaubskonto', 'v_ent' => 'Jahresanspruch', 'v_basis' => 'Berechnung', 'v_ent_scaled' => 'Standard {days} Tage × {wd}/5 Arbeitstage', 'v_carry' => 'Übertrag Vorjahr', 'v_expired' => 'davon verfallen', 'v_taken' => 'genommen', 'v_planned' => 'geplant (genehmigt)', 'v_pending' => 'beantragt', 'v_left' => 'Resturlaub',
			'proj' => 'Stunden je Projekt', 'no_project' => 'ohne Projekt', 'viol' => 'Prüfung nach Arbeitszeitgesetz', 'no_viol' => 'Keine Verstöße festgestellt.',
			'sig_emp' => 'Mitarbeiter/in', 'sig_mgr' => 'Vorgesetzte/r', 'sig_line' => 'Datum, Unterschrift',
			'confirmed' => 'Elektronisch bestätigt von {name} am {at}', 'approved' => 'Elektronisch freigegeben von {name} am {at}', 'reopened' => 'Wieder geöffnet von {name} am {at}',
			'st_open' => 'offen', 'st_confirmed' => 'vom Mitarbeiter bestätigt', 'st_approved' => 'freigegeben', 'status' => 'Status',
			'remote' => 'Mobil', 'loc_home' => 'Homeoffice', 'loc_customer' => 'Kunde', 'loc_trip' => 'Dienstreise', 'legend' => 'Mobil = ohne Kiosk gestempelt. Kein Rechtsrat; die Prüfung ersetzt keine eigene Kontrolle.',
			'page' => 'Seite {n}', 'footer' => 'Erstellt mit TimeGuardian', 'days' => 'Tage', 'print_hint' => 'Zum Drucken Strg+P (Mac: ⌘+P) drücken. Das PDF steht ebenfalls zum Download bereit.',
			'download_pdf' => 'PDF herunterladen',
			'months' => 'Januar,Februar,März,April,Mai,Juni,Juli,August,September,Oktober,November,Dezember', 'dows' => 'Mo,Di,Mi,Do,Fr,Sa,So',
		],
		'en' => [
			'title' => 'Timesheet', 'person' => 'Employee', 'period' => 'Period', 'printed' => 'Created on', 'target_week' => 'Weekly target',
			'c_date' => 'Date', 'c_dow' => 'Day', 'c_start' => 'Start', 'c_end' => 'End', 'c_pause' => 'Break', 'c_net' => 'Net', 'c_soll' => 'Target', 'c_delta' => '+/−', 'c_note' => 'Notes',
			'sum' => 'Total', 'summary' => 'Month summary', 's_flex' => 'Used as flex time (included)', 'flex_taken' => '{time} h used', 's_soll' => 'Target working time', 's_net' => 'Actual working time (net)', 's_credit' => 'Credit (vacation, sick, business trip)',
			's_delta' => 'Difference this month', 's_balance' => 'Time account at month end', 's_remote' => 'Days with remote work', 's_viol' => 'ArbZG violations / hints',
			'vac' => 'Vacation account', 'v_ent' => 'Annual entitlement', 'v_basis' => 'Basis', 'v_ent_scaled' => 'default {days} days × {wd}/5 working days', 'v_carry' => 'Carried over', 'v_expired' => 'of which expired', 'v_taken' => 'taken', 'v_planned' => 'planned (approved)', 'v_pending' => 'requested', 'v_left' => 'Remaining',
			'proj' => 'Hours per project', 'no_project' => 'no project', 'viol' => 'Check against the German working time act', 'no_viol' => 'No violations found.',
			'sig_emp' => 'Employee', 'sig_mgr' => 'Manager', 'sig_line' => 'Date, signature',
			'confirmed' => 'Confirmed electronically by {name} on {at}', 'approved' => 'Approved electronically by {name} on {at}', 'reopened' => 'Reopened by {name} on {at}',
			'st_open' => 'open', 'st_confirmed' => 'confirmed by the employee', 'st_approved' => 'approved', 'status' => 'Status',
			'remote' => 'Remote', 'loc_home' => 'Home office', 'loc_customer' => 'Customer', 'loc_trip' => 'Business trip', 'legend' => 'Remote = clocked without the kiosk. Not legal advice; the check does not replace your own review.',
			'page' => 'Page {n}', 'footer' => 'Created with TimeGuardian', 'days' => 'days', 'print_hint' => 'Press Ctrl+P (Mac: ⌘+P) to print. The PDF is available for download as well.',
			'download_pdf' => 'Download PDF',
			'months' => 'January,February,March,April,May,June,July,August,September,October,November,December', 'dows' => 'Mon,Tue,Wed,Thu,Fri,Sat,Sun',
		],
		'it' => [
			'title' => 'Foglio presenze', 'person' => 'Dipendente', 'period' => 'Periodo', 'printed' => 'Creato il', 'target_week' => 'Ore settimanali',
			'c_date' => 'Data', 'c_dow' => 'Giorno', 'c_start' => 'Inizio', 'c_end' => 'Fine', 'c_pause' => 'Pausa', 'c_net' => 'Nette', 'c_soll' => 'Previste', 'c_delta' => '+/−', 'c_note' => 'Note',
			'sum' => 'Totale', 'summary' => 'Riepilogo del mese', 's_flex' => 'Recupero ore (già incluso)', 'flex_taken' => '{time} h recuperate', 's_soll' => 'Ore previste', 's_net' => 'Ore lavorate (nette)', 's_credit' => 'Accredito (ferie, malattia, trasferta)',
			's_delta' => 'Differenza nel mese', 's_balance' => 'Conto ore a fine mese', 's_remote' => 'Giorni di lavoro da remoto', 's_viol' => 'Violazioni / avvisi ArbZG',
			'vac' => 'Conto ferie', 'v_ent' => 'Spettanza annua', 'v_basis' => 'Calcolo', 'v_ent_scaled' => 'standard {days} giorni × {wd}/5 giorni lavorativi', 'v_carry' => 'Riporto anno precedente', 'v_expired' => 'di cui scaduti', 'v_taken' => 'godute', 'v_planned' => 'pianificate (approvate)', 'v_pending' => 'richieste', 'v_left' => 'Ferie residue',
			'proj' => 'Ore per progetto', 'no_project' => 'senza progetto', 'viol' => 'Verifica secondo la legge tedesca sull\'orario di lavoro', 'no_viol' => 'Nessuna violazione rilevata.',
			'sig_emp' => 'Dipendente', 'sig_mgr' => 'Responsabile', 'sig_line' => 'Data, firma',
			'confirmed' => 'Confermato elettronicamente da {name} il {at}', 'approved' => 'Approvato elettronicamente da {name} il {at}', 'reopened' => 'Riaperto da {name} il {at}',
			'st_open' => 'aperto', 'st_confirmed' => 'confermato dal dipendente', 'st_approved' => 'approvato', 'status' => 'Stato',
			'remote' => 'Remoto', 'loc_home' => 'Smart working', 'loc_customer' => 'Cliente', 'loc_trip' => 'Trasferta', 'legend' => 'Remoto = timbrato senza chiosco. Non è consulenza legale; la verifica non sostituisce un controllo proprio.',
			'page' => 'Pagina {n}', 'footer' => 'Creato con TimeGuardian', 'days' => 'giorni', 'print_hint' => 'Premi Ctrl+P (Mac: ⌘+P) per stampare. Il PDF è disponibile anche come download.',
			'download_pdf' => 'Scarica PDF',
			'months' => 'Gennaio,Febbraio,Marzo,Aprile,Maggio,Giugno,Luglio,Agosto,Settembre,Ottobre,Novembre,Dicembre', 'dows' => 'Lu,Ma,Me,Gi,Ve,Sa,Do',
		],
	];

	public static function t(string $key, string $lang, array $p = []): string {
		$s = self::L[Messages::lang($lang)][$key] ?? self::L['de'][$key] ?? $key;
		$map = [];
		foreach ($p as $k => $v) {
			$map['{' . $k . '}'] = (string)$v;
		}
		return strtr($s, $map);
	}

	/**
	 * How a scaled default entitlement is composed (company default × working days / 5), null when not scaled.
	 *
	 * @param array<string,mixed> $v
	 */
	public static function scaledNote(array $v, string $lang): ?string {
		if (($v['basis'] ?? '') !== 'default') {
			return null;
		}
		$wd = (int)($v['workdays'] ?? 5);
		$days = (int)($v['defaultDays'] ?? 0);
		if ($wd === 5 || $wd <= 0 || $days <= 0) {
			return null;
		}
		return self::t('v_ent_scaled', $lang, ['days' => $days, 'wd' => $wd]);
	}

	public static function monthLabel(string $ym, string $lang): string {
		$m = (int)substr($ym, 5, 2);
		return explode(',', self::t('months', $lang))[$m - 1] . ' ' . substr($ym, 0, 4);
	}

	/** 'DD.MM.YYYY' (de/it) or 'YYYY-MM-DD' (en) */
	public static function date(string $day, string $lang): string {
		return Messages::lang($lang) === 'en' ? $day : substr($day, 8, 2) . '.' . substr($day, 5, 2) . '.' . substr($day, 0, 4);
	}

	/** "7:30" */
	public static function hm(int $min): string {
		$neg = $min < 0;
		$min = abs($min);
		return ($neg ? '−' : '') . intdiv($min, 60) . ':' . str_pad((string)($min % 60), 2, '0', STR_PAD_LEFT);
	}

	public static function signed(int $min): string {
		return $min > 0 ? '+' . self::hm($min) : self::hm($min);
	}

	/** local date and time of an ISO instant */
	public static function at(?string $iso, string $tz, string $lang): string {
		if ($iso === null || $iso === '') {
			return '';
		}
		$ts = Dates::parseIso($iso);
		if ($ts === null) {
			return '';
		}
		return self::date(Tz::day($ts, Tz::zone($tz)), $lang) . ' ' . Tz::hm($ts, Tz::zone($tz));
	}

	/**
	 * One neutral row per day.
	 * @return list<array{day:string,date:string,dow:string,weekend:bool,start:string,end:string,pause:string,net:string,soll:string,delta:string,notes:string,remote:bool,bad:bool,hint:bool,netMin:int}>
	 */
	public static function rows(array $s): array {
		$lang = (string)$s['lang'];
		$dows = explode(',', self::t('dows', $lang));
		$names = $s['projectNames'] ?? [];
		$out = [];
		foreach ($s['days'] as $d) {
			$notes = [];
			if (!empty($d['holiday'])) {
				$notes[] = (string)$d['holiday']['name'];
			}
			if (!empty($d['absence'])) {
				$notes[] = Messages::kind((string)$d['absence']['kind'], $lang, $d['absence']['minutes'] ?? null)
					. (isset($d['absence']['takenMin']) ? ': ' . self::t('flex_taken', $lang, ['time' => self::hm((int)$d['absence']['takenMin'])]) : '');
			}
			$locs = [];
			$projs = [];
			foreach ($d['entries'] ?? [] as $e) {
				if (!empty($e['location'])) {
					$locs[self::t('loc_' . $e['location'], $lang)] = true;
				}
				if (!empty($e['project'])) {
					$projs[(string)($names[$e['project']] ?? $e['project'])] = true;
				}
			}
			if ($locs !== []) {
				$notes[] = self::t('remote', $lang) . ': ' . implode(', ', array_keys($locs));
			}
			if ($projs !== []) {
				$notes[] = implode(', ', array_keys($projs));
			}
			$bad = false;
			$hint = false;
			$vt = [];
			foreach ($d['violations'] ?? [] as $v) {
				if ($v['level'] === Rules::LEVEL_VIOLATION) {
					$bad = true;
					$vt[] = '! ' . $v['rule'];
				} else {
					$hint = true;
				}
			}
			if ($vt !== []) {
				array_unshift($notes, implode(' ', $vt));
			}
			$hasWork = (int)$d['netMin'] > 0 || !empty($d['entries']);
			$out[] = [
				'day' => (string)$d['day'],
				'date' => self::date((string)$d['day'], $lang),
				'dow' => $dows[(int)$d['dow']] ?? '',
				'weekend' => (int)$d['dow'] >= 5,
				'start' => (string)($d['firstHM'] ?? ''),
				'end' => (string)($d['lastHM'] ?? ''),
				'pause' => $hasWork ? self::hm((int)$d['pauseMin']) : '',
				'net' => $hasWork ? self::hm((int)$d['netMin']) : '',
				'soll' => (int)$d['sollMin'] > 0 ? self::hm((int)$d['sollMin']) : '',
				'delta' => ((int)$d['sollMin'] > 0 || $hasWork) ? self::signed((int)$d['deltaMin']) : '',
				'notes' => implode(' · ', $notes),
				'remote' => $locs !== [],
				'bad' => $bad,
				'hint' => $hint,
				'netMin' => (int)$d['netMin'],
			];
		}
		return $out;
	}

	/** @return list<array{day:string,level:string,text:string}> */
	public static function findings(array $s): array {
		$out = [];
		foreach ($s['days'] as $d) {
			foreach ($d['violations'] ?? [] as $v) {
				$out[] = ['day' => (string)$d['day'], 'level' => (string)$v['level'], 'text' => (string)$v['text']];
			}
		}
		return $out;
	}

	public static function summary(array $s): array {
		$rows = self::rows($s);
		$f = self::findings($s);
		$bad = count(array_filter($f, static fn ($x) => $x['level'] === Rules::LEVEL_VIOLATION));
		$flex = array_filter(array_map(static fn ($d) => $d['absence']['takenMin'] ?? null, $s['days']), static fn ($m) => $m !== null);
		return [
			'sollMin' => (int)$s['totals']['sollMin'],
			'netMin' => (int)$s['totals']['netMin'],
			'creditMin' => (int)$s['totals']['creditMin'],
			'deltaMin' => (int)$s['totals']['deltaMin'],
			'balanceMin' => (int)($s['balanceMin'] ?? 0),
			'flexMin' => $flex === [] ? null : array_sum($flex),
			'remoteDays' => count(array_filter($rows, static fn ($r) => $r['remote'])),
			'violations' => $bad,
			'hints' => count($f) - $bad,
			'pauseMin' => array_sum(array_map(static fn ($d) => (int)$d['pauseMin'], $s['days'])),
		];
	}

	/** file name like timesheet-2026-11-jdoe.pdf */
	public static function filename(string $ym, string $uid, string $ext = 'pdf'): string {
		$u = preg_replace('/[^A-Za-z0-9._-]+/', '_', $uid) ?: 'user';
		return 'timesheet-' . $ym . '-' . $u . '.' . $ext;
	}

	private static function signLines(array $s): array {
		$lang = (string)$s['lang'];
		$so = $s['signoff'] ?? [];
		$tz = (string)($s['timezone'] ?? Tz::DEFAULT);
		$emp = !empty($so['confirmedAt']) ? self::t('confirmed', $lang, ['name' => $so['confirmedByName'] ?? $so['confirmedBy'] ?? '', 'at' => self::at($so['confirmedAt'], $tz, $lang)]) : '';
		$mgr = !empty($so['approvedAt']) ? self::t('approved', $lang, ['name' => $so['approvedByName'] ?? $so['approvedBy'] ?? '', 'at' => self::at($so['approvedAt'], $tz, $lang)]) : '';
		return [$emp, $mgr];
	}

	// ------------------------------------------------------------------------------------------------- PDF

	public static function pdf(array $s, bool $compress = true): string {
		$lang = (string)$s['lang'];
		$tz = (string)($s['timezone'] ?? Tz::DEFAULT);
		$gen = (int)($s['generatedAt'] ?? time());
		$pdf = new Pdf(self::t('title', $lang) . ' ' . self::monthLabel((string)$s['ym'], $lang) . ' – ' . $s['name'], (string)$s['name'], $gen);
		$L = 12.0;
		$R = Pdf::W - 12.0;
		$page = 1;
		$footer = static function () use ($pdf, $lang, &$page, $L, $R): void {
			$pdf->setColor(0.45, 0.45, 0.45);
			$pdf->setFont(false, 7);
			$pdf->text($L, Pdf::H - 8, self::t('footer', $lang));
			$pdf->text($R, Pdf::H - 8, self::t('page', $lang, ['n' => $page]), 'R');
			$pdf->setColor(0, 0, 0);
		};
		$newPage = static function () use ($pdf, $footer, &$page): float {
			$footer();
			$pdf->addPage();
			$page++;
			return 16.0;
		};

		// header
		$pdf->setColor(0.07, 0.36, 0.61);
		$pdf->rect($L, 10, $R - $L, 1.2, 'F');
		$pdf->setColor(0, 0, 0);
		$pdf->setFont(true, 16);
		$pdf->text($L, 20, self::t('title', $lang));
		$pdf->setFont(true, 12);
		$pdf->text($R, 20, self::monthLabel((string)$s['ym'], $lang), 'R');
		$pdf->setFont(false, 9);
		$y = 27.0;
		$meta = [
			[self::t('person', $lang), $s['name'] . ' (' . $s['uid'] . ')'],
			[self::t('period', $lang), self::date((string)$s['days'][0]['day'], $lang) . ' – ' . self::date((string)end($s['days'])['day'], $lang)],
			[self::t('status', $lang), self::t('st_' . (string)($s['signoff']['state'] ?? 'open'), $lang)],
			[self::t('printed', $lang), self::at(Dates::iso($gen), $tz, $lang)],
		];
		if (isset($s['weeklyMin'])) {
			$meta[] = [self::t('target_week', $lang), self::hm((int)$s['weeklyMin']) . ' h'];
		}
		foreach (array_chunk($meta, 3) as $ci => $chunk) {
			$yy = $y;
			foreach ($chunk as $m) {
				$x = $L + $ci * 96;
				$pdf->setFont(true, 8.5);
				$pdf->text($x, $yy, $m[0] . ':');
				$pdf->setFont(false, 8.5);
				$pdf->textFit($x + 27, $yy, (string)$m[1], 66);
				$yy += 4.6;
			}
		}
		$y += 15;

		// table
		$cols = [['c_date', 19, 'L'], ['c_dow', 9, 'L'], ['c_start', 13, 'R'], ['c_end', 13, 'R'], ['c_pause', 13, 'R'], ['c_net', 14, 'R'], ['c_soll', 14, 'R'], ['c_delta', 15, 'R'], ['c_note', 0, 'L']];
		$used = 0;
		foreach ($cols as $c) {
			$used += $c[1];
		}
		$cols[8][1] = ($R - $L) - $used;
		$rh = 4.3;
		$head = static function (float $y) use ($pdf, $cols, $L, $R, $lang): float {
			$pdf->setColor(0.90, 0.93, 0.97);
			$pdf->rect($L, $y, $R - $L, 5.6, 'F');
			$pdf->setColor(0, 0, 0);
			$pdf->setFont(true, 7.5);
			$x = $L;
			foreach ($cols as $c) {
				$pdf->text($c[2] === 'R' ? $x + $c[1] - 1.2 : $x + 1.2, $y + 3.9, self::t($c[0], $lang), $c[2]);
				$x += $c[1];
			}
			return $y + 5.6;
		};
		$y = $head($y);
		$pdf->setLineWidth(0.15);
		foreach (self::rows($s) as $i => $r) {
			if ($y + $rh > Pdf::H - 16) {
				$y = $head($newPage());
			}
			if ($r['weekend']) {
				$pdf->setColor(0.95, 0.95, 0.95);
				$pdf->rect($L, $y, $R - $L, $rh, 'F');
			}
			if ($r['bad']) {
				$pdf->setColor(0.99, 0.91, 0.91);
				$pdf->rect($L, $y, $R - $L, $rh, 'F');
			}
			$pdf->setColor(0.82, 0.82, 0.82);
			$pdf->line($L, $y + $rh, $R, $y + $rh);
			$pdf->setColor(0, 0, 0);
			$pdf->setFont(false, 7);
			$vals = [$r['date'], $r['dow'], $r['start'], $r['end'], $r['pause'], $r['net'], $r['soll'], $r['delta'], $r['notes']];
			$x = $L;
			foreach ($cols as $ci => $c) {
				if ($ci === 8 && $r['bad']) {
					$pdf->setColor(0.70, 0.10, 0.10);
				}
				$tx = $c[2] === 'R' ? $x + $c[1] - 1.2 : $x + 1.2;
				$pdf->textFit($tx, $y + 3.1, (string)$vals[$ci], $c[1] - 2.4, $c[2]);
				$pdf->setColor(0, 0, 0);
				$x += $c[1];
			}
			$y += $rh;
		}
		// totals row
		$sum = self::summary($s);
		$pdf->setColor(0.90, 0.93, 0.97);
		$pdf->rect($L, $y, $R - $L, 5.6, 'F');
		$pdf->setColor(0, 0, 0);
		$pdf->setFont(true, 7.5);
		$pdf->text($L + 1.2, $y + 3.9, self::t('sum', $lang));
		$x = $L;
		$tot = [4 => self::hm($sum['pauseMin']), 5 => self::hm($sum['netMin']), 6 => self::hm($sum['sollMin']), 7 => self::signed($sum['deltaMin'])];
		foreach ($cols as $ci => $c) {
			if (isset($tot[$ci])) {
				$pdf->text($x + $c[1] - 1.2, $y + 3.9, $tot[$ci], 'R');
			}
			$x += $c[1];
		}
		$y += 11;

		// summary and vacation side by side
		$need = 40.0;
		if ($y + $need > Pdf::H - 16) {
			$y = $newPage();
		}
		$colW = ($R - $L - 6) / 2;
		$box = static function (float $x, float $y, string $title, array $lines) use ($pdf, $colW): float {
			$pdf->setFont(true, 9);
			$pdf->text($x, $y, $title);
			$pdf->setColor(0.07, 0.36, 0.61);
			$pdf->line($x, $y + 1.3, $x + $colW, $y + 1.3);
			$pdf->setColor(0, 0, 0);
			$yy = $y + 5.4;
			foreach ($lines as $ln) {
				$pdf->setFont(!empty($ln[2]), 8);
				$pdf->textFit($x, $yy, (string)$ln[0], $colW - 26);
				$pdf->text($x + $colW, $yy, (string)$ln[1], 'R');
				$yy += 4.0;
			}
			return $yy;
		};
		$left = [
			[self::t('s_soll', $lang), self::hm($sum['sollMin']) . ' h'],
			[self::t('s_net', $lang), self::hm($sum['netMin']) . ' h'],
			[self::t('s_credit', $lang), self::hm($sum['creditMin']) . ' h'],
			...($sum['flexMin'] === null ? [] : [[self::t('s_flex', $lang), self::hm($sum['flexMin']) . ' h']]),
			[self::t('s_delta', $lang), self::signed($sum['deltaMin']) . ' h', true],
			[self::t('s_balance', $lang), self::signed($sum['balanceMin']) . ' h', true],
			[self::t('s_remote', $lang), (string)$sum['remoteDays']],
			[self::t('s_viol', $lang), $sum['violations'] . ' / ' . $sum['hints']],
		];
		$y1 = $box($L, $y, self::t('summary', $lang), $left);
		$y2 = $y;
		$v = $s['vacation'] ?? null;
		if (is_array($v)) {
			$right = [
				[self::t('v_ent', $lang) . ' ' . $v['year'], $v['entitlement'] . ' ' . self::t('days', $lang)],
			];
			$scaled = self::scaledNote($v, $lang);
			if ($scaled !== null) {
				$right[] = [self::t('v_basis', $lang), $scaled];
			}
			$right[] = [self::t('v_carry', $lang), (string)$v['carry']];
			if ($v['carryExpired'] > 0) {
				$right[] = [self::t('v_expired', $lang), '−' . $v['carryExpired']];
			}
			$right[] = [self::t('v_taken', $lang), (string)$v['taken']];
			$right[] = [self::t('v_planned', $lang), (string)$v['planned']];
			$right[] = [self::t('v_pending', $lang), (string)$v['pending']];
			$right[] = [self::t('v_left', $lang), $v['remaining'] . ' ' . self::t('days', $lang), true];
			$y2 = $box($L + $colW + 6, $y, self::t('vac', $lang), $right);
		}
		$y = max($y1, $y2) + 3;

		// projects
		$projects = array_values(array_filter($s['projects'] ?? [], static fn ($p) => (int)$p['netMin'] > 0));
		if ($projects !== []) {
			if ($y + 10 + 4.3 * min(count($projects), 8) > Pdf::H - 16) {
				$y = $newPage();
			}
			$lines = array_map(static fn ($p) => [($p['project'] === '' ? self::t('no_project', $lang) : trim($p['project'] . ' ' . ($p['projectName'] !== $p['project'] ? $p['projectName'] : ''))), self::hm((int)$p['netMin']) . ' h'], $projects);
			$y = $box($L, $y, self::t('proj', $lang), $lines) + 3;
		}

		// findings
		$f = self::findings($s);
		if ($y + 14 > Pdf::H - 16) {
			$y = $newPage();
		}
		$pdf->setFont(true, 9);
		$pdf->text($L, $y, self::t('viol', $lang));
		$pdf->setColor(0.07, 0.36, 0.61);
		$pdf->line($L, $y + 1.3, $R, $y + 1.3);
		$pdf->setColor(0, 0, 0);
		$y += 5.4;
		$pdf->setFont(false, 8);
		if ($f === []) {
			$pdf->text($L, $y, self::t('no_viol', $lang));
			$y += 3.8;
		}
		foreach ($f as $x) {
			foreach ($pdf->wrap(self::date($x['day'], $lang) . '  ' . $x['text'], $R - $L - 4) as $k => $ln) {
				if ($y > Pdf::H - 18) {
					$y = $newPage();
					$pdf->setFont(false, 8);
				}
				if ($x['level'] === Rules::LEVEL_VIOLATION) {
					$pdf->setColor(0.70, 0.10, 0.10);
				}
				$pdf->text($L + ($k > 0 ? 4 : 0), $y, $ln);
				$pdf->setColor(0, 0, 0);
				$y += 3.8;
			}
		}
		$y += 1;

		// signatures
		if ($y + 22 > Pdf::H - 13) {
			$y = $newPage();
		}
		$y += 13;
		[$empText, $mgrText] = self::signLines($s);
		$w = ($R - $L - 16) / 2;
		foreach ([[$L, 'sig_emp', $empText], [$L + $w + 16, 'sig_mgr', $mgrText]] as $sg) {
			$pdf->setLineWidth(0.3);
			$pdf->line($sg[0], $y, $sg[0] + $w, $y);
			$pdf->setFont(false, 7.5);
			$pdf->text($sg[0], $y + 3.6, self::t($sg[1], $lang) . ' – ' . self::t('sig_line', $lang));
			if ($sg[2] !== '') {
				$pdf->setColor(0.07, 0.36, 0.61);
				$pdf->setFont(true, 7.5);
				foreach ($pdf->wrap($sg[2], $w) as $k => $ln) {
					$pdf->text($sg[0], $y - 2.2 - 3.6 * (count($pdf->wrap($sg[2], $w)) - 1 - $k), $ln);
				}
				$pdf->setColor(0, 0, 0);
			}
		}
		$y += 8;
		$pdf->setFont(false, 6.5);
		$pdf->setColor(0.45, 0.45, 0.45);
		$pdf->text($L, $y, self::t('legend', $lang));
		$pdf->setColor(0, 0, 0);
		$footer();
		return $pdf->output($compress);
	}

	// ------------------------------------------------------------------------------------------------- HTML

	private static function e(string $s): string {
		return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	/** complete print optimised HTML document (inline CSS only, no script) */
	public static function html(array $s, string $pdfUrl = ''): string {
		$lang = Messages::lang((string)$s['lang']);
		$tz = (string)($s['timezone'] ?? Tz::DEFAULT);
		$sum = self::summary($s);
		$title = self::t('title', $lang) . ' ' . self::monthLabel((string)$s['ym'], $lang) . ' – ' . $s['name'];
		$h = '<!doctype html><html lang="' . $lang . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<meta name="robots" content="noindex"><title>' . self::e($title) . '</title><style>'
			. '@page{size:A4 portrait;margin:12mm}*{box-sizing:border-box}body{font:12px/1.35 -apple-system,"Segoe UI",Helvetica,Arial,sans-serif;color:#111;margin:0;background:#eef1f5}'
			. '.sheet{max-width:210mm;margin:16px auto;background:#fff;padding:12mm;box-shadow:0 2px 12px rgba(0,0,0,.12)}'
			. 'h1{font-size:22px;margin:0}header{display:flex;justify-content:space-between;align-items:baseline;border-top:4px solid #125c9c;padding-top:8px}'
			. 'header .m{font-size:16px;font-weight:700}.meta{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:2px 16px;margin:10px 0 14px}.meta b{display:inline-block;min-width:110px}'
			. 'table{width:100%;border-collapse:collapse;font-size:11px}th{background:#e6edf7;text-align:left;padding:4px 5px}td{padding:3px 5px;border-bottom:1px solid #ddd;vertical-align:top}'
			. '.r{text-align:right;white-space:nowrap}tr.we td{background:#f3f3f3}tr.bad td{background:#fde8e8}tr.bad td.n{color:#a31a1a}tfoot td{background:#e6edf7;font-weight:700;border:0}'
			. '.cols{display:grid;grid-template-columns:1fr 1fr;gap:18px;margin-top:16px}h2{font-size:13px;border-bottom:1px solid #125c9c;padding-bottom:2px;margin:14px 0 6px}'
			. 'dl{display:grid;grid-template-columns:1fr auto;margin:0;gap:2px 8px}dd{margin:0;text-align:right}.strong{font-weight:700}ul{margin:0;padding-left:18px}li.bad{color:#a31a1a}'
			. '.sig{display:grid;grid-template-columns:1fr 1fr;gap:32px;margin-top:46px}.sig div{border-top:1px solid #111;padding-top:3px;font-size:10.5px;position:relative}'
			. '.sig .e{position:absolute;bottom:100%;margin-bottom:4px;color:#125c9c;font-weight:700}.legend{color:#666;font-size:10px;margin-top:14px}'
			. '.bar{max-width:210mm;margin:16px auto 0;display:flex;gap:12px;align-items:center;color:#333}.bar a{background:#125c9c;color:#fff;padding:6px 12px;border-radius:6px;text-decoration:none}'
			. '@media print{body{background:#fff}.sheet{box-shadow:none;margin:0;padding:0;max-width:none}.bar{display:none}tr{break-inside:avoid}.cols,.sig{break-inside:avoid}}'
			. '@media (max-width:700px){.sheet{padding:12px}.cols,.sig{grid-template-columns:1fr}td:nth-child(2),th:nth-child(2){display:none}}'
			. '</style></head><body>';
		$h .= '<div class="bar"><span>' . self::e(self::t('print_hint', $lang)) . '</span>' . ($pdfUrl !== '' ? '<a href="' . self::e($pdfUrl) . '">' . self::e(self::t('download_pdf', $lang)) . '</a>' : '') . '</div>';
		$h .= '<main class="sheet"><header><h1>' . self::e(self::t('title', $lang)) . '</h1><span class="m">' . self::e(self::monthLabel((string)$s['ym'], $lang)) . '</span></header>';
		$h .= '<div class="meta"><div><b>' . self::e(self::t('person', $lang)) . ':</b> ' . self::e($s['name'] . ' (' . $s['uid'] . ')') . '</div>'
			. '<div><b>' . self::e(self::t('status', $lang)) . ':</b> ' . self::e(self::t('st_' . (string)($s['signoff']['state'] ?? 'open'), $lang)) . '</div>'
			. '<div><b>' . self::e(self::t('printed', $lang)) . ':</b> ' . self::e(self::at(Dates::iso((int)($s['generatedAt'] ?? time())), $tz, $lang)) . '</div>'
			. (isset($s['weeklyMin']) ? '<div><b>' . self::e(self::t('target_week', $lang)) . ':</b> ' . self::e(self::hm((int)$s['weeklyMin'])) . ' h</div>' : '') . '</div>';
		$h .= '<table><thead><tr>';
		foreach (['c_date' => '', 'c_dow' => '', 'c_start' => 'r', 'c_end' => 'r', 'c_pause' => 'r', 'c_net' => 'r', 'c_soll' => 'r', 'c_delta' => 'r', 'c_note' => ''] as $k => $cls) {
			$h .= '<th' . ($cls ? ' class="r"' : '') . '>' . self::e(self::t($k, $lang)) . '</th>';
		}
		$h .= '</tr></thead><tbody>';
		foreach (self::rows($s) as $r) {
			$cls = trim(($r['weekend'] ? 'we ' : '') . ($r['bad'] ? 'bad' : ''));
			$h .= '<tr' . ($cls !== '' ? ' class="' . $cls . '"' : '') . '><td>' . self::e($r['date']) . '</td><td>' . self::e($r['dow']) . '</td><td class="r">' . self::e($r['start']) . '</td><td class="r">' . self::e($r['end'])
				. '</td><td class="r">' . self::e($r['pause']) . '</td><td class="r">' . self::e($r['net']) . '</td><td class="r">' . self::e($r['soll']) . '</td><td class="r">' . self::e($r['delta']) . '</td><td class="n">' . self::e($r['notes']) . '</td></tr>';
		}
		$h .= '</tbody><tfoot><tr><td colspan="4">' . self::e(self::t('sum', $lang)) . '</td><td class="r">' . self::hm($sum['pauseMin']) . '</td><td class="r">' . self::hm($sum['netMin']) . '</td><td class="r">' . self::hm($sum['sollMin'])
			. '</td><td class="r">' . self::e(self::signed($sum['deltaMin'])) . '</td><td></td></tr></tfoot></table>';
		$dl = static function (array $lines): string {
			$o = '<dl>';
			foreach ($lines as $l) {
				$c = !empty($l[2]) ? ' class="strong"' : '';
				$o .= '<dt' . $c . '>' . self::e((string)$l[0]) . '</dt><dd' . $c . '>' . self::e((string)$l[1]) . '</dd>';
			}
			return $o . '</dl>';
		};
		$h .= '<div class="cols"><section><h2>' . self::e(self::t('summary', $lang)) . '</h2>' . $dl([
			[self::t('s_soll', $lang), self::hm($sum['sollMin']) . ' h'], [self::t('s_net', $lang), self::hm($sum['netMin']) . ' h'], [self::t('s_credit', $lang), self::hm($sum['creditMin']) . ' h'],
			...($sum['flexMin'] === null ? [] : [[self::t('s_flex', $lang), self::hm($sum['flexMin']) . ' h']]),
			[self::t('s_delta', $lang), self::signed($sum['deltaMin']) . ' h', true], [self::t('s_balance', $lang), self::signed($sum['balanceMin']) . ' h', true],
			[self::t('s_remote', $lang), (string)$sum['remoteDays']], [self::t('s_viol', $lang), $sum['violations'] . ' / ' . $sum['hints']],
		]) . '</section>';
		$v = $s['vacation'] ?? null;
		if (is_array($v)) {
			$lines = [[self::t('v_ent', $lang) . ' ' . $v['year'], $v['entitlement'] . ' ' . self::t('days', $lang)]];
			$scaled = self::scaledNote($v, $lang);
			if ($scaled !== null) {
				$lines[] = [self::t('v_basis', $lang), $scaled];
			}
			$lines[] = [self::t('v_carry', $lang), (string)$v['carry']];
			if ($v['carryExpired'] > 0) {
				$lines[] = [self::t('v_expired', $lang), '−' . $v['carryExpired']];
			}
			array_push($lines, [self::t('v_taken', $lang), (string)$v['taken']], [self::t('v_planned', $lang), (string)$v['planned']], [self::t('v_pending', $lang), (string)$v['pending']],
				[self::t('v_left', $lang), $v['remaining'] . ' ' . self::t('days', $lang), true]);
			$h .= '<section><h2>' . self::e(self::t('vac', $lang)) . '</h2>' . $dl($lines) . '</section>';
		}
		$h .= '</div>';
		$projects = array_values(array_filter($s['projects'] ?? [], static fn ($p) => (int)$p['netMin'] > 0));
		if ($projects !== []) {
			$h .= '<h2>' . self::e(self::t('proj', $lang)) . '</h2>' . $dl(array_map(static fn ($p) => [($p['project'] === '' ? self::t('no_project', $lang) : trim($p['project'] . ' ' . ($p['projectName'] !== $p['project'] ? $p['projectName'] : ''))), self::hm((int)$p['netMin']) . ' h'], $projects));
		}
		$f = self::findings($s);
		$h .= '<h2>' . self::e(self::t('viol', $lang)) . '</h2>';
		if ($f === []) {
			$h .= '<p>' . self::e(self::t('no_viol', $lang)) . '</p>';
		} else {
			$h .= '<ul>';
			foreach ($f as $x) {
				$h .= '<li' . ($x['level'] === Rules::LEVEL_VIOLATION ? ' class="bad"' : '') . '>' . self::e(self::date($x['day'], $lang) . ' – ' . $x['text']) . '</li>';
			}
			$h .= '</ul>';
		}
		[$emp, $mgr] = self::signLines($s);
		$h .= '<div class="sig"><div>' . ($emp !== '' ? '<span class="e">' . self::e($emp) . '</span>' : '') . self::e(self::t('sig_emp', $lang) . ' – ' . self::t('sig_line', $lang)) . '</div>'
			. '<div>' . ($mgr !== '' ? '<span class="e">' . self::e($mgr) . '</span>' : '') . self::e(self::t('sig_mgr', $lang) . ' – ' . self::t('sig_line', $lang)) . '</div></div>';
		$h .= '<p class="legend">' . self::e(self::t('legend', $lang)) . ' ' . self::e(self::t('footer', $lang)) . '</p></main></body></html>';
		return $h;
	}
}
