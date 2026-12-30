<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\Db\AbsenceMapper;
use OCA\TimeGuardian\Domain\Balance;
use OCA\TimeGuardian\Domain\BridgePlan;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Holidays;
use OCA\TimeGuardian\Domain\Messages;
use OCA\TimeGuardian\Domain\TgException;
use OCA\TimeGuardian\Domain\Vacation;

/**
 * Bridge-day planner: feeds Domain\BridgePlan with what the app already knows about the caller. Read only; a break
 * becomes an absence request through the normal endpoint (POST /api/absences) with its normal approval.
 */
class BridgeService {
	/** absence requests reach this far ahead (see Validator::absence) */
	private const REQUEST_AHEAD = 365;
	/** at most this many flex days are offered */
	private const MAX_FLEX = 10;
	/** a break is flagged when at least this share of the visible colleagues is away on one of its days */
	private const TEAM_SHARE = 1 / 3;

	public function __construct(
		private AbsenceMapper $absences,
		private AccessService $access,
		private UserConfService $userConf,
		private VacationService $vacation,
		private ReportService $reports,
	) {
	}

	/** @return list<int> */
	private function months(mixed $v): array {
		$out = [];
		foreach ($this->csv($v, 12) as $x) {
			if (!ctype_digit($x) || (int)$x < 1 || (int)$x > 12) {
				throw new TgException('validation', ['date']);
			}
			$out[(int)$x] = true;
		}
		return array_keys($out);
	}

	/** @return list<string> */
	private function csv(mixed $v, int $max): array {
		if ($v === null || $v === '') {
			return [];
		}
		$l = is_string($v) ? explode(',', $v, $max + 2) : [];
		if ($l === [] || count($l) > $max) {
			throw new TgException('validation', ['range']);
		}
		return $l;
	}

