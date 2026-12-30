<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\Db\Absence;
use OCA\TimeGuardian\Db\AbsenceMapper;
use OCA\TimeGuardian\Db\EntryMapper;
use OCA\TimeGuardian\Domain\Balance;
use OCA\TimeGuardian\Domain\DayCut;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Holidays;
use OCA\TimeGuardian\Domain\Report;
use OCA\TimeGuardian\Domain\Sanitize;
use OCA\TimeGuardian\Domain\TgException;
use OCA\TimeGuardian\Domain\Tz;
use OCA\TimeGuardian\Domain\Validator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;

/** Absence requests: vacation, sick, flex time, business trip. Managers decide. */
class AbsenceService {
	public function __construct(
		private AbsenceMapper $absences,
		private EntryMapper $entries,
		private ConfigService $config,
		private UserConfService $userConf,
		private AccessService $access,
		private AuditService $audit,
		private EffectsService $effects,
		private ViolationService $violations,
		private SignoffService $signoffs,
		private VacationService $vacation,
		private ITimeFactory $time,
	) {
	}

	private function workingDays(Absence $a): int {
		$mask = $this->userConf->get($a->getUid())['daysMask'];
		$hol = Holidays::inRange($a->getFromDay(), $a->getToDay(), $this->userConf->stateOf($a->getUid()));
		$n = 0;
		for ($d = $a->getFromDay(); $d <= $a->getToDay(); $d = Dates::add($d, 1)) {
			if ((($mask >> Dates::dow($d)) & 1) && !isset($hol[$d])) {
				$n++;
			}
		}
		return $n;
	}

	/** minutes flex time takes from the time account (0 = no working day in the period) */
	private function flexCost(string $uid, string $from, string $to, ?int $minutes): int {
		$c = $this->userConf->get($uid);
		return Balance::flexCost($from, $to, $minutes, (int)$c['weeklyMin'], (int)$c['daysMask'], Holidays::inRange($from, $to, $this->userConf->stateOf($uid)));
	}

	/** what a flex request would take from the own time account, for the form */
	public function flexPreview(string $uid, mixed $from, mixed $to): array {
		if (!Dates::validDay($from) || !Dates::validDay($to) || $to < $from || Dates::diff($from, $to) >= 60) {
			throw new TgException('validation', ['date']);
		}
		$out = ['flexMin' => $this->flexCost($uid, $from, $to, null), 'netMin' => null];
		if ($from === $to && $from < Tz::day($this->time->getTime(), $this->config->tz())) {
			// a finished day: what is booked decides what comes off
			$out['netMin'] = Report::netByDay(array_map(fn ($e) => $e->toRow(), $this->entries->findRange($uid, $from, $to)))[$from] ?? 0;
		}
		return $out;
	}

	public function view(Absence $a): array {
		return [
			'id' => (int)$a->getId(),
			'uid' => $a->getUid(),
			'name' => $this->access->displayName($a->getUid()),
			'kind' => $a->getKind(),
			'fromDay' => $a->getFromDay(),
			'toDay' => $a->getToDay(),
			'days' => $this->workingDays($a),
			'minutes' => $a->getFlexMin(),
			'flexMin' => $a->getKind() === 'flex' ? $this->flexCost($a->getUid(), $a->getFromDay(), $a->getToDay(), $a->getFlexMin()) : null,
			'status' => $a->getStatus(),
			'decidedBy' => $a->getDecidedBy(),
			'decidedAt' => Dates::isoOrNull($a->getDecidedAt()),
			'note' => $a->getNote(),
			'createdAt' => Dates::iso((int)$a->getCreatedAt()),
		];
	}

	/** @return list<string> users whose requests the actor may see */
	private function visible(string $actor): array {
		return array_values(array_filter($this->access->memberUids(), fn ($u) => $this->access->policy()->canView($actor, $u)));
	}

