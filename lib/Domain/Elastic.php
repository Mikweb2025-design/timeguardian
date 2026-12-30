<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Elastic week: what the planner needs to know about one week of one person. Pure; the arithmetic of bending the
 * week runs in the browser (core.elasticSolve). All times are minutes after local midnight of the day.
 *
 * Input rows: ['day'=>Y-m-d,'startMin'=>int,'endMin'=>?int,'pauseMin'=>int] (endMin null = still running).
 */
final class Elastic {
	/** weeks of own bookings the usual day is taken from */
	public const HISTORY_DAYS = 84;
	public const MAX_WEEKS = 8;
	/** bookings needed before a weekday (or any day) counts as a habit */
	public const MIN_WEEKDAY = 3;
	public const MIN_ANY = 5;
	public const DEFAULT_START = 510;
	/** widest daily window: with it, two planned days always keep the 11 h rest of § 5 */
	public const MAX_WINDOW = 1440 - Rules::REST_MIN;

	/**
	 * One booking day: first start, last end, net and everything in between that was not work.
	 * @return array<string,array{start:int,end:int,net:int,pause:int,open:bool}>
	 */
	public static function byDay(array $rows): array {
		$out = [];
		foreach ($rows as $r) {
			$d = (string)$r['day'];
			$s = (int)$r['startMin'];
			$open = ($r['endMin'] ?? null) === null;
			$e = $open ? $s : (int)$r['endMin'];
			if (!isset($out[$d])) {
				$out[$d] = ['start' => $s, 'end' => $e, 'net' => 0, 'pause' => 0, 'open' => false];
			}
			$out[$d]['start'] = min($out[$d]['start'], $s);
			$out[$d]['end'] = max($out[$d]['end'], $e);
			$out[$d]['net'] += $open ? 0 : max(0, $e - $s - (int)$r['pauseMin']);
			$out[$d]['open'] = $out[$d]['open'] || $open;
		}
		foreach ($out as &$x) {
			$x['pause'] = max(0, $x['end'] - $x['start'] - $x['net']);
		}
		return $out;
	}

	/** @param list<int> $l */
	private static function median(array $l): int {
		sort($l);
		$n = count($l);
		return $n % 2 === 1 ? $l[intdiv($n, 2)] : intdiv($l[$n / 2 - 1] + $l[$n / 2], 2);
	}

	/**
	 * Usual start and break per weekday (0 = Monday), from finished days before $today.
	 * @param array<string,array{start:int,end:int,net:int,pause:int,open:bool}> $days
	 * @return array{days:int,week:array<int,array{start:int,pause:int,source:string}>}
	 */
	public static function usual(array $days, string $today): array {
		$from = Dates::add($today, -self::HISTORY_DAYS);
		$all = [];
		$by = [];
		foreach ($days as $d => $x) {
			if ($d < $from || $d >= $today || $x['open'] || $x['net'] <= 0) {
				continue;
			}
			$all[] = $x;
			$by[Dates::dow($d)][] = $x;
		}
		$pick = static fn (array $l, string $source): array => [
			'start' => (int)(round(self::median(array_column($l, 'start')) / 5) * 5),
			// the usual break only matters on days long enough to need one
			'pause' => (int)(round(self::median(array_column(array_filter($l, static fn ($x) => $x['net'] > Rules::BREAK30_AT), 'pause') ?: [0]) / 5) * 5),
			'source' => $source,
		];
		$week = [];
		for ($i = 0; $i < 7; $i++) {
			if (count($by[$i] ?? []) >= self::MIN_WEEKDAY) {
				$week[$i] = $pick($by[$i], 'weekday');
			} elseif (count($all) >= self::MIN_ANY) {
				$week[$i] = $pick($all, 'all');
			} else {
				$week[$i] = ['start' => self::DEFAULT_START, 'pause' => 0, 'source' => 'default'];
			}
		}
		return ['days' => count($all), 'week' => $week];
	}

