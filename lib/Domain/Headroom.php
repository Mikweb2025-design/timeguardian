<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Headroom: how much somebody may still work before it becomes a problem. This class turns bookings into the facts the
 * page needs (one classified day after another); the corridor itself is bent in the browser (core.hrSolve). No I/O.
 *
 * All minutes are elapsed minutes after the local midnight of their day, so nights with a clock change keep their true
 * length. Every limit comes from Rules, the running day from Feierabend, the usual day from Elastic.
 *
 * Average of § 3 sentence 2 ArbZG (8 h per working day, Monday to Saturday):
 * - every Monday to Saturday gives 8 h ("allow"), worked or not; flex time and free weekdays therefore balance
 * - vacation, sick leave and public holidays give nothing and take nothing (BVerwG 8 C 13.17); hours worked there count
 * - Sundays give nothing, hours worked there count (§ 11 (2))
 * - days without a complete booking and trips without a booking are unknown: left out, never counted as free
 */
final class Headroom {
	/** days sent back to the browser: six calendar months plus the four days drawn before today */
	public const PAST_DAYS = 190;
	/** days read: one year, to recognise night workers and worked Sundays */
	public const READ_DAYS = 366;
	public const AHEAD = 14;
	public const RECENT = 4;

	public const WINDOWS = ['24w', '6m', '4w'];
	/** § 2 (5) no. 2: night worker from 48 nights a year on, a night counts above two hours (§ 2 (4)) */
	public const NIGHTS = 48;
	public const NIGHT_MIN = 120;
	/** the average limits nothing before this many days of bookings */
	public const MIN_SPAN = 28;
	/** blocks closer together than this are one shift, also over midnight */
	public const SAME_SHIFT = Rules::MIN_GAP_BREAK;

	/** first day of the period that ends on $day */
	public static function windowStart(string $day, string $win): string {
		if ($win !== '6m') {
			return Dates::add($day, $win === '4w' ? -27 : -167);
		}
		$m = (int)substr($day, 0, 4) * 12 + (int)substr($day, 5, 2) - 1 - 6;
		$first = sprintf('%04d-%02d-01', intdiv($m, 12), $m % 12 + 1);
		$last = (int)substr((string)(Dates::monthRange(substr($first, 0, 7))[1] ?? $first), 8, 2);
		return Dates::add($first, min((int)substr($day, 8, 2), $last));
	}

	/**
	 * Highest net time of one day. $surplus = allowed minus worked over the days of the period before it.
	 * @return array{cap:int,rule:string} rule: day10 | avg
	 */
	public static function limit(int $surplus, int $allow, int $span, string $win): array {
		if ($span >= ($win === '4w' ? 27 : self::MIN_SPAN) && $allow + $surplus < Rules::DAY_LIMIT) {
			// eight hours stay allowed (§ 3 sentence 1), only the part above needs to be balanced
			return ['cap' => max(Rules::DAY_HINT, $allow + $surplus), 'rule' => 'avg'];
		}
		return ['cap' => Rules::DAY_LIMIT, 'rule' => 'day10'];
	}

	/** length of a local day and its clock change. @return array{len:int,dst:?array{at:int,by:int}} */
	public static function dayLength(string $day, \DateTimeZone $tz): array {
		$a = Tz::midnight($day, $tz);
		$b = Tz::midnight(Dates::add($day, 1), $tz);
		$len = intdiv($b - $a, 60);
		$dst = null;
		if ($len !== 1440) {
			$tr = $tz->getTransitions($a, $b) ?: [];
			$dst = isset($tr[1]) ? ['at' => intdiv($tr[1]['ts'] - $a, 60), 'by' => 1440 - $len] : null;
		}
		return ['len' => $len, 'dst' => $dst];
	}

	/**
	 * A shift that goes on over midnight stays one shift, even when a project switch started a new booking there.
	 * @param list<array{day:string,startTs:int,endTs:?int,pauseMin:int}> $entries
	 * @return list<array{day:string,startMin:int,endMin:?int,pauseMin:int}>
	 */
	public static function rows(array $entries, \DateTimeZone $tz): array {
		usort($entries, static fn ($a, $b) => $a['startTs'] <=> $b['startTs']);
		$out = [];
		$day = null;
		$end = null;
		foreach ($entries as $e) {
			if ($day === null || $end === null || $e['startTs'] - $end >= self::SAME_SHIFT * 60 || Dates::diff($day, $e['day']) !== 1) {
				$day = $e['day'];
			}
			$end = $e['endTs'];
			$out[] = ['day' => $day, 'startMin' => Tz::offsetMin($e['startTs'], $day, $tz), 'endMin' => $end === null ? null : Tz::offsetMin($end, $day, $tz), 'pauseMin' => $e['pauseMin']];
		}
		return $out;
	}

