<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Smart Fix: finds the usual mistakes in one person's own bookings and proposes a concrete repair that respects the
 * Arbeitszeitgesetz. No I/O; the caller applies a fix through the normal (audited) entry, correction or absence API.
 *
 * Kinds
 *  - forgot_out    an entry is still open on an earlier day, or has been running for 12 h: suggests the person's usual
 *                  end time (median of the same weekday), capped at 10 h net, with the break § 4 requires
 *  - missing_break a day with more than 6 h (9 h) of work and less than 30 (45) minutes of break: adds the missing minutes
 *  - double_scan   a closed entry shorter than 3 minutes (two scans in a row): deletes it
 *  - missing_day   a past working day without bookings, absence or holiday: proposes a booking with the usual times
 *
 * Entry rows: ['id','day','startTs','endTs'(null = open),'pauseMin']
 */
final class Anomalies {
	public const KINDS = ['forgot_out', 'missing_break', 'double_scan', 'missing_day'];
	public const MODES = ['correction', 'edit', 'delete', 'add'];
	/** a running block this long is a forgotten clock-out (same threshold as the live warning) */
	public const FORGOT_MIN = LiveWarnings::FORGOT_AT;
	/** closed entries shorter than this are double scans */
	public const SHORT_MIN = 3;
	/** how far back missing days are reported */
	public const MISSING_BACK_DAYS = 14;
	/** at most this many missing days are reported (the most recent ones) */
	public const MISSING_MAX = 5;
	public const MAX = 12;

	/** break § 4 ArbZG requires for a gross working stretch of $grossMin minutes */
	public static function requiredBreak(int $grossMin): int {
		if ($grossMin <= 360) {
			return 0;
		}
		return $grossMin - 30 <= 540 ? 30 : 45;
	}

	/** median of a list of ints (lower middle for even counts), null when empty */
	public static function median(array $v): ?int {
		if ($v === []) {
			return null;
		}
		sort($v);
		return (int)$v[intdiv(count($v) - 1, 2)];
	}

	/**
	 * Usual first start and last end (minutes of the day) from closed entries, for one weekday (Mon = 0) when there
	 * are at least 3 samples of it, else over all days with at least 3 samples, else null.
	 * @return array{startMin:?int,endMin:?int,samples:int}
	 */
	public static function typical(array $entries, \DateTimeZone $tz, ?int $dow = null): array {
		$days = [];
		foreach ($entries as $e) {
			if (($e['endTs'] ?? null) === null) {
				continue;
			}
			$d = (string)$e['day'];
			$s = Tz::offsetMin((int)$e['startTs'], $d, $tz);
			$t = Tz::offsetMin((int)$e['endTs'], $d, $tz);
			if (!isset($days[$d])) {
				$days[$d] = ['s' => $s, 't' => $t];
			} else {
				$days[$d]['s'] = min($days[$d]['s'], $s);
				$days[$d]['t'] = max($days[$d]['t'], $t);
			}
		}
		$pick = static function (?int $dw) use ($days): array {
			$s = [];
			$t = [];
			foreach ($days as $d => $x) {
				if ($dw === null || Dates::dow($d) === $dw) {
					$s[] = $x['s'];
					$t[] = min(1439, $x['t']);
				}
			}
			return [$s, $t];
		};
		[$s, $t] = $dow === null ? [[], []] : $pick($dow);
		if (count($s) < 3) {
			[$s, $t] = $pick(null);
		}
		if (count($s) < 3) {
			return ['startMin' => null, 'endMin' => null, 'samples' => count($s)];
		}
		return ['startMin' => self::median($s), 'endMin' => self::median($t), 'samples' => count($s)];
	}

	/** planned minutes of a working day for this weekly target (8 h when unknown) */
	public static function dayTarget(array $conf): int {
		$n = Balance::workdays((int)($conf['daysMask'] ?? 31));
		$w = (int)($conf['weeklyMin'] ?? 2400);
		return ($n > 0 && $w > 0) ? (int)round($w / $n) : 480;
	}

