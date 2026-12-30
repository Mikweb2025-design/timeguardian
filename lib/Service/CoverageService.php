<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\Db\AbsenceMapper;
use OCA\TimeGuardian\Db\EntryMapper;
use OCA\TimeGuardian\Domain\Coverage;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Holidays;
use OCA\TimeGuardian\Domain\Messages;
use OCA\TimeGuardian\Domain\TgException;
use OCA\TimeGuardian\Domain\Tz;

/**
 * Coverage radar for managers: who will probably be working in the next weeks, where are gaps, and what would approving
 * an open absence request do to them. Read only, computed on request, nothing is stored.
 */
class CoverageService {
	/** days per page */
	private const DAYS = 28;
	private const PAGES = 3;
	private const MAX_PEOPLE = 200;
	private const MAX_REQUESTS = 30;
	private const MAX_MIN = 20;

	public function __construct(
		private AccessService $access,
		private EntryMapper $entries,
		private AbsenceMapper $absences,
		private UserConfService $userConf,
		private ConfigService $config,
		private ReportService $reports,
	) {
	}

	private static function intIn(mixed $v, int $default, int $lo, int $hi): int {
		if ($v === null || $v === '') {
			return $default;
		}
		if (!(is_string($v) || is_int($v)) || !ctype_digit((string)$v) || (int)$v < $lo || (int)$v > $hi) {
			throw new TgException('validation', ['range']);
		}
		return (int)$v;
	}

	/** @return array{min:int,fromMin:int,toMin:int} */
	private function need(array $in): array {
		$min = self::intIn($in['min'] ?? null, 1, 1, self::MAX_MIN);
		$from = self::intIn($in['from'] ?? null, 540, 0, 1440);
		$to = self::intIn($in['to'] ?? null, 1020, 0, 1440);
		if ($from % Coverage::SLOT !== 0 || $to % Coverage::SLOT !== 0 || $from >= $to) {
			throw new TgException('validation', ['order']);
		}
		return ['min' => $min, 'fromMin' => $from, 'toMin' => $to];
	}

	/** everything both endpoints need; bounded: at most MAX_PEOPLE people and HISTORY_DAYS days of bookings */
	private function load(string $uid, string $from, string $to): array {
		$policy = $this->access->policy();
		$uids = array_values(array_filter($this->access->memberUids(), static fn (string $u): bool => $policy->canView($uid, $u)));
		$truncated = count($uids) > self::MAX_PEOPLE;
		$uids = array_slice($uids, 0, self::MAX_PEOPLE);
		$today = $this->reports->today();
		$histFrom = Dates::add($today, -Coverage::HISTORY_DAYS);
		$histTo = Dates::add($today, -1);
		$tz = $this->config->tz();

		$booked = [];
		foreach ($this->entries->findRangeForUsers($uids, $histFrom, $histTo) as $e) {
			$end = $e->getEndTs();
			if ($end === null) {
				continue;
			}
			$day = (string)$e->getDay();
			$a = new \DateTimeImmutable('@' . (int)$e->getStartTs());
			$a = $a->setTimezone($tz);
			$b = (new \DateTimeImmutable('@' . $end))->setTimezone($tz);
			// wall clock minutes, so that 08:00 stays 08:00 across the daylight saving switch
			$s = (int)$a->format('G') * 60 + (int)$a->format('i');
			$f = Dates::diff($day, $b->format('Y-m-d')) * 1440 + (int)$b->format('G') * 60 + (int)$b->format('i');
			$booked[(string)$e->getUid()][$day][] = [$s, $f];
		}

		$abs = [];
		foreach ($this->absences->findOverlapping($uids, $histFrom, max($to, $histTo)) as $a) {
			// flex time of a few hours says nothing about which hours: the person counts as usual
			if ($a->getStatus() !== 'rejected' && $a->getFlexMin() === null) {
				$abs[] = ['id' => (int)$a->getId(), 'uid' => (string)$a->getUid(), 'kind' => (string)$a->getKind(), 'from' => (string)$a->getFromDay(), 'to' => (string)$a->getToDay(), 'status' => $a->getStatus()];
			}
		}

		$conf = $this->userConf->getMany($uids);
		$holidays = []; // state => days
		$people = [];
		foreach ($uids as $u) {
			$c = $conf[$u];
			$state = $c['state'] ?? $this->config->state();
			$holidays[$state] ??= Holidays::inRange($histFrom, max($to, $histTo), $state);
			$skip = array_fill_keys(array_keys($holidays[$state]), true);
			foreach ($abs as $a) {
				if ($a['uid'] === $u && $a['status'] === 'approved' && $a['from'] <= $histTo && $a['to'] >= $histFrom) {
					foreach (Dates::range(max($a['from'], $histFrom), min($a['to'], $histTo)) as $d) {
						$skip[$d] = true;
					}
				}
			}
			$slots = Coverage::slotsByDay($booked[$u] ?? []);
			$rhythm = Coverage::rhythm($slots, max($histFrom, $c['entryDay'] ?? ''), $histTo, $skip);
			$people[$u] = ['rhythm' => $rhythm, 'slots' => $slots, 'entry' => $c['entryDay'], 'exit' => $c['exitDay'], 'holidays' => $holidays[$state]];
		}
		return ['today' => $today, 'histFrom' => $histFrom, 'histTo' => $histTo, 'people' => $people, 'abs' => $abs, 'truncated' => $truncated];
	}