	/**
	 * @param array{year?:mixed,style?:mixed,gap?:mixed,prefer?:mixed,avoid?:mixed,skip?:mixed,flex?:mixed} $in
	 */
	public function plan(string $uid, array $in): array {
		$today = $this->reports->today();
		$thisYear = (int)substr($today, 0, 4);
		$year = ($in['year'] ?? '') === '' ? (substr($today, 5) >= '11-01' ? $thisYear + 1 : $thisYear) : $in['year'];
		if (!in_array((string)$year, [(string)$thisYear, (string)($thisYear + 1)], true)) {
			throw new TgException('validation', ['year']);
		}
		$year = (int)$year;
		$style = ($in['style'] ?? '') === '' ? 'mixed' : $in['style'];
		if (!in_array($style, BridgePlan::STYLES, true)) {
			throw new TgException('validation', ['mode']);
		}
		$gap = ($in['gap'] ?? '') === '' ? '7' : (string)$in['gap'];
		if (!ctype_digit($gap) || (int)$gap > BridgePlan::MAX_GAP) {
			throw new TgException('validation', ['range']);
		}
		$gap = (int)$gap;
		$avoid = $this->months($in['avoid'] ?? null);
		$prefer = array_values(array_diff($this->months($in['prefer'] ?? null), $avoid));
		$skip = $this->csv($in['skip'] ?? null, 100);
		foreach ($skip as $d) {
			if (!Dates::validDay($d)) {
				throw new TgException('validation', ['date']);
			}
		}

		$conf = $this->userConf->get($uid);
		$mask = $conf['daysMask'];
		$state = $this->userConf->stateOf($uid);
		$hol = Holidays::inRange(sprintf('%04d-12-01', $year - 1), sprintf('%04d-01-31', $year + 1), $state);
		$own = [];
		$hours = 0; // flex time of a few hours: not a day off, but it uses up the time account
		foreach ($this->absences->findOverlapping([$uid], min($today, sprintf('%04d-12-01', $year - 1)), sprintf('%04d-01-31', $year + 1)) as $a) {
			if ($a->getFlexMin() !== null) {
				$hours += $a->getStatus() !== 'rejected' && $a->getFromDay() >= $today ? $a->getFlexMin() : 0;
			} elseif ($a->getStatus() !== 'rejected') {
				$own[] = ['kind' => (string)$a->getKind(), 'fromDay' => (string)$a->getFromDay(), 'toDay' => (string)$a->getToDay(), 'status' => $a->getStatus()];
			}
		}
		$budget = $this->budget($uid, $year, $thisYear, $own, $mask, $hol);
		$flex = $this->flexDays($uid, $today, $conf, $own, $state, $hours);
		$useFlex = in_array($in['flex'] ?? null, [true, 1, '1', 'true'], true);
		$extra = $useFlex ? $flex['days'] : 0;

		$from = max(Dates::add($today, 1), sprintf('%04d-01-01', $year), $conf['entryDay'] ?? '');
		$to = min(sprintf('%04d-12-31', $year), $conf['exitDay'] ?? '9999-12-31');
		$cal = BridgePlan::calendar($year, $mask, $hol, $own, $from, $to, $avoid, $skip);
		$max = min(BridgePlan::MAX_DAYS, $budget['left']);
		$cand = BridgePlan::candidates($cal, $style, $mask, $gap, $prefer, $max + $extra);
		$risk = min($budget['risk'], $max);
		$solved = BridgePlan::solve($cal, $cand, $max, $extra, $risk, $max - $risk, $budget['expires']);

		$lang = $this->userConf->langOf($uid);
		$limit = Dates::add($today, self::REQUEST_AHEAD);
		$ids = [];
		$blocks = [];
		$plans = [];
		foreach ($solved as $n => $plan) {
			$split = BridgePlan::split($cal, $plan, $n, $extra, $risk, $budget['expires']);
			$list = [];
			$off = 0;
			foreach ($plan as $k => $b) {
				$key = $b['s'] . '-' . $b['e'] . '-' . $b['vac'][0];
				if (!isset($ids[$key])) {
					$ids[$key] = count($blocks);
					$blocks[] = $this->block($cal, $b, $hol, $lang, $limit);
				}
				$list[] = ['id' => $ids[$key], 'flex' => $split['flex'][$k]];
				$off += $b['e'] - $b['s'] + 1;
			}
			$plans[] = ['days' => $n, 'used' => $split['vacUsed'] + $split['flexUsed'], 'vacUsed' => $split['vacUsed'], 'flexUsed' => $split['flexUsed'], 'daysOff' => $off,
				'unplaced' => $n - $split['vacUsed'], 'expiring' => $split['expiring'], 'blocks' => $list];
		}
		$isChef = $this->access->isChef($uid);
		return [
			'year' => $year,
			'years' => [$thisYear, $thisYear + 1],
			'today' => $today,
			'state' => $state,
			'daysMask' => $mask,
			'options' => ['style' => $style, 'gap' => $gap, 'prefer' => $prefer, 'avoid' => $avoid, 'skip' => $skip, 'flex' => $useFlex],
			'vacation' => $budget,
			'flex' => $flex,
			'days' => $this->dayString($cal, $year, $conf['entryDay'], $conf['exitDay']),
			'holidays' => $this->holidayList($hol, sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year), $lang),
			'blocks' => $isChef ? $this->withTeam($uid, $blocks) : $blocks,
			'plans' => $plans,
			'teamVisible' => $isChef,
		];
	}

	/**
	 * What may be spent in $year. Next year's carry-over is a preview: requests of this year that are still open would
	 * reduce it when approved, so they are taken off already.
	 */
	private function budget(string $uid, int $year, int $thisYear, array $own, int $mask, array $hol): array {
		$acc = $this->vacation->account($uid, $year);
		$openBefore = 0;
		if ($year > $thisYear && !$acc['carryManual']) {
			$openBefore = min($acc['carry'], $this->vacation->account($uid, $year - 1)['pending']);
		}
		$left = max(0, $acc['remainingAfterPending'] - $openBefore);
		$expires = $acc['carryExpires'];
		$risk = 0;
		if ($expires !== null && $acc['carryAtRisk'] > 0) {
			$vac = [];
			foreach ($own as $a) {
				if ($a['kind'] === 'vacation') {
					$vac[] = ['status' => 'approved'] + $a;
				}
			}
			$used = Vacation::usage($year, $vac, $mask, $hol, $expires, $expires)['byExpiry'];
			$risk = min($left, max(0, $acc['carry'] - $openBefore - $used));
		}
		return ['left' => $left, 'entitlement' => $acc['entitlement'], 'carry' => $acc['carry'] - $openBefore, 'risk' => $risk, 'expires' => $expires,
			'approved' => $acc['approved'], 'pending' => $acc['pending'], 'preview' => $year > $thisYear && !$acc['carryManual'] && $acc['carry'] > 0];
	}

	/** whole flex days covered by the time account today, minus flex time that is already planned */
	private function flexDays(string $uid, string $today, array $conf, array $own, string $state, int $hours): array {
		$n = Balance::workdays($conf['daysMask']);
		$target = $n > 0 ? (int)round($conf['weeklyMin'] / $n) : 0;
		$balance = (int)$this->reports->account($uid)['balanceMin'];
		$planned = 0;
		foreach ($own as $a) {
			if ($a['kind'] === 'flex' && $a['toDay'] >= $today) {
				$f = max($today, $a['fromDay']);
				$planned += Vacation::workingDays($f, $a['toDay'], $conf['daysMask'], Holidays::inRange($f, $a['toDay'], $state));
			}
		}
		return ['days' => $target > 0 ? max(0, min(self::MAX_FLEX, intdiv(max(0, $balance - $hours), $target) - $planned)) : 0, 'balanceMin' => $balance, 'dayMin' => $target];
	}

	private function block(array $cal, array $b, array $hol, string $lang, string $limit): array {
		$from = $cal['days'][$b['s']];
		$to = $cal['days'][$b['e']];
		$vac = array_map(static fn (int $i): string => $cal['days'][$i], $b['vac']);
		$last = $vac[count($vac) - 1];
		return ['from' => $from, 'to' => $to, 'daysOff' => $b['e'] - $b['s'] + 1, 'cost' => $b['c'], 'vac' => $vac, 'holidays' => $this->holidayList($hol, $from, $to, $lang),
			// the last days of next December can only be requested later
			'requestFrom' => $last > $limit ? Dates::add($last, -self::REQUEST_AHEAD) : null, 'team' => null];
	}

	/** @return list<array{day:string,name:string}> */
	private function holidayList(array $hol, string $from, string $to, string $lang): array {
		$out = [];
		foreach ($hol as $d => $k) {
			if ($d >= $from && $d <= $to) {
				$out[] = ['day' => $d, 'name' => Messages::holiday($k, $lang)];
			}
		}
		return $out;
	}

	/**
	 * One letter per day of the year: w working day, o free weekday, h public holiday, x not employed;
	 * own absences: v vacation, p vacation requested, f flex time, s sick, t business trip.
	 */
	private function dayString(array $cal, int $year, ?string $entry, ?string $exit): string {
		$s = '';
		foreach ($cal['days'] as $i => $d) {
			if ((int)substr($d, 0, 4) !== $year) {
				continue;
			}
			$abs = match ($cal['abs'][$i]) {
				null => null,
				'vacation' => $cal['pending'][$i] ? 'p' : 'v',
				'flex' => 'f',
				'sick' => 's',
				default => 't',
			};
			$s .= ($entry !== null && $d < $entry) || ($exit !== null && $d > $exit) ? 'x' : ($cal['base'][$i] === 'h' ? 'h' : ($abs ?? $cal['base'][$i]));
		}
		return $s;
	}

	/**
	 * Managers only: who of the people they may see anyway is away (approved or requested) on the vacation days of a
	 * break. Everybody else gets no team data at all, not even a count: in a small team a count is a name.
	 */
	private function withTeam(string $uid, array $blocks): array {
		if ($blocks === []) {
			return $blocks;
		}
		$policy = $this->access->policy();
		$others = array_values(array_filter($this->access->memberUids(), static fn (string $u): bool => $u !== $uid && $policy->canView($uid, $u)));
		if ($others === []) {
			return $blocks;
		}
		$first = min(array_column($blocks, 'from'));
		$last = max(array_column($blocks, 'to'));
		$away = []; // day => uids
		foreach ($this->absences->findOverlapping($others, $first, $last) as $a) {
			if ($a->getStatus() !== 'rejected' && $a->getKind() !== 'trip' && $a->getFlexMin() === null) {
				foreach (Dates::range(max($first, (string)$a->getFromDay()), min($last, (string)$a->getToDay())) as $d) {
					$away[$d][(string)$a->getUid()] = true;
				}
			}
		}
		foreach ($blocks as &$b) {
			$days = array_intersect_key($away, array_flip($b['vac']));
			$names = array_map(fn ($u): string => $this->access->displayName((string)$u), array_keys(array_replace([], ...array_values($days))));
			$peak = max([0, ...array_map('count', array_values($days))]);
			sort($names, SORT_NATURAL | SORT_FLAG_CASE);
			$b['team'] = ['of' => count($others), 'peak' => $peak, 'names' => $names, 'tight' => $peak > 0 && $peak >= count($others) * self::TEAM_SHARE];
		}
		unset($b);
		return $blocks;
	}
}