	/**
	 * The seven days of the week starting at $monday.
	 *
	 * @param array{monday:string,today:string,nowMin:int,weeklyMin:int,mask:int,entryDay:?string,exitDay:?string,pauseSinceMin:?int,
	 *   rows:list<array>,holidays:array<string,string>,absences:list<array{kind:string,fromDay:string,toDay:string,status:string,minutes?:?int}>} $in
	 * @return array{historyDays:int,prevEndMin:?int,window:array{earliest:int,latest:int},days:list<array>}
	 */
	public static function week(array $in): array {
		$monday = $in['monday'];
		$today = $in['today'];
		$now = $in['nowMin'];
		$booked = self::byDay($in['rows']);
		$usual = self::usual($booked, $today);
		$first = $booked === [] ? null : min(array_keys($booked));
		$days = [];
		for ($i = 0; $i < 7; $i++) {
			$d = Dates::add($monday, $i);
			$soll = Balance::target($d, $in['weeklyMin'], $in['mask'], $in['holidays']);
			if (($in['entryDay'] !== null && $d < $in['entryDay']) || ($in['exitDay'] !== null && $d > $in['exitDay'])) {
				$soll = 0;
			}
			$kind = $soll > 0 ? 'work' : 'off';
			$label = null;
			if (isset($in['holidays'][$d])) {
				$kind = 'holiday';
				$label = $in['holidays'][$d];
			}
			$requested = null;
			$flexMin = 0;
			if ($kind === 'work') {
				foreach ($in['absences'] as $a) {
					if ($a['status'] === 'rejected' || $a['fromDay'] > $d || $a['toDay'] < $d) {
						continue;
					}
					if ($a['status'] !== 'approved') {
						$requested = $a['kind'];
						continue;
					}
					if (isset($a['minutes'])) {
						// a few hours of flex time: still a working day, the plan just needs less of it
						$flexMin = min($soll, (int)$a['minutes']);
						$soll -= $flexMin;
						continue;
					}
					$credit = in_array($a['kind'], Balance::CREDIT_KINDS, true);
					$kind = $credit ? 'absence' : 'flex';
					$label = $a['kind'];
					if ($credit) {
						break;
					}
				}
			}
			$u = $usual['week'][$i];
			$x = ['day' => $d, 'kind' => $kind, 'label' => $label, 'requested' => $requested, 'flexMin' => $flexMin, 'soll' => $soll, 'state' => 'open',
				'net' => 0, 'start' => null, 'end' => null, 'pause' => 0, 'missing' => false,
				'usualStart' => $u['start'], 'usualPause' => $u['pause'], 'usualSource' => $u['source']];
			$b = $booked[$d] ?? null;
			if ($d < $today) {
				$x['state'] = 'done';
				if ($b !== null && !$b['open']) {
					$x = array_merge($x, ['net' => $b['net'], 'start' => $b['start'], 'end' => $b['end'], 'pause' => $b['pause']]);
				} else {
					// forgotten clock-out, or a working day without any booking: counted as 0 and said so
					$x['missing'] = $b !== null || ($kind === 'work' && $first !== null && $d >= $first);
				}
			} elseif ($d === $today && $b !== null) {
				if ($b['open']) {
					$clip = $in['pauseSinceMin'] ?? $now;
					$net = 0;
					foreach ($in['rows'] as $r) {
						if ($r['day'] === $d) {
							$net += max(0, (int)(($r['endMin'] ?? null) ?? $clip) - (int)$r['startMin'] - (int)$r['pauseMin']);
						}
					}
					$x = array_merge($x, ['state' => 'running', 'net' => $net, 'start' => $b['start'], 'pause' => max(0, $now - $b['start'] - $net)]);
				} else {
					$x = array_merge($x, ['state' => 'done', 'net' => $b['net'], 'start' => $b['start'], 'end' => $b['end'], 'pause' => $b['pause']]);
				}
			}
			$days[] = $x;
		}
		$prev = $booked[Dates::add($monday, -1)] ?? null;
		return [
			'historyDays' => $usual['days'],
			'prevEndMin' => $prev === null || $prev['open'] ? null : $prev['end'] - 1440,
			'window' => self::window($days),
			'days' => $days,
		];
	}

	/** a sensible daily window around the usual start: one hour earlier, twelve hours long */
	public static function window(array $days): array {
		$starts = [];
		foreach ($days as $x) {
			if ($x['kind'] === 'work' && $x['state'] !== 'done') {
				$starts[] = $x['usualStart'];
			}
		}
		$start = $starts === [] ? self::DEFAULT_START : self::median($starts);
		$earliest = max(0, min(1440 - 720, intdiv(max(0, $start - 60), 30) * 30));
		return ['earliest' => $earliest, 'latest' => $earliest + 720];
	}
}