	/**
	 * uids missing on a day: approved absences, the assumed open requests, holidays and days outside the employment.
	 * @param array<int,bool> $assume ids of open requests treated as approved
	 * @return array<string,string> uid => reason (an absence kind, 'holiday' or 'gone')
	 */
	private function away(array $data, string $date, array $assume): array {
		$out = [];
		foreach ($data['people'] as $u => $p) {
			if (($p['entry'] !== null && $date < $p['entry']) || ($p['exit'] !== null && $date > $p['exit'])) {
				$out[(string)$u] = 'gone';
			} elseif (isset($p['holidays'][$date])) {
				$out[(string)$u] = 'holiday';
			}
		}
		foreach ($data['abs'] as $a) {
			if ($a['from'] <= $date && $a['to'] >= $date && ($a['status'] === 'approved' || isset($assume[$a['id']]))) {
				$out[$a['uid']] = $a['kind'];
			}
		}
		return $out;
	}

	/** @return array<string,array> rhythms of the people with enough history */
	private static function counted(array $data): array {
		$out = [];
		foreach ($data['people'] as $u => $p) {
			if ($p['rhythm']['days'] >= Coverage::MIN_DAYS) {
				$out[(string)$u] = $p['rhythm'];
			}
		}
		return $out;
	}

	/** @return array<int,bool> */
	private function assumed(mixed $v, array $pending): array {
		if ($v === null || $v === '') {
			return [];
		}
		$l = is_string($v) ? explode(',', $v, self::MAX_REQUESTS + 2) : [];
		if ($l === [] || count($l) > self::MAX_REQUESTS) {
			throw new TgException('validation', ['range']);
		}
		$out = [];
		foreach ($l as $id) {
			// only open requests of people this manager sees: anything else does not exist
			if (!ctype_digit($id) || !isset($pending[(int)$id])) {
				throw new TgException('not_found');
			}
			$out[(int)$id] = true;
		}
		return $out;
	}

	private function pending(array $data, string $from, string $to): array {
		$out = [];
		foreach ($data['abs'] as $a) {
			if ($a['status'] === 'pending' && $a['from'] <= $to && $a['to'] >= $from) {
				$out[$a['id']] = $a;
			}
		}
		return $out;
	}

	/**
	 * @param array{page?:mixed,min?:mixed,from?:mixed,to?:mixed,assume?:mixed} $in
	 */
	public function overview(string $uid, array $in): array {
		$need = $this->need($in);
		$page = self::intIn($in['page'] ?? null, 0, 0, self::PAGES - 1);
		$start = Dates::add($this->reports->today(), $page * self::DAYS);
		$end = Dates::add($start, self::DAYS - 1);
		// load up to the end of the horizon: an assumed request may belong to another page
		$today = $this->reports->today();
		$last = Dates::add($today, self::PAGES * self::DAYS - 1);
		$data = $this->load($uid, $start, $last);
		$pending = $this->pending($data, $start, $end);
		$assume = $this->assumed($in['assume'] ?? null, $this->pending($data, $today, $last));
		$rhythms = self::counted($data);
		$mask = $this->config->defaultDaysMask();
		$holidays = Holidays::inRange($start, $end, $this->config->state());
		$lang = $this->userConf->langOf($uid);

		$days = [];
		$gaps = [];
		$needed = 0;
		$safe = 0;
		$gapSlots = 0;
		foreach (Dates::range($start, $end) as $date) {
			$open = (($mask >> Dates::dow($date)) & 1) === 1 && !isset($holidays[$date]);
			$away = $this->away($data, $date, $assume);
			$d = Coverage::day($rhythms, $date, $away, $open ? $need : null);
			foreach ($d['r'] as $x) {
				if ($x !== null) {
					$needed++;
					$x >= Coverage::GAP ? $gapSlots++ : ($x < Coverage::THIN ? $safe++ : null);
				}
			}
			foreach (Coverage::gaps($d['r']) as $g) {
				$gaps[] = ['date' => $date, 'fromMin' => $g['fromMin'], 'toMin' => $g['toMin'], 'risk' => (int)round($g['risk'] * 100)];
			}
			$absent = 0;
			foreach ($away as $u => $why) {
				$absent += isset($rhythms[$u]) && $why !== 'holiday' && $why !== 'gone' ? 1 : 0;
			}
			$days[] = ['date' => $date, 'open' => $open, 'holiday' => isset($holidays[$date]) ? Messages::holiday($holidays[$date], $lang) : null,
				'e' => array_map(static fn (float $x): float => round($x, 2), $d['e']),
				'r' => array_map(static fn (?float $x): ?int => $x === null ? null : (int)round($x * 100), $d['r']), 'away' => $absent];
		}

		$requests = [];
		foreach (array_slice($pending, 0, self::MAX_REQUESTS, true) as $id => $a) {
			$requests[] = $this->impact($uid, $data, $rhythms, $a, $start, $end, $need, $mask, $holidays) + ['assumed' => isset($assume[$id])];
		}

		$counted = [];
		$thin = [];
		foreach ($data['people'] as $u => $p) {
			$u = (string)$u;
			if (isset($rhythms[$u])) {
				$counted[] = $this->access->displayName($u);
			} else {
				$thin[] = ['name' => $this->access->displayName($u), 'days' => $p['rhythm']['days']];
			}
		}
		return ['today' => $data['today'], 'page' => $page, 'pages' => self::PAGES, 'need' => $need, 'days' => $days, 'gaps' => $gaps,
			'neededSlots' => $needed, 'safeSlots' => $safe, 'gapSlots' => $gapSlots, 'requests' => $requests,
			'counted' => $counted, 'thin' => $thin, 'minDays' => Coverage::MIN_DAYS, 'truncated' => $data['truncated'],
			'history' => ['from' => $data['histFrom'], 'to' => $data['histTo']]];
	}

