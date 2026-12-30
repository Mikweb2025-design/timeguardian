<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Domain;

/**
 * Day detective: turns rows of the Nextcloud activity stream (the person's own actions) into the traces of each day. No I/O.
 *
 * A trace is [minute of the day, kind, label, file id or null, number of actions in that minute on that thing].
 */
final class Traces {
	/** how far back days are looked at (the same window in which a booking can still be added) */
	public const DAYS = Validator::MANUAL_BACK_DAYS;
	/** at most this many traces per day */
	public const PER_DAY = 240;
	public const KINDS = ['file', 'share', 'calendar', 'other'];

	/** kind of an activity row, null when it must not count */
	public static function kind(string $app, string $type, string $params): ?string {
		// calendar entries TimeGuardian wrote itself would only repeat the bookings and requests
		if ($app === 'timeguardian' || (str_starts_with($type, 'calendar') && self::isOwnCalendar($params))) {
			return null;
		}
		if (str_starts_with($type, 'file_') || $type === 'favorite') {
			return 'file';
		}
		if ($type === 'shared' || $type === 'public_links' || $type === 'remote_share') {
			return 'share';
		}
		return str_starts_with($type, 'calendar') || str_starts_with($type, 'contact') ? 'calendar' : 'other';
	}

	private static function isOwnCalendar(string $params): bool {
		return str_contains($params, '"timeguardian"') || (bool)preg_match('/tg-(abs|entry)-\d+/', $params);
	}

	/** a short human label: the file name, else the name of the event, card ... ('' when there is none) */
	public static function label(string $file, string $params): string {
		$name = '';
		if ($file !== '') {
			$name = basename(rtrim($file, '/'));
		} else {
			$p = json_decode($params, true);
			if (is_array($p)) {
				foreach (['object', 'card', 'board', 'calendar', 'addressbook'] as $k) {
					$v = $p[$k] ?? null;
					$n = is_array($v) ? ($v['name'] ?? $v['title'] ?? null) : null;
					if (is_string($n) && $n !== '') {
						$name = $n;
						break;
					}
				}
			}
		}
		return mb_substr($name, 0, 80);
	}

	/**
	 * @param iterable<array{timestamp:int|string,app:string,type:string,file?:?string,subjectparams?:?string,object_type?:?string,object_id?:int|string|null}> $rows
	 * @return array<string,list<array{0:int,1:string,2:string,3:?int,4:int}>> day => traces in time order
	 */
	public static function byDay(iterable $rows, \DateTimeZone $tz): array {
		$out = [];
		foreach ($rows as $r) {
			$params = (string)($r['subjectparams'] ?? '');
			$kind = self::kind((string)($r['app'] ?? ''), (string)($r['type'] ?? ''), $params);
			if ($kind === null) {
				continue;
			}
			// wall clock, so that 09:00 stays 09:00 on the days the clocks change
			$d = (new \DateTimeImmutable('@' . (int)$r['timestamp']))->setTimezone($tz);
			$day = $d->format('Y-m-d');
			$min = (int)$d->format('G') * 60 + (int)$d->format('i');
			$label = self::label((string)($r['file'] ?? ''), $params);
			$id = ($r['object_type'] ?? '') === 'files' && (int)($r['object_id'] ?? 0) > 0 ? (int)$r['object_id'] : null;
			$key = $min . '|' . $kind . '|' . $label . '|' . $id;
			if (isset($out[$day][$key])) {
				$out[$day][$key][4]++;
			} else {
				$out[$day][$key] = [$min, $kind, $label, $id, 1];
			}
		}
		foreach ($out as $day => $list) {
			$list = array_values($list);
			usort($list, static fn (array $a, array $b) => [$a[0], $a[2]] <=> [$b[0], $b[2]]);
			// a bulk upload must not push the rest of the day out: thin evenly, keeping first and last
			$n = count($list);
			if ($n > self::PER_DAY) {
				$thin = [];
				for ($i = 0; $i < self::PER_DAY; $i++) {
					$thin[] = $list[(int)round($i * ($n - 1) / (self::PER_DAY - 1))];
				}
				$list = $thin;
			}
			$out[$day] = $list;
		}
		ksort($out);
		return $out;
	}
}
