<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\Db\EntryMapper;
use OCA\TimeGuardian\Db\MonthSignoff;
use OCA\TimeGuardian\Db\MonthSignoffMapper;
use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Sanitize;
use OCA\TimeGuardian\Domain\Signoff;
use OCA\TimeGuardian\Domain\TgException;
use OCA\TimeGuardian\Domain\Tz;
use OCP\AppFramework\Utility\ITimeFactory;

/** Month sign-off: employee confirms, manager approves, approved months are locked (see Domain\Signoff). */
class SignoffService {
	public function __construct(
		private MonthSignoffMapper $mapper,
		private EntryMapper $entries,
		private ConfigService $config,
		private AccessService $access,
		private AuditService $audit,
		private ITimeFactory $time,
	) {
	}

	private function today(): string {
		return Tz::day($this->time->getTime(), $this->config->tz());
	}

	private function ym(mixed $ym): string {
		if (!Signoff::validYm($ym)) {
			throw new TgException('validation', ['ym']);
		}
		return (string)$ym;
	}

	public function view(string $uid, string $ym): array {
		return $this->viewOf($uid, $ym, $this->mapper->findOne($uid, $ym));
	}

	private function viewOf(string $uid, string $ym, ?MonthSignoff $r): array {
		$v = Signoff::view($uid, $ym, $r?->toRow());
		$v['ended'] = Signoff::ended($ym, $this->today());
		foreach (['confirmedBy', 'approvedBy', 'reopenedBy'] as $k) {
			$v[$k . 'Name'] = $v[$k] !== null ? $this->access->displayName((string)$v[$k]) : null;
		}
		return $v;
	}

	private function hasOpenEntry(string $uid, string $ym): bool {
		[$from, $to] = Dates::monthRange($ym);
		foreach ($this->entries->findRange($uid, $from, $to) as $e) {
			if ($e->getEndTs() === null) {
				return true;
			}
		}
		return false;
	}

	private function row(string $uid, string $ym): MonthSignoff {
		$r = $this->mapper->findOne($uid, $ym);
		if ($r === null) {
			$r = new MonthSignoff();
			$r->setUid($uid);
			$r->setYm($ym);
			/** @var MonthSignoff $r */
			$r = $this->mapper->insert($r);
		}
		return $r;
	}

	/** the employee confirms their own month */
	public function confirm(string $uid, mixed $ym): array {
		$ym = $this->ym($ym);
		$this->access->assertMember($uid);
		$cur = $this->mapper->findOne($uid, $ym);
		Signoff::assertCanConfirm($cur?->toRow(), $ym, $this->today(), $this->hasOpenEntry($uid, $ym));
		$r = $this->row($uid, $ym);
		$r->setConfirmedBy($uid);
		$r->setConfirmedAt($this->time->getTime());
		$this->mapper->update($r);
		$this->audit->log($uid, $uid, 'month.confirm', 'month', null, ['ym' => $ym, 'state' => Signoff::state($cur?->toRow())], ['ym' => $ym, 'state' => Signoff::CONFIRMED]);
		return $this->viewOf($uid, $ym, $r);
	}

	/** a manager approves (and thereby locks) the month of a team member */
	public function approve(string $actor, string $uid, mixed $ym): array {
		$ym = $this->ym($ym);
		if (!$this->access->policy()->canView($actor, $uid)) {
			throw new TgException('not_found');
		}
		$this->access->assertCanDecide($actor, $uid);
		$cur = $this->mapper->findOne($uid, $ym);
		Signoff::assertCanApprove($cur?->toRow(), $ym, $this->today(), $this->hasOpenEntry($uid, $ym));
		$r = $this->row($uid, $ym);
		$r->setApprovedBy($actor);
		$r->setApprovedAt($this->time->getTime());
		$this->mapper->update($r);
		$this->audit->log($actor, $uid, 'month.approve', 'month', null, ['ym' => $ym, 'state' => Signoff::state($cur?->toRow())], ['ym' => $ym, 'state' => Signoff::APPROVED]);
		return $this->viewOf($uid, $ym, $r);
	}

	/** a manager reopens a confirmed or approved month (also done automatically when a correction is approved) */
	public function reopen(string $actor, string $uid, mixed $ym, mixed $reason): array {
		$ym = $this->ym($ym);
		if (!$this->access->policy()->canView($actor, $uid)) {
			throw new TgException('not_found');
		}
		$this->access->assertCanDecide($actor, $uid);
		$cur = $this->mapper->findOne($uid, $ym);
		Signoff::assertCanReopen($cur?->toRow());
		return $this->doReopen($actor, $uid, $ym, Sanitize::textOrNull($reason, 255));
	}

	private function doReopen(string $actor, string $uid, string $ym, ?string $reason): array {
		$r = $this->row($uid, $ym);
		$before = Signoff::state($r->toRow());
		$r->setConfirmedBy(null);
		$r->setConfirmedAt(null);
		$r->setApprovedBy(null);
		$r->setApprovedAt(null);
		$r->setReopenedBy($actor);
		$r->setReopenedAt($this->time->getTime());
		$r->setReopenReason($reason);
		$this->mapper->update($r);
		$this->audit->log($actor, $uid, 'month.reopen', 'month', null, ['ym' => $ym, 'state' => $before], ['ym' => $ym, 'state' => Signoff::OPEN, 'reason' => $reason]);
		return $this->viewOf($uid, $ym, $r);
	}

	/** an approved correction touching a locked month reopens it first */
	public function reopenForCorrection(string $actor, string $uid, array $days, int $correctionId): void {
		$days = array_values(array_filter($days, fn ($d) => is_string($d) && Dates::validDay($d)));
		if ($days === []) {
			return;
		}
		sort($days);
		foreach ($this->mapper->lockedMonths($uid, substr($days[0], 0, 7), substr(end($days), 0, 7)) as $ym) {
			$this->doReopen($actor, $uid, $ym, 'correction #' . $correctionId);
		}
	}

	/** @throws TgException month_locked when [from, to] touches an approved month */
	public function assertUnlocked(string $uid, string $fromDay, string $toDay): void {
		if ($toDay < $fromDay) {
			[$fromDay, $toDay] = [$toDay, $fromDay];
		}
		Signoff::assertUnlocked($this->mapper->lockedMonths($uid, substr($fromDay, 0, 7), substr($toDay, 0, 7)), $fromDay, $toDay);
	}

	public function isLocked(string $uid, string $day): bool {
		return $this->mapper->lockedMonths($uid, substr($day, 0, 7), substr($day, 0, 7)) !== [];
	}

	/** @param list<string> $uids @return array<string,array> uid => view */
	public function forMonth(array $uids, mixed $ym): array {
		$ym = $this->ym($ym);
		$rows = $this->mapper->findForMonth($uids, $ym);
		$out = [];
		foreach ($uids as $u) {
			$out[$u] = $this->viewOf($u, $ym, $rows[$u] ?? null);
		}
		return $out;
	}

	/** @return list<array> all sign-offs of a user (export) */
	public function allOfUser(string $uid): array {
		return array_map(fn (MonthSignoff $r) => Signoff::view($uid, (string)$r->getYm(), $r->toRow()), $this->mapper->findAllOfUser($uid));
	}
}