	/** what approving this one open request adds to the gaps of the shown weeks */
	private function impact(string $uid, array $data, array $rhythms, array $a, string $start, string $end, array $need, int $mask, array $holidays): array {
		$added = 0;
		$spans = [];
		foreach (Dates::range(max($start, $a['from']), min($end, $a['to'])) as $date) {
			if ((($mask >> Dates::dow($date)) & 1) !== 1 || isset($holidays[$date])) {
				continue;
			}
			$before = Coverage::day($rhythms, $date, $this->away($data, $date, []), $need)['r'];
			$after = Coverage::day($rhythms, $date, $this->away($data, $date, [$a['id'] => true]), $need)['r'];
			// only the half hours that become a gap because of this request
			$new = [];
			foreach ($after as $i => $x) {
				$new[] = $x !== null && $x >= Coverage::GAP && $before[$i] < Coverage::GAP ? $x : null;
			}
			foreach (Coverage::gaps($new) as $g) {
				$added += $g['toMin'] - $g['fromMin'];
				if (count($spans) < 4) {
					$spans[] = ['date' => $date, 'fromMin' => $g['fromMin'], 'toMin' => $g['toMin']];
				}
			}
		}
		return ['id' => $a['id'], 'name' => $this->access->displayName($a['uid']), 'kind' => $a['kind'], 'from' => $a['from'], 'to' => $a['to'],
			'addedMin' => $added, 'spans' => $spans, 'counted' => isset($rhythms[$a['uid']]), 'canDecide' => $this->access->policy()->canDecide($uid, $a['uid']),
			// days after the shown weeks are not judged
			'partial' => $a['from'] < $start || $a['to'] > $end];
	}

	/**
	 * The evidence behind one cell: for every person the past weekdays with and without a booking at that time.
	 * @param array{date?:mixed,slot?:mixed,assume?:mixed} $in
	 */
	public function slot(string $uid, array $in): array {
		$date = $in['date'] ?? null;
		$today = $this->reports->today();
		if (!Dates::validDay($date) || $date < $today || $date >= Dates::add($today, self::PAGES * self::DAYS)) {
			throw new TgException('validation', ['date']);
		}
		$slot = self::intIn($in['slot'] ?? '-1', 0, 0, Coverage::SLOTS - 1);
		// the whole horizon: an assumed request may lie on another day than the one asked for
		$last = Dates::add($today, self::PAGES * self::DAYS - 1);
		$data = $this->load($uid, $date, $last);
		$assume = $this->assumed($in['assume'] ?? null, $this->pending($data, $today, $last));
		$away = $this->away($data, $date, $assume);
		$w = Dates::dow($date);
		$people = [];
		foreach ($data['people'] as $u => $p) {
			$u = (string)$u;
			$h = $p['rhythm'];
			if ($h['days'] < Coverage::MIN_DAYS || ($away[$u] ?? null) === 'gone') {
				continue;
			}
			$past = [];
			foreach ($h['dates'][$w] as $d) {
				$past[] = ['day' => $d, 'in' => in_array($slot, $p['slots'][$d] ?? [], true)];
			}
			$people[] = ['name' => $this->access->displayName($u), 'away' => $away[$u] ?? null, 'hits' => $h['hits'][$w][$slot], 'of' => $h['of'][$w], 'past' => $past];
		}
		usort($people, static fn (array $a, array $b): int => [$a['away'] !== null, -($a['of'] > 0 ? $a['hits'] / $a['of'] : 0)] <=> [$b['away'] !== null, -($b['of'] > 0 ? $b['hits'] / $b['of'] : 0)]);
		return ['date' => $date, 'fromMin' => $slot * Coverage::SLOT, 'toMin' => ($slot + 1) * Coverage::SLOT, 'people' => $people];
	}
}