	/** days with more than two hours between 23:00 and 6:00 */
	public static function nights(array $rows): int {
		$by = [];
		foreach ($rows as $r) {
			if ($r['endMin'] === null) {
				continue;
			}
			foreach ([-60, 1380, 2820] as $n) {
				$by[$r['day']] = ($by[$r['day']] ?? 0) + max(0, min($r['endMin'], $n + 420) - max($r['startMin'], $n));
			}
		}
		return count(array_filter($by, static fn ($m) => $m > self::NIGHT_MIN));
	}

	/**
	 * @param array{nowTs:int,tz:\DateTimeZone,weeklyMin:int,mask:int,entryDay:?string,exitDay:?string,state:string,sinceTs:?int,pauseSinceTs:?int,
	 *   entries:list<array>,holidays:array<string,string>,absences:list<array>} $in absences as in Balance::expandAbsences plus status
	 */
	public static function model(array $in): array {
		$tz = $in['tz'];
		$today = Tz::day($in['nowTs'], $tz);
		$rows = self::rows($in['entries'], $tz);
		$booked = Elastic::byDay($rows);

		// the day that is being worked on: yesterday while a night shift is running
		$anchor = $today;
		$y = Dates::add($today, -1);
		$nowY = Tz::offsetMin($in['nowTs'], $y, $tz);
		if (($booked[$y]['open'] ?? false) && $nowY - $booked[$y]['start'] < LiveWarnings::FORGOT_AT) {
			$anchor = $y;
		}
		$now = Tz::offsetMin($in['nowTs'], $anchor, $tz);
		$from = Dates::add($anchor, -self::PAST_DAYS);
		$last = Dates::add($today, self::AHEAD);
		$end = Dates::add(Dates::monday($last), 6);
		$first = $booked === [] ? null : min(array_keys($booked));
		if ($in['entryDay'] !== null && $first !== null) {
			$first = max($first, min($in['entryDay'], $anchor));
		}

		$worked = self::worked($rows, $tz, $anchor, $now);
		$approved = array_values(array_filter($in['absences'], static fn ($a) => $a['status'] === 'approved'));
		$abs = Balance::expandAbsences($approved, $from, $end);
		$asked = Balance::expandAbsences(array_values(array_filter($in['absences'], static fn ($a) => $a['status'] === 'pending')), $from, $end);

		$days = [];
		for ($d = $from; $d <= $end; $d = Dates::add($d, 1)) {
			$days[$d] = self::classify($d, $in, $anchor, $first, $booked[$d] ?? null, $abs[$d] ?? null);
		}
		self::neutralWeekends($days, $in['mask']);

		$past = [];
		for ($d = $from; $d < $anchor; $d = Dates::add($d, 1)) {
			$past[] = [$days[$d]['net'], $days[$d]['allow'], $days[$d]['code'], isset($worked[$d]) ? 1 : 0];
		}
		$usual = Elastic::usual($booked, $today);
		$recent = [];
		for ($i = self::RECENT; $i > 0; $i--) {
			$d = Dates::add($anchor, -$i);
			$b = $booked[$d] ?? null;
			$ok = $b !== null && !$b['open'];
			$recent[] = ['day' => $d, 'kind' => $days[$d]['kind'], 'label' => $days[$d]['label'], 'soll' => $days[$d]['soll'], 'missing' => $days[$d]['code'] === 'm', 'start' => $ok ? $b['start'] : null, 'end' => $ok ? $b['end'] : null,
				'net' => $ok ? $b['net'] : 0, 'pause' => $ok ? $b['pause'] : 0] + self::dayLength($d, $tz);
		}
		$plan = [];
		for ($d = $anchor; $d <= $last; $d = Dates::add($d, 1)) {
			$u = $usual['week'][Dates::dow($d)];
			$x = ['day' => $d, 'kind' => $days[$d]['kind'], 'label' => $days[$d]['label'], 'soll' => $days[$d]['soll'], 'allow' => $days[$d]['allow'],
				'requested' => $days[$d]['kind'] === 'work' ? ($asked[$d]['kind'] ?? null) : null, 'state' => 'plan', 'onPause' => false,
				'net' => 0, 'pause' => 0, 'start' => null, 'end' => null, 'blockStart' => null, 'worked' => isset($worked[$d]),
				'usualStart' => $u['start'], 'usualPause' => $u['pause']] + self::dayLength($d, $tz);
			if ($d === $anchor && isset($booked[$d])) {
				$x = array_merge($x, self::running($rows, $d, $now, $x['soll'], $in, $booked[$d]));
			}
			$plan[] = $x;
		}
		$nights = self::nights($rows);
		return [
			'today' => $today,
			'anchor' => $anchor,
			'nowMin' => $now,
			'first' => $first,
			'historyDays' => $usual['days'],
			'nights' => $nights,
			'window' => $nights >= self::NIGHTS ? '4w' : '24w',
			'pastFrom' => $from,
			'past' => $past,
			'recent' => $recent,
			'days' => $plan,
		];
	}

