<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TimeGuardian\Controller;

use OCA\TimeGuardian\Domain\Messages;
use OCA\TimeGuardian\Domain\TgException;
use OCA\TimeGuardian\Http\PrintPageResponse;
use OCA\TimeGuardian\Service\AccessService;
use OCA\TimeGuardian\Service\SignoffService;
use OCA\TimeGuardian\Service\TimesheetService;
use OCA\TimeGuardian\Service\UserConfService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/** Monthly timesheet: JSON, PDF, print page, sign-off (confirm / approve / reopen) and the team ZIP. */
class TimesheetController extends BaseController {
	public function __construct(
		IRequest $request,
		AccessService $access,
		UserConfService $userConf,
		LoggerInterface $logger,
		private TimesheetService $timesheets,
		private SignoffService $signoffs,
		private IURLGenerator $urls,
	) {
		parent::__construct($request, $access, $userConf, $logger);
	}

	#[NoAdminRequired]
	public function show(?string $ym = null, ?string $uid = null): Response {
		return $this->run(fn () => $this->timesheets->json($this->access->requireMember(), $uid, $ym));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 60, period: 300)]
	public function pdf(?string $ym = null, ?string $uid = null): Response {
		return $this->run(function () use ($ym, $uid) {
			$f = $this->timesheets->pdf($this->access->requireMember(), $uid, $ym);
			$r = new DataDownloadResponse($f['content'], $f['filename'], 'application/pdf');
			$r->addHeader('Cache-Control', 'no-store');
			return $r;
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function page(?string $ym = null, ?string $uid = null): Response {
		try {
			$actor = $this->access->requireMember();
			$pdfUrl = $this->urls->linkToRoute('timeguardian.timesheet.pdf', array_filter(['ym' => $ym, 'uid' => $uid], fn ($v) => $v !== null && $v !== ''));
			return new PrintPageResponse($this->timesheets->html($actor, $uid, $ym, $pdfUrl));
		} catch (TgException $e) {
			$msg = htmlspecialchars(Messages::error($e->errorCode(), $this->lang()), ENT_QUOTES, 'UTF-8');
			$r = new DataDisplayResponse('<!doctype html><meta charset="utf-8"><title>TimeGuardian</title><p>' . $msg . '</p>', $e->errorCode() === 'not_found' ? Http::STATUS_NOT_FOUND : Http::STATUS_FORBIDDEN, ['Content-Type' => 'text/html; charset=utf-8']);
			return $r;
		}
	}

	#[NoAdminRequired]
	public function confirm(): Response {
		return $this->run(function () {
			$p = $this->body();
			return ['signoff' => $this->signoffs->confirm($this->access->requireMember(), $p['ym'] ?? null)];
		});
	}

	#[NoAdminRequired]
	public function approve(): Response {
		return $this->run(function () {
			$p = $this->body();
			$u = $this->request->getParam('uid');
			$uid = is_string($u) ? $u : '';
			return ['signoff' => $this->signoffs->approve($this->access->requireChef(), $uid, $p['ym'] ?? null)];
		});
	}

	#[NoAdminRequired]
	public function reopen(): Response {
		return $this->run(function () {
			$p = $this->body();
			$u = $this->request->getParam('uid');
			$uid = is_string($u) ? $u : '';
			return ['signoff' => $this->signoffs->reopen($this->access->requireChef(), $uid, $p['ym'] ?? null, $p['reason'] ?? null)];
		});
	}

	#[NoAdminRequired]
	public function team(?string $ym = null): Response {
		return $this->run(fn () => $this->timesheets->teamList($this->access->requireChef(), $ym));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 10, period: 300)]
	public function zip(?string $ym = null): Response {
		return $this->run(function () use ($ym) {
			$f = $this->timesheets->teamZip($this->access->requireChef(), $ym);
			$r = new DataDownloadResponse($f['content'], $f['filename'], 'application/zip');
			$r->addHeader('Cache-Control', 'no-store');
			return $r;
		});
	}
}
