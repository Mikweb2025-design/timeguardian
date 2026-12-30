<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\AppInfo\Application;
use OCA\TimeGuardian\Db\AbsenceMapper;
use OCA\TimeGuardian\Db\CorrectionMapper;
use OCA\TimeGuardian\Db\EntryMapper;
use OCA\TimeGuardian\Domain\Balance;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Holidays;
use OCA\TimeGuardian\Domain\Ics;
use OCA\TimeGuardian\Domain\Traces;
use OCA\TimeGuardian\Domain\Tz;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Calendar\IManager as ICalendarManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Day detective of the caller: what the person did in Nextcloud on the last days, next to what is booked.
 * Read only, nothing is stored, and only ever for the person themselves: every query is bound to their user id.
 */
class TraceService {
	/** newest activity rows looked at */
	private const MAX_ROWS = 6000;
	private const MAX_EVENTS = 300;

	public function __construct(
		private EntryMapper $entries,
		private AbsenceMapper $absences,
		private CorrectionMapper $corrections,
		private UserConfService $userConf,
		private ConfigService $config,
		private ITimeFactory $time,
		private IDBConnection $db,
		private IAppManager $apps,
		private ICalendarManager $calendars,
		private LoggerInterface $logger,
	) {
	}

	public function days(string $uid): array {
		$tz = $this->config->tz();
		$today = Tz::day($this->time->getTime(), $tz);
		$from = Dates::add($today, -Traces::DAYS);
		$to = Dates::add($today, -1);
		$start = Tz::wall($from, 0, $tz);
		$end = Tz::wall($today, 0, $tz);

		// the caller is the signed in person, so "enabled for the current user" is the right question
		$activity = $this->apps->isEnabledForUser('activity');
		$rows = $activity ? $this->activity($uid, $start, $end) : [];
		$traces = Traces::byDay($rows, $tz);
		$events = $this->events($uid, $start, $end, $tz);

		$pending = [];
		foreach ($this->corrections->findPending([$uid]) as $c) {
			$pending[(int)$c->getEntryId()] = true;
		}
		$booked = [];
		foreach ($this->entries->findRange($uid, $from, $to) as $e) {
			$day = (string)$e->getDay();
			$booked[$day][] = [
				'id' => (int)$e->getId(),
				'startMin' => LifeClockService::wallMin((int)$e->getStartTs(), $day, $tz),
				'endMin' => $e->getEndTs() === null ? null : LifeClockService::wallMin((int)$e->getEndTs(), $day, $tz),
				'pauseMin' => $e->getPauseMin(),
				'project' => $e->getProject(),
				'note' => $e->getNote(),
				'pending' => isset($pending[(int)$e->getId()]),
			];
		}
		$abs = [];
		foreach ($this->absences->findOverlapping([$uid], $from, $to) as $a) {
			// flex hours leave a normal working day; a pending request already explains the day
			if ($a->getFlexMin() === null && in_array($a->getStatus(), ['approved', 'pending'], true)) {
				$abs[] = ['id' => (int)$a->getId(), 'kind' => (string)$a->getKind(), 'fromDay' => (string)$a->getFromDay(), 'toDay' => (string)$a->getToDay()];
			}
		}
		$absByDay = Balance::expandAbsences($abs, $from, $to);
		$holidays = Holidays::inRange($from, $to, $this->userConf->stateOf($uid));
		$conf = $this->userConf->get($uid);
		$first = $this->entries->firstDay($uid);

		$days = [];
		for ($d = $from; $d <= $to; $d = Dates::add($d, 1)) {
			$kind = 'work';
			if (isset($absByDay[$d])) {
				$kind = 'absence';
			} elseif (isset($holidays[$d])) {
				$kind = 'holiday';
			} elseif (Balance::target($d, (int)$conf['weeklyMin'], (int)$conf['daysMask'], []) <= 0) {
				$kind = 'off';
			}
			$days[] = [
				'day' => $d,
				'kind' => $kind,
				// days before the first booking ever are not "missing"
				'tracked' => $first !== null && $first !== '' && $d >= $first,
				'entries' => $booked[$d] ?? [],
				'traces' => $traces[$d] ?? [],
				'events' => $events[$d] ?? [],
			];
		}
		return [
			'today' => $today,
			'days' => $days,
			'sources' => ['activity' => $activity, 'truncated' => count($rows) >= self::MAX_ROWS],
		];
	}

	/** the person's own actions (author and recipient of the stream entry), newest first */
	private function activity(string $uid, int $start, int $end): array {
		try {
			$q = $this->db->getQueryBuilder();
			$q->select('timestamp', 'app', 'type', 'file', 'subjectparams', 'object_type', 'object_id')
				->from('activity')
				->where($q->expr()->eq('affecteduser', $q->createNamedParameter($uid)))
				->andWhere($q->expr()->eq('user', $q->createNamedParameter($uid)))
				->andWhere($q->expr()->gte('timestamp', $q->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
				->andWhere($q->expr()->lt('timestamp', $q->createNamedParameter($end, IQueryBuilder::PARAM_INT)))
				->orderBy('timestamp', 'DESC')
				->setMaxResults(self::MAX_ROWS);
			$r = $q->executeQuery();
			$rows = $r->fetchAll();
			$r->closeCursor();
			return $rows;
		} catch (\Throwable $e) {
			$this->logger->warning('TimeGuardian day detective (activity) failed: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
			return [];
		}
	}

	/** timed appointments in the person's own calendars: day => [[startMin, endMin, title]] */
	private function events(string $uid, int $start, int $end, \DateTimeZone $tz): array {
		$out = [];
		try {
			$q = $this->calendars->newQuery('principals/users/' . $uid);
			$q->setTimerangeStart(new \DateTimeImmutable('@' . $start));
			$q->setTimerangeEnd(new \DateTimeImmutable('@' . $end));
			$q->setLimit(self::MAX_EVENTS);
			foreach ($this->calendars->searchForPrincipal($q) as $found) {
				if (($found['calendar-uri'] ?? '') === 'timeguardian') {
					continue;
				}
				foreach ($found['objects'] ?? [] as $o) {
					$s = $o['DTSTART'][0] ?? null;
					$t = $o['DTEND'][0] ?? null;
					$uidProp = (string)($o['UID'][0] ?? '');
					// all-day entries and series (their DTSTART is the first date, not this one) say nothing about a time
					if (!$s instanceof \DateTimeInterface || !$t instanceof \DateTimeInterface || isset($o['RRULE'])
						|| str_ends_with($uidProp, '@' . Ics::UID_DOMAIN) || ($o['DTSTART'][1]['VALUE'] ?? '') === 'DATE'
						|| $s->getTimestamp() < $start || $s->getTimestamp() >= $end) {
						continue;
					}
					$day = Tz::day($s->getTimestamp(), $tz);
					$a = LifeClockService::wallMin($s->getTimestamp(), $day, $tz);
					$b = min(1440, LifeClockService::wallMin($t->getTimestamp(), $day, $tz));
					if ($b > $a && count($out[$day] ?? []) < 24) {
						$out[$day][] = [$a, $b, mb_substr((string)($o['SUMMARY'][0] ?? ''), 0, 80)];
					}
				}
			}
		} catch (\Throwable $e) {
			$this->logger->warning('TimeGuardian day detective (calendar) failed: ' . $e->getMessage(), ['app' => Application::APP_ID, 'exception' => $e]);
		}
		return $out;
	}
}