	/** calendar days touched by work (Sunday and holiday rest run from 0 to 24 h). @return array<string,true> */
	private static function worked(array $rows, \DateTimeZone $tz, string $anchor, int $now): array {
		$out = [];
		foreach ($rows as $r) {
			$e = $r['endMin'] ?? ($r['day'] === $anchor ? $now : null);
			if ($e === null || $e <= $r['startMin']) {
				continue;
			}
			$len = $e > 1380 ? self::dayLength($r['day'], $tz)['len'] : 1440;
			if ($r['startMin'] < $len) {
				$out[$r['day']] = true;
			}
			if ($e > $len) {
				$out[Dates::add($r['day'], 1)] = true;
			}
		}
		return $out;
	}

	/** @return array{kind:string,label:?string,soll:int,net:int,allow:int,code:string} */
	private static function classify(string $d, array $in, string $anchor, ?string $first, ?array $b, ?array $a): array {
		$soll = Balance::target($d, $in['weeklyMin'], $in['mask'], $in['holidays']);
		$employed = ($in['entryDay'] === null || $d >= $in['entryDay']) && ($in['exitDay'] === null || $d <= $in['exitDay']);
		if (!$employed) {
			$soll = 0;
		}
		$sunday = Dates::dow($d) === 6;
		$holiday = $in['holidays'][$d] ?? null;
		$kind = $sunday ? 'sunday' : ($holiday !== null ? 'holiday' : ($soll > 0 ? 'work' : 'off'));
		$label = $holiday;
		$away = false;
		if ($a !== null && ($soll > 0 || $kind === 'off')) {
			if (isset($a['minutes'])) {
				$soll -= min($soll, $a['minutes']);
			} elseif (in_array($a['kind'], Balance::CREDIT_KINDS, true)) {
				$away = true;
				$kind = $sunday ? 'sunday' : 'absence';
				$label = $a['kind'];
				$soll = 0;
			} elseif ($soll > 0) {
				$kind = 'flex';
				$label = 'flex';
				$soll = 0;
			}
		}
		$isPast = $d < $anchor;
		$open = $b !== null && $b['open'] && $isPast;
		$net = $isPast && $b !== null ? $b['net'] : 0;
		$werktag = !$sunday && $holiday === null;
		$code = $sunday ? 's' : ($holiday !== null ? 'h' : 'w');
		$allow = $werktag ? Rules::DAY_HINT : 0;
		if (($isPast && ($first === null || $d < $first)) || !$employed) {
			$code = 'x';
			$allow = min($allow, $net);
		} elseif ($werktag && $away && !($a['kind'] === 'trip' && $net > 0)) {
			$code = 'a';
			$allow = min(Rules::DAY_HINT, $net);
		} elseif ($open || ($isPast && $b === null && $kind === 'work' && $soll > 0)) {
			$code = 'm';
			$allow = min($allow, $net);
		}
		return ['kind' => $kind, 'label' => $label, 'soll' => $soll, 'net' => $net, 'allow' => $allow, 'code' => $code];
	}

	/** the free Saturday of a week of vacation or illness belongs to the absence: it must not balance anything */
	private static function neutralWeekends(array &$days, int $mask): void {
		$weeks = [];
		foreach ($days as $d => $x) {
			$weeks[Dates::monday($d)][] = $d;
		}
		foreach ($weeks as $list) {
			$own = array_filter($list, static fn ($d) => $mask >> Dates::dow($d) & 1 && Dates::dow($d) < 6 && !in_array($days[$d]['code'], ['h', 'x'], true));
			if ($own === [] || array_filter($own, static fn ($d) => $days[$d]['code'] !== 'a') !== []) {
				continue;
			}
			foreach ($list as $d) {
				if ($days[$d]['code'] === 'w' && $days[$d]['net'] === 0 && !($mask >> Dates::dow($d) & 1)) {
					$days[$d]['code'] = 'a';
					$days[$d]['allow'] = 0;
				}
			}
		}
	}