	/**
	 * @param list<array> $entries own entries, at least the last 8 weeks (for the usual times)
	 * @param array{today:string,now:int,tz:\DateTimeZone,conf:array,holidays?:array<string,string>,absences?:array<string,string>,firstDay?:?string,editDays?:int,backDays?:int} $o
	 *        absences: day => kind of approved AND pending absences (a pending request is not a missing day)
	 * @return list<array{id:string,kind:string,day:string,entryId:?int,level:string,mode:string,fix:array,facts:array}>
	 */
	public static function detect(array $entries, array $o): array {
		$today = (string)$o['today'];
		$now = (int)$o['now'];
		$tz = $o['tz'];
		$conf = $o['conf'];
		$hol = $o['holidays'] ?? [];
		$abs = $o['absences'] ?? [];
		$editFrom = Dates::add($today, -(int)($o['editDays'] ?? Validator::EDIT_DAYS));
		$backFrom = Dates::add($today, -(int)($o['backDays'] ?? Validator::MANUAL_BACK_DAYS));
		$dayTarget = self::dayTarget($conf);
		$out = [];

		$byDay = [];
		$openToday = false;
		$firstOpen = null;
		foreach ($entries as $e) {
			$byDay[(string)$e['day']][] = $e;
			if (($e['endTs'] ?? null) === null) {
				$openToday = $openToday || (string)$e['day'] === $today;
				$firstOpen = $firstOpen === null ? (string)$e['day'] : min($firstOpen, (string)$e['day']);
			}
		}

		// ---- forgotten clock-out -------------------------------------------------------------------------------
		foreach ($entries as $e) {
			if (($e['endTs'] ?? null) !== null) {
				continue;
			}
			$day = (string)$e['day'];
			$running = intdiv($now - (int)$e['startTs'], 60);
			if ($day >= $today && $running < self::FORGOT_MIN) {
				continue;
			}
			if ($day < $backFrom) {
				continue;
			}
			$s = Tz::offsetMin((int)$e['startTs'], $day, $tz);
			$typ = self::typical($entries, $tz, Dates::dow($day));
			$end = ($typ['endMin'] !== null && $typ['endMin'] > $s + 60) ? $typ['endMin'] : null;
			if ($end === null) {
				$end = $s + $dayTarget + self::requiredBreak($dayTarget + 30);
			}
			$pause = max((int)$e['pauseMin'], self::requiredBreak($end - $s));
			if ($end - $s - $pause > Rules::DAY_LIMIT) {
				$end = $s + Rules::DAY_LIMIT + $pause;
				$pause = max((int)$e['pauseMin'], self::requiredBreak($end - $s));
			}
			$end = min($end, 1439);
			$endTs = Tz::wall($day, $end, $tz);
			if ($endTs > $now) {
				$end = Tz::offsetMin($now, $day, $tz);
				$pause = max((int)$e['pauseMin'], self::requiredBreak($end - $s));
			}
			if ($end <= $s + 1) {
				continue;
			}
			if ($pause >= $end - $s) {
				$pause = (int)$e['pauseMin'];
			}
			$out[] = self::item('forgot_out', $day, (int)$e['id'], 'bad', 'correction',
				['end' => Dates::hm($end), 'pauseMin' => $pause],
				['startHM' => Dates::hm($s % 1440), 'runningMin' => max(0, $running), 'netMin' => $end - $s - $pause, 'usual' => $typ['endMin'] !== null]);
		}

		// ---- double scans ----------------------------------------------------------------------------------------
		$short = [];
		foreach ($entries as $e) {
			$end = $e['endTs'] ?? null;
			$day = (string)$e['day'];
			if ($end === null || $day < $editFrom) {
				continue;
			}
			if ((int)$end - (int)$e['startTs'] < self::SHORT_MIN * 60) {
				$short[(int)$e['id']] = true;
				$out[] = self::item('double_scan', $day, (int)$e['id'], 'hint', 'delete', [],
					['startHM' => Tz::hm((int)$e['startTs'], $tz), 'endHM' => Tz::hm((int)$end, $tz)]);
			}
		}

		// ---- missing breaks -------------------------------------------------------------------------------------
		foreach ($byDay as $day => $list) {
			$day = (string)$day;
			if ($day < $backFrom || $day > $today || ($day === $today && $openToday)) {
				continue;
			}
			$blocks = [];
			foreach ($list as $e) {
				if (($e['endTs'] ?? null) === null || isset($short[(int)$e['id']])) {
					continue 2;
				}
				$blocks[] = ['e' => $e, 's' => Tz::offsetMin((int)$e['startTs'], $day, $tz), 't' => Tz::offsetMin((int)$e['endTs'], $day, $tz)];
			}
			usort($blocks, static fn ($a, $b) => $a['s'] <=> $b['s']);
			$net = 0;
			$pause = 0;
			$longest = null;
			foreach ($blocks as $i => $b) {
				$net += max(0, $b['t'] - $b['s'] - (int)$b['e']['pauseMin']);
				$pause += (int)$b['e']['pauseMin'];
				if ($i > 0) {
					$gap = $b['s'] - $blocks[$i - 1]['t'];
					if ($gap >= Rules::MIN_GAP_BREAK) {
						$pause += $gap;
					}
				}
				if ($longest === null || $b['t'] - $b['s'] > $longest['t'] - $longest['s']) {
					$longest = $b;
				}
			}
			$need = $net > 540 ? 45 : ($net > 360 ? 30 : 0);
			if ($need === 0 || $pause >= $need || $longest === null) {
				continue;
			}
			$missing = $need - $pause;
			$newPause = (int)$longest['e']['pauseMin'] + $missing;
			if ($newPause >= $longest['t'] - $longest['s'] - 1) {
				continue;
			}
			$out[] = self::item('missing_break', $day, (int)$longest['e']['id'], 'bad', $day >= $editFrom ? 'edit' : 'correction',
				['pauseMin' => $newPause],
				['netMin' => $net, 'pauseMin' => $pause, 'requiredMin' => $need, 'addMin' => $missing]);
		}

		// ---- missing working days -------------------------------------------------------------------------------
		$first = $o['firstDay'] ?? null;
		if ($first !== null && $first !== '') {
			$from = max((string)$first, Dates::add($today, -self::MISSING_BACK_DAYS));
			$missingDays = [];
			for ($d = Dates::add($today, -1); $d >= $from; $d = Dates::add($d, -1)) {
				// a still open entry covers every day after it (it would overlap): close it first
				if (($firstOpen !== null && $d >= $firstOpen) || isset($byDay[$d]) || isset($hol[$d]) || isset($abs[$d]) || Balance::target($d, (int)$conf['weeklyMin'], (int)$conf['daysMask'], []) <= 0) {
					continue;
				}
				$missingDays[] = $d;
				if (count($missingDays) >= self::MISSING_MAX) {
					break;
				}
			}
			foreach ($missingDays as $d) {
				$typ = self::typical($entries, $tz, Dates::dow($d));
				$s = $typ['startMin'] ?? 480;
				$t = ($typ['endMin'] !== null && $typ['endMin'] > $s + 30) ? $typ['endMin'] : $s + $dayTarget + self::requiredBreak($dayTarget + 30);
				$t = min($t, $s + Rules::DAY_LIMIT + 45, 1439);
				$p = self::requiredBreak($t - $s);
				$out[] = self::item('missing_day', $d, null, 'hint', 'add',
					['start' => Dates::hm($s), 'end' => Dates::hm($t), 'pauseMin' => $p],
					['sollMin' => Balance::target($d, (int)$conf['weeklyMin'], (int)$conf['daysMask'], []), 'usual' => $typ['startMin'] !== null]);
			}
		}

		$rank = ['forgot_out' => 0, 'missing_break' => 1, 'double_scan' => 2, 'missing_day' => 3];
		usort($out, static fn ($a, $b) => [$rank[$a['kind']], $b['day']] <=> [$rank[$b['kind']], $a['day']]);
		return array_slice($out, 0, self::MAX);
	}

	private static function item(string $kind, string $day, ?int $entryId, string $level, string $mode, array $fix, array $facts): array {
		return ['id' => $kind . ':' . $day . ':' . ($entryId ?? 0), 'kind' => $kind, 'day' => $day, 'entryId' => $entryId, 'level' => $level, 'mode' => $mode, 'fix' => $fix, 'facts' => $facts];
	}
}
