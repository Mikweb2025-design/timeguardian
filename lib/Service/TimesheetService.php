<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Service;

use OCA\TimeGuardian\Domain\Dates;
use OCA\TimeGuardian\Domain\Report;
use OCA\TimeGuardian\Domain\TgException;
use OCA\TimeGuardian\Domain\Timesheet;
use OCA\TimeGuardian\Domain\Tz;
use OCA\TimeGuardian\Domain\Zip;
use OCP\AppFramework\Utility\ITimeFactory;

/** Monthly timesheet (PDF, print page, JSON) of one person and the ZIP of the whole team for managers. */
class TimesheetService {
	public function __construct(
		private ReportService $reports,
		private VacationService $vacation,
		private SignoffService $signoffs,
		private ProjectService $projects,
		private AccessService $access,
		private UserConfService $userConf,
		private ConfigService $config,
		private ITimeFactory $time,
	) {
	}

	private function ym(mixed $ym): string {
		$ym = ($ym === null || $ym === '') ? substr(Tz::day($this->time->getTime(), $this->config->tz()), 0, 7) : $ym;
		if (Dates::monthRange($ym) === null) {
			throw new TgException('validation', ['ym']);
		}
		return (string)$ym;
	}

	/** who is the sheet about: oneself, or (as manager) a team member; unknown and forbidden look the same */
	public function target(string $actor, ?string $uid): string {
		$target = ($uid === null || $uid === '') ? $actor : $uid;
		$this->access->assertCanView($actor, $target);
		return $target;
	}

	/** the neutral sheet model (see Domain\Timesheet), in the language of the viewer */
	public function sheet(string $actor, string $uid, mixed $ym): array {
		$ym = $this->ym($ym);
		[$from, $to] = Dates::monthRange($ym);
		$month = $this->reports->month($uid, $ym);
		$names = $this->projects->names();
		$conf = $this->userConf->get($uid);
		$vacYear = (int)substr($ym, 0, 4);
		return [
			'lang' => $this->userConf->langOf($actor),
			'uid' => $uid,
			'name' => $this->access->displayName($uid),
			'ym' => $ym,
			'generatedAt' => $this->time->getTime(),
			'timezone' => $this->config->timezoneName(),
			'weeklyMin' => $conf['weeklyMin'],
			'days' => $month['days'],
			'totals' => Report::totals($month['days']),
			'balanceMin' => $this->reports->accountThrough($uid, $to)['balanceMin'],
			'vacation' => $this->vacation->account($uid, $vacYear),
			'signoff' => $month['signoff'],
			'projects' => $month['byProject'],
			'projectNames' => $names,
		];
	}

	/** JSON for the app: model plus rows and summary as shown on the sheet */
	public function json(string $actor, ?string $uid, mixed $ym): array {
		$target = $this->target($actor, $uid);
		$s = $this->sheet($actor, $target, $ym);
		return [
			'uid' => $target, 'name' => $s['name'], 'ym' => $s['ym'],
			'rows' => Timesheet::rows($s), 'summary' => Timesheet::summary($s), 'findings' => Timesheet::findings($s),
			'vacation' => $s['vacation'], 'signoff' => $s['signoff'], 'projects' => $s['projects'],
			'canConfirm' => $actor === $target && $s['signoff']['state'] === 'open' && $s['signoff']['ended'],
			'canApprove' => $this->access->isChef($actor) && $this->access->policy()->canDecide($actor, $target) && $s['signoff']['state'] !== 'approved' && $s['signoff']['ended'],
			'canReopen' => $this->access->isChef($actor) && $this->access->policy()->canDecide($actor, $target) && $s['signoff']['state'] !== 'open',
		];
	}

	/** @return array{filename:string,content:string} */
	public function pdf(string $actor, ?string $uid, mixed $ym): array {
		$target = $this->target($actor, $uid);
		$s = $this->sheet($actor, $target, $ym);
		return ['filename' => Timesheet::filename($s['ym'], $target), 'content' => Timesheet::pdf($s)];
	}

	public function html(string $actor, ?string $uid, mixed $ym, string $pdfUrl): string {
		$target = $this->target($actor, $uid);
		return Timesheet::html($this->sheet($actor, $target, $ym), $pdfUrl);
	}

	/** sign-off state of every visible team member for a month (manager list) */
	public function teamList(string $chef, mixed $ym): array {
		$ym = $this->ym($ym);
		$uids = array_values(array_filter($this->access->memberUids(), fn ($u) => $this->access->policy()->canView($chef, $u)));
		$views = $this->signoffs->forMonth($uids, $ym);
		$out = [];
		foreach ($uids as $u) {
			$out[] = ['uid' => $u, 'name' => $this->access->displayName($u), 'canDecide' => $this->access->policy()->canDecide($chef, $u)] + ['signoff' => $views[$u]];
		}
		return ['ym' => $ym, 'people' => $out];
	}

	/** @return array{filename:string,content:string} ZIP with one PDF per visible team member */
	public function teamZip(string $chef, mixed $ym): array {
		$ym = $this->ym($ym);
		$zip = new Zip($this->time->getTime());
		foreach ($this->access->memberUids() as $u) {
			if (!$this->access->policy()->canView($chef, $u)) {
				continue;
			}
			$s = $this->sheet($chef, $u, $ym);
			$zip->add(Timesheet::filename($ym, $u), Timesheet::pdf($s));
		}
		return ['filename' => 'timesheets-' . $ym . '.zip', 'content' => $zip->output()];
	}
}