	/** the day in progress, with the numbers of the clock-out calculator */
	private static function running(array $rows, string $day, int $now, int $soll, array $in, array $b): array {
		$segs = array_values(array_filter($rows, static fn ($r) => $r['day'] === $day));
		$off = static fn (?int $ts): ?int => $ts === null ? null : Tz::offsetMin($ts, $day, $in['tz']);
		$pause = $in['state'] === PunchMachine::ON_PAUSE ? $off($in['pauseSinceTs']) : null;
		$f = Feierabend::calculate($segs, $now, $soll, $in['state'], $pause);
		$out = ['state' => $b['open'] ? 'running' : 'done', 'onPause' => $pause !== null, 'net' => $f['netMin'], 'pause' => $f['pauseMin'], 'start' => $b['start'], 'end' => $b['open'] ? null : $b['end']];
		if ($b['open'] && $pause === null) {
			// start of the stretch without a break (§ 4 sentence 3); unknown when a break was only noted as minutes
			$at = $off($in['sinceTs']) ?? $b['start'];
			$noted = false;
			for ($i = count($segs) - 1; $i >= 0; $i--) {
				$e = $segs[$i]['endMin'];
				if ($e !== null && $at - $e >= Rules::MIN_GAP_BREAK) {
					break;
				}
				$noted = $noted || ($segs[$i]['pauseMin'] > 0 && $segs[$i]['startMin'] < $at && $e !== null);
				if ($e !== null) {
					$at = min($at, $segs[$i]['startMin']);
				}
			}
			$out['blockStart'] = $noted ? null : $at;
		}
		return $out;
	}

	/**
	 * One line for the team view, from the same model the person sees.
	 * @return array{level:string,reasons:list<string>,state:string,netMin:int,capMin:int,rule:string,leftMin:int,avgMin:?int,surplusMin:int,weekMin:int,missing:int,window:string}
	 */
	public static function summary(array $m): array {
		$win = $m['window'];
		$start = self::windowStart($m['anchor'], $win);
		$sum = $net = $allow = $week = $missing = 0;
		$monday = Dates::monday($m['anchor']);
		foreach ($m['past'] as $i => $p) {
			$d = Dates::add($m['pastFrom'], $i);
			if ($d >= $start) {
				$net += $p[0];
				$allow += $p[1];
				$missing += $p[2] === 'm' ? 1 : 0;
			}
			$week += $d >= $monday ? $p[0] : 0;
		}
		$sum = $allow - $net;
		$t = $m['days'][0];
		$span = $m['first'] === null ? 0 : max(0, Dates::diff(max($m['first'], $start), $m['anchor']));
		$l = self::limit($sum, $t['allow'], $span, $win);
		$enough = $span >= ($win === '4w' ? 27 : self::MIN_SPAN) && $allow > 0;
		$prev = $m['recent'][self::RECENT - 1];
		$now = [];
		$soon = [];
		if ($t['net'] > $l['cap']) {
			$now[] = 'over';
		} elseif ($t['state'] === 'running' && $l['cap'] - $t['net'] <= 60) {
			$now[] = 'near';
		}
		if ($enough && $sum < 0) {
			$now[] = 'avg';
		} elseif ($enough && $sum < 960) {
			$soon[] = 'low';
		}
		if ($t['start'] !== null && $prev['end'] !== null && $prev['len'] - $prev['end'] + $t['start'] < Rules::REST_MIN) {
			$now[] = 'rest';
		}
		if ($week + $t['net'] > Rules::WEEK_LIMIT - 240) {
			$soon[] = 'week';
		}
		return ['level' => $now !== [] ? 'now' : ($soon !== [] ? 'soon' : ($m['first'] === null ? 'none' : 'ok')), 'reasons' => array_merge($now, $soon), 'state' => $t['state'] === 'plan' ? 'none' : $t['state'],
			'netMin' => $t['net'], 'capMin' => $l['cap'], 'rule' => $l['rule'], 'leftMin' => max(0, $l['cap'] - $t['net']), 'avgMin' => $enough ? (int)round($net * Rules::DAY_HINT / $allow) : null,
			'surplusMin' => $sum, 'weekMin' => $week + $t['net'], 'missing' => $missing, 'window' => $win];
	}
}