	/** @return list<array> */
	public function list(string $actor, string $scope, ?string $from, ?string $to): array {
		$from = ($from !== null && Dates::validDay($from)) ? $from : Dates::add(Tz::day($this->time->getTime(), $this->config->tz()), -400);
		$to = ($to !== null && Dates::validDay($to)) ? $to : Dates::add($from, 800);
		if ($scope === 'pending' || $scope === 'team') {
			if (!$this->access->isChef($actor)) {
				throw new TgException('forbidden');
			}
			$uids = $this->visible($actor);
			$rows = $scope === 'pending'
				? array_values(array_filter($this->absences->findPending($uids), fn (Absence $a) => $this->access->policy()->canDecide($actor, $a->getUid())))
				: $this->absences->findOverlapping($uids, $from, $to);
		} else {
			$rows = array_values(array_filter($this->absences->findAllOfUser($actor), fn (Absence $a) => $a->getToDay() >= $from && $a->getFromDay() <= $to));
		}
		return array_map(fn (Absence $a) => $this->view($a) + ['replaces' => array_map(
			fn (Absence $o) => ['kind' => $o->getKind(), 'fromDay' => $o->getFromDay(), 'toDay' => $o->getToDay()],
			$scope === 'pending' ? $this->replacedBy($a) : []
		)], $rows);
	}

	/** @return list<Absence> open and approved absences of another kind that give way once this sick leave is approved */
	private function replacedBy(Absence $a): array {
		if ($a->getKind() !== 'sick') {
			return [];
		}
		return array_values(array_filter(
			$this->absences->findOverlapping([$a->getUid()], $a->getFromDay(), $a->getToDay()),
			fn (Absence $o) => $o->getStatus() !== 'rejected' && $o->getKind() !== 'sick'
		));
	}

	/** sick days come out of the vacation (flex time, trip) they fall into; what is left stays as it was decided */
	private function makeRoom(Absence $sick, string $actor): void {
		foreach ($this->replacedBy($sick) as $o) {
			$before = $this->view($o);
			$left = [];
			foreach (DayCut::without($o->getFromDay(), $o->getToDay(), $sick->getFromDay(), $sick->getToDay()) as [$from, $to]) {
				$part = new Absence();
				$part->setUid($o->getUid());
				$part->setKind($o->getKind());
				$part->setFromDay($from);
				$part->setToDay($to);
				$part->setStatus($o->getStatus());
				$part->setDecidedBy($o->getDecidedBy());
				$part->setDecidedAt($o->getDecidedAt());
				$part->setNote($o->getNote());
				$part->setCreatedAt($o->getCreatedAt());
				if ($this->workingDays($part) > 0) {
					$left[] = $part; // a rest of free days only is not worth keeping
				}
			}
			if ($left === []) {
				$this->absences->delete($o);
				$this->effects->absenceRemoved($o);
				$this->audit->log($actor, $o->getUid(), 'absence.delete', 'absence', $before['id'], $before, null);
				continue;
			}
			$o->setFromDay($left[0]->getFromDay());
			$o->setToDay($left[0]->getToDay());
			$this->effects->absenceMoved($o);
			$this->absences->update($o);
			$this->audit->log($actor, $o->getUid(), 'absence.shorten', 'absence', $before['id'], $before, $this->view($o));
			if (isset($left[1])) {
				/** @var Absence $new */
				$new = $this->absences->insert($left[1]);
				$eventUid = $this->effects->absenceMoved($new);
				if ($eventUid !== null) {
					$new->setCalendarUid($eventUid);
					$this->absences->update($new);
				}
				$this->audit->log($actor, $new->getUid(), 'absence.create', 'absence', (int)$new->getId(), null, $this->view($new));
			}
		}
	}

	public function create(string $uid, array $in): array {
		$this->access->assertMember($uid);
		$now = $this->time->getTime();
		$v = Validator::absence($in, Tz::day($now, $this->config->tz()));
		if (!$v['ok']) {
			throw new TgException('validation', $v['errors']);
		}
		$x = $v['absence'];
		if ($x['kind'] === 'flex') {
			// nothing to take off on days without a target: say so instead of approving something without effect
			$soll = $this->flexCost($uid, $x['fromDay'], $x['toDay'], null);
			if ($soll === 0) {
				throw new TgException('validation', ['free']);
			}
			if ($x['minutes'] !== null && $x['minutes'] > $soll) {
				throw new TgException('validation', ['minutes']);
			}
			if ($x['minutes'] === $soll) {
				$x['minutes'] = null; // the whole day
			}
		}
		$this->signoffs->assertUnlocked($uid, $x['fromDay'], $x['toDay']);
		foreach ($this->absences->findOverlapping([$uid], $x['fromDay'], $x['toDay']) as $o) {
			// sick during a vacation: allowed, the approval takes the sick days out of it
			if ($o->getStatus() !== 'rejected' && ($x['kind'] !== 'sick' || $o->getKind() === 'sick')) {
				throw new TgException('overlap');
			}
		}
		// a vacation request beyond the balance is allowed (the manager decides) but flagged
		$warning = $x['kind'] === 'vacation' ? $this->vacation->check($uid, $x['fromDay'], $x['toDay']) : null;
		$a = new Absence();
		$a->setUid($uid);
		$a->setKind($x['kind']);
		$a->setFromDay($x['fromDay']);
		$a->setToDay($x['toDay']);
		$a->setStatus('pending');
		$a->setNote($x['note']);
		$a->setFlexMin($x['minutes']);
		$a->setCreatedAt($now);
		/** @var Absence $a */
		$a = $this->absences->insert($a);
		$this->audit->log($uid, $uid, 'absence.create', 'absence', (int)$a->getId(), null, $this->view($a));
		$this->effects->absenceRequested($a);
		return $this->view($a) + ['vacationWarning' => $warning];
	}

	private function load(int $id): Absence {
		try {
			return $this->absences->find($id);
		} catch (DoesNotExistException) {
			throw new TgException('not_found');
		}
	}

	public function delete(string $uid, int $id): void {
		$a = $this->load($id);
		if ($a->getUid() !== $uid) {
			throw new TgException('not_found');
		}
		if ($a->getStatus() === 'approved') {
			$this->signoffs->assertUnlocked($uid, $a->getFromDay(), $a->getToDay());
		}
		$before = $this->view($a);
		$wasApproved = $a->getStatus() === 'approved';
		$this->absences->delete($a);
		$this->effects->absenceRemoved($a);
		$this->audit->log($uid, $uid, 'absence.delete', 'absence', $id, $before, null);
		if ($wasApproved) {
			$this->violations->refresh($uid, $a->getFromDay(), $a->getToDay());
		}
	}

	public function decide(string $actor, int $id, mixed $decision, mixed $note): array {
		if (!in_array($decision, ['approve', 'reject'], true)) {
			throw new TgException('validation', ['decision']);
		}
		$a = $this->load($id);
		if (!$this->access->policy()->canView($actor, $a->getUid())) {
			throw new TgException('not_found');
		}
		$this->access->assertCanDecide($actor, $a->getUid());
		$status = $decision === 'approve' ? 'approved' : 'rejected';
		if ($status === 'approved') {
			$this->signoffs->assertUnlocked($a->getUid(), $a->getFromDay(), $a->getToDay());
		}
		if (!$this->absences->decide($id, $status, $actor, $this->time->getTime())) {
			throw new TgException('already_decided');
		}
		$a = $this->load($id);
		if ($status === 'approved') {
			$this->makeRoom($a, $actor);
		}
		$n = Sanitize::textOrNull($note, 255);
		if ($n !== null) {
			$a->setNote(trim(($a->getNote() !== null ? $a->getNote() . ' | ' : '') . $n));
		}
		$eventUid = $this->effects->absenceDecided($a, $actor);
		if ($eventUid !== null) {
			$a->setCalendarUid($eventUid);
		}
		$this->absences->update($a);
		$this->audit->log($actor, $a->getUid(), 'absence.' . $status, 'absence', $id, ['status' => 'pending'], ['status' => $status]);
		if ($status === 'approved') {
			$this->violations->refresh($a->getUid(), $a->getFromDay(), $a->getToDay());
		}
		return $this->view($a);
	}
}
